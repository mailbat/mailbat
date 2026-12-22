<?php

use App\Actions\CheckSetupStatus;
use App\Actions\CompleteSetup;
use App\Actions\SetupToken;
use App\Enums\Permission;
use App\Enums\SystemRole;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    // These tests are about an installation that has not been set up yet, in a browser that opened the wizard with
    // the setup token; the token tests start from a locked session.
    Cache::forget(CheckSetupStatus::CACHE_KEY);
    Storage::fake('local');
    session([SetupToken::SESSION_KEY => true]);
});

/**
 * Fill every step of the wizard and move to the summary.
 *
 * @param  array<string, mixed>  $overrides  values of the settings, keyed by setting name
 */
function wizardAtSummary(array $overrides = []): Testable
{
    $component = Livewire::test('pages::setup.wizard-page')
        ->set('name', 'Kiss Anna')
        ->set('email', 'Anna@Example.com')
        ->set('password', 'a-strong-password')
        ->set('password_confirmation', 'a-strong-password')
        ->call('next')
        ->assertSet('step', 'site')
        ->set('values.site.name', 'Hírlevél')
        ->call('next')
        ->assertSet('step', 'mail')
        ->set('values.mail.host', 'smtp.example.com')
        ->set('values.mail.password', 'smtp-secret')
        ->set('values.mail.from_address', 'hello@example.com')
        ->set('values.mail.from_name', 'Hírlevél')
        ->call('next')
        ->assertSet('step', 'sending')
        ->set('values.footer.company_name', 'Példa Kft.')
        ->set('values.sending.per_minute', '60');

    foreach ($overrides as $name => $value) {
        [$group, $key] = explode('.', $name, 2);
        $component->set("values.{$group}.{$key}", $value);
    }

    return $component->call('next')->assertSet('step', 'summary');
}

test('every page leads to the wizard until the setup is completed', function () {
    $this->get(route('home'))->assertRedirect(route('setup'));
    $this->get(route('login'))->assertRedirect(route('setup'));
    $this->get(route('setup'))->assertOk()->assertSee(__('setup.account.heading'));
});

test('an installation that already has a user counts as set up', function () {
    User::factory()->create();

    $this->get(route('setup'))->assertNotFound();
    $this->get(route('login'))->assertOk();
});

test('the wizard is gone once the setup is completed', function () {
    Setting::setValue(CheckSetupStatus::COMPLETED_SETTING, now()->toIso8601String());

    $this->get(route('setup'))->assertNotFound();
});

test('each step validates its inputs before moving on', function () {
    $component = Livewire::test('pages::setup.wizard-page')
        ->call('next')
        ->assertHasErrors(['name', 'email', 'password'])
        ->assertSet('step', 'account');

    $component
        ->set('name', 'Kiss Anna')
        ->set('email', 'anna@example.com')
        ->set('password', 'a-strong-password')
        ->set('password_confirmation', 'a-strong-password')
        ->call('next')
        ->assertHasNoErrors()
        ->assertSet('step', 'site')
        ->set('values.site.name', '')
        ->set('values.site.url', 'not-a-url')
        ->call('next')
        ->assertHasErrors(['values.site.name', 'values.site.url'])
        ->assertSet('step', 'site')
        ->call('back')
        ->assertSet('step', 'account');
});

test('the sender is required, the SMTP server is not', function () {
    Livewire::test('pages::setup.wizard-page')
        ->set('step', 'mail')
        ->set('values.mail.from_address', '')
        ->set('values.mail.from_name', '')
        ->call('next')
        ->assertHasErrors(['values.mail.from_address', 'values.mail.from_name'])
        ->assertHasNoErrors(['values.mail.host']);
});

test('finishing creates the super admin with every permission, stores the settings and signs in', function () {
    wizardAtSummary()->call('finish')->assertRedirect(route('dashboard'));

    $user = User::sole();

    expect($user->name)->toBe('Kiss Anna')
        ->and($user->email)->toBe('anna@example.com')
        ->and($user->email_verified_at)->not->toBeNull()
        ->and($user->hasRole(SystemRole::SuperAdmin->value))->toBeTrue()
        ->and(Role::findByName(SystemRole::SuperAdmin->value)->permissions->pluck('name')->all())
        ->toEqualCanonicalizing(Permission::values())
        ->and(Setting::getValue('site.name'))->toBe('Hírlevél')
        ->and(Setting::getValue('mail.host'))->toBe('smtp.example.com')
        ->and(Setting::getValue('mail.from_address'))->toBe('hello@example.com')
        ->and(Setting::getValue('footer.company_name'))->toBe('Példa Kft.')
        ->and(Setting::getValue('sending.per_minute'))->toBe(60)
        ->and(Setting::hasValue(CheckSetupStatus::COMPLETED_SETTING))->toBeTrue();

    $this->assertAuthenticatedAs($user);

    expect(DB::table('settings')->where('group', 'mail')->where('key', 'password')->value('value'))
        ->not->toContain('smtp-secret')
        ->and(Setting::getValue('mail.password'))->toBe('smtp-secret');
});

test('the SMTP settings are left out without a host, so the .env configuration stays in force', function () {
    wizardAtSummary(['mail.host' => '', 'mail.password' => ''])->call('finish');

    expect(Setting::hasValue('mail.host'))->toBeFalse()
        ->and(Setting::hasValue('mail.port'))->toBeFalse()
        ->and(Setting::getValue('mail.from_address'))->toBe('hello@example.com');
});

test('finishing returns to the step that has an error', function () {
    wizardAtSummary()
        ->set('values.site.url', 'not-a-url')
        ->call('finish')
        ->assertHasErrors(['values.site.url'])
        ->assertSet('step', 'site');

    expect(User::count())->toBe(0);
});

test('a wizard left open cannot finish after the setup was completed', function () {
    $component = wizardAtSummary();

    User::factory()->create();
    Cache::forget(CheckSetupStatus::CACHE_KEY);

    $component->call('finish')->assertNotFound();

    expect(User::count())->toBe(1);
});

test('the wizard stays locked without the setup token', function (?string $token) {
    $this->flushSession();
    app(SetupToken::class)->current();

    $this->get(route('setup', array_filter(['token' => $token])))
        ->assertForbidden()
        ->assertSee(__('setup.locked.heading'))
        ->assertDontSee(__('setup.account.heading'));
})->with([
    'no token' => [null],
    'a wrong token' => ['wrong-token'],
]);

test('the address with the token unlocks the wizard for the session and leaves the token out of the address', function () {
    $this->flushSession();
    $token = app(SetupToken::class)->current();

    $this->get(route('setup', ['token' => $token]))->assertRedirect(route('setup'));

    $this->get(route('setup'))->assertOk()->assertSee(__('setup.account.heading'));
});

test('the requests of the wizard need the unlocked session too', function () {
    $this->flushSession();

    Livewire::test('pages::setup.wizard-page')->assertForbidden();
});

test('completing the setup deletes the setup token', function () {
    $token = app(SetupToken::class)->current();

    wizardAtSummary()->call('finish')->assertRedirect(route('dashboard'));

    expect(app(SetupToken::class)->matches($token))->toBeFalse();
    Storage::disk('local')->assertMissing(SetupToken::FILE);
});

test('the setup cannot be completed while another request is completing it', function () {
    Cache::lock(CompleteSetup::LOCK_KEY, 30)->get();

    expect(fn () => app(CompleteSetup::class)(['name' => 'Kiss Anna', 'email' => 'anna@example.com', 'password' => 'a-strong-password'], []))
        ->toThrow(LogicException::class);

    expect(User::count())->toBe(0);
});
