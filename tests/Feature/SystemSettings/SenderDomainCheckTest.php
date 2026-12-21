<?php

use App\Actions\CheckSenderDomain;
use App\Actions\LookUpDnsRecords;
use App\Enums\Permission;
use App\Enums\SettingField;
use App\Models\Setting;
use Livewire\Livewire;

/**
 * Answer the DNS lookups from the given records instead of the network.
 *
 * @param  array<string, list<string>>  $txtRecords  TXT records by host
 * @param  array<string, string>  $cnameRecords  CNAME targets by host
 */
function fakeDns(array $txtRecords = [], array $cnameRecords = []): void
{
    app()->instance(LookUpDnsRecords::class, new class($txtRecords, $cnameRecords) extends LookUpDnsRecords
    {
        /**
         * @param  array<string, list<string>>  $txtRecords
         * @param  array<string, string>  $cnameRecords
         */
        public function __construct(private array $txtRecords, private array $cnameRecords) {}

        public function txt(string $host): array
        {
            return $this->txtRecords[$host] ?? [];
        }

        public function cname(string $host): ?string
        {
            return $this->cnameRecords[$host] ?? null;
        }
    });
}

/**
 * @return array<string, mixed>
 */
function checkDomain(?string $selector = null): array
{
    return app(CheckSenderDomain::class)('example.com', $selector);
}

test('a domain with every record is in order', function () {
    fakeDns([
        'example.com' => ['google-site-verification=abc', 'v=spf1 include:amazonses.com ~all'],
        's1._domainkey.example.com' => ['v=DKIM1; k=rsa; p=MIGfMA0GCSqGSIb3DQEBAQUAA4GNADCBiQKBgQC'],
        '_dmarc.example.com' => ['v=DMARC1; p=reject; rua=mailto:dmarc@example.com'],
    ]);

    $result = checkDomain();

    expect($result['spf'])->toMatchArray(['status' => 'ok', 'record' => 'v=spf1 include:amazonses.com ~all'])
        ->and($result['dkim'])->toMatchArray(['status' => 'ok', 'message' => __('sender_domain.checks.dkim.ok', ['selector' => 's1'])])
        ->and($result['dmarc'])->toMatchArray(['status' => 'ok', 'message' => __('sender_domain.checks.dmarc.ok', ['policy' => 'reject'])]);
});

test('missing records are reported', function () {
    fakeDns(['example.com' => ['google-site-verification=abc'], '_dmarc.example.com' => ['v=spf1 -all']]);

    $result = checkDomain();

    expect($result['spf']['status'])->toBe('missing')
        ->and($result['dmarc']['status'])->toBe('missing')
        // Without a selector a missing key may just be under an unusual one.
        ->and($result['dkim'])->toMatchArray(['status' => 'warning', 'message' => __('sender_domain.checks.dkim.not_found_common')]);
});

test('spf records that do not work are warned about', function (array $records, string $messageKey) {
    fakeDns(['example.com' => $records]);

    expect(checkDomain()['spf'])->toMatchArray(['status' => 'warning', 'message' => __('sender_domain.checks.spf.'.$messageKey)]);
})->with([
    'two records' => [['v=spf1 include:mailgun.org ~all', 'v=spf1 include:sendgrid.net ~all'], 'multiple'],
    'everyone allowed' => [['v=spf1 include:mailgun.org +all'], 'allows_everyone'],
]);

test('dmarc in monitoring mode passes with a hint, and one without a policy is warned about', function () {
    fakeDns(['_dmarc.example.com' => ['v=DMARC1; p=none']]);
    expect(checkDomain()['dmarc'])->toMatchArray(['status' => 'ok', 'message' => __('sender_domain.checks.dmarc.monitoring')]);

    fakeDns(['_dmarc.example.com' => ['v=DMARC1; rua=mailto:dmarc@example.com']]);
    expect(checkDomain()['dmarc'])->toMatchArray(['status' => 'warning', 'message' => __('sender_domain.checks.dmarc.no_policy')]);
});

test('the given dkim selector is looked up, as a key or as a CNAME to the provider', function () {
    fakeDns(
        ['mta._domainkey.example.com' => ['v=DKIM1; p='], 'k1._domainkey.example.com' => ['v=DKIM1; p=MIGf']],
        ['abc._domainkey.example.com' => 'abc.dkim.amazonses.com'],
    );

    expect(checkDomain('abc'))->dkim->toMatchArray(['status' => 'ok', 'record' => 'abc._domainkey.example.com CNAME abc.dkim.amazonses.com'])
        ->and(checkDomain('mta'))->dkim->toMatchArray(['status' => 'warning', 'message' => __('sender_domain.checks.dkim.revoked', ['selector' => 'mta'])])
        // A given selector is the only one tried, even if a common one has a key.
        ->and(checkDomain('other'))->dkim->toMatchArray(['status' => 'missing']);
});

test('the mail tab checks the domain of the stored sender address', function () {
    $this->actingAs(userWithPermissions(Permission::SettingsView));
    Setting::setValue(SettingField::MailFromAddress->value, 'hirlevel@Example.com');
    fakeDns(['example.com' => ['v=spf1 include:mailgun.org ~all']]);

    Livewire::test('pages::system-settings.index-page', ['group' => 'mail'])
        ->assertSee(__('sender_domain.check', ['domain' => 'example.com']))
        ->assertSee('_dmarc.example.com')
        ->call('checkSenderDomain')
        ->assertHasNoErrors()
        ->assertSet('domainCheck.domain', 'example.com')
        ->assertSet('domainCheck.spf.status', 'ok')
        ->assertSee('v=spf1 include:mailgun.org ~all');
});

test('without a sender address there is nothing to check', function () {
    $this->actingAs(superAdmin());
    config(['mail.from.address' => null]);

    Livewire::test('pages::system-settings.index-page', ['group' => 'mail'])
        ->assertSee(__('sender_domain.no_sender'))
        ->call('checkSenderDomain')
        ->assertSet('domainCheck', null);
});

test('a dkim selector that is not a DNS label is rejected', function (string $selector) {
    $this->actingAs(superAdmin());
    Setting::setValue(SettingField::MailFromAddress->value, 'hirlevel@example.com');
    fakeDns();

    Livewire::test('pages::system-settings.index-page', ['group' => 'mail'])
        ->set('dkimSelector', $selector)
        ->call('checkSenderDomain')
        ->assertHasErrors('dkimSelector')
        ->assertSet('domainCheck', null);
})->with(['space' => ['s1 s2'], 'another host' => ['s1._domainkey.evil.example/'], 'trailing dot' => ['s1.']]);

test('no lookup is started once the time of the check is up', function () {
    $this->freezeSecond();
    $lookedUpHosts = [];
    // Every lookup takes three seconds.
    app()->instance(LookUpDnsRecords::class, new class($lookedUpHosts) extends LookUpDnsRecords
    {
        /**
         * @param  list<string>  $lookedUpHosts
         */
        public function __construct(private array &$lookedUpHosts) {}

        public function txt(string $host): array
        {
            $this->lookedUpHosts[] = $host;
            test()->travel(3)->seconds();

            return [];
        }

        public function cname(string $host): ?string
        {
            return null;
        }
    });

    $result = checkDomain();

    expect($lookedUpHosts)->toBe(['example.com', 'default._domainkey.example.com', 's1._domainkey.example.com'])
        ->and($result['spf']['status'])->toBe('missing')
        ->and($result['dkim'])->toMatchArray(['status' => 'warning', 'message' => __('sender_domain.timed_out')])
        ->and($result['dmarc'])->toMatchArray(['status' => 'warning', 'message' => __('sender_domain.timed_out')]);
});
