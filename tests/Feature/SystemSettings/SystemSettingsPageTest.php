<?php

use App\Enums\BounceProvider;
use App\Enums\Permission;
use App\Enums\SettingField;
use App\Models\Setting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Js;
use Livewire\Livewire;

test('guests are redirected to the login page', function () {
    $this->get(route('system-settings.edit'))->assertRedirect(route('login'));
});

test('users without the view permission cannot open the page or see it in the sidebar', function () {
    $this->actingAs(userWithPermissions());

    $this->get(route('system-settings.edit'))->assertForbidden();
    $this->get(route('dashboard'))->assertDontSee(route('system-settings.edit'));
});

test('the page shows the stored settings and the defaults of the missing ones', function () {
    $this->actingAs(superAdmin());
    Setting::setValue(SettingField::SiteName->value, 'Mailbat Pro');

    $this->get(route('dashboard'))->assertSee(route('system-settings.edit'));

    $this->get(route('system-settings.edit'))
        ->assertOk()
        ->assertSee('<title>'.__('system_settings.meta.title').' - '.config('app.name').'</title>', false);

    Livewire::test('pages::system-settings.index-page')
        ->assertSet('values.site.name', 'Mailbat Pro')
        ->assertSet('values.site.url', config('app.url'))
        ->assertSet('values.mail.port', 587)
        ->assertSet('values.mail.encryption', 'tls');
});

test('the settings of the open group can be saved', function () {
    $this->actingAs(superAdmin());

    Livewire::test('pages::system-settings.index-page')
        ->set('values.site.name', '  Mailbat  ')
        ->set('values.site.contact_email', 'info@example.com')
        ->set('values.site.url', '')
        ->call('save')
        ->assertHasNoErrors();

    expect(Setting::getValue('site.name'))->toBe('Mailbat')
        ->and(Setting::getValue('site.contact_email'))->toBe('info@example.com')
        ->and(Setting::hasValue('site.url'))->toBeTrue()
        ->and(Setting::getValue('site.url'))->toBeNull()
        ->and(Setting::hasValue('mail.host'))->toBeFalse();
});

test('mail settings are validated and the port is stored as a number', function () {
    $this->actingAs(superAdmin());

    Livewire::test('pages::system-settings.index-page')
        ->call('selectGroup', 'mail')
        ->set('values.mail.port', '70000')
        ->set('values.mail.encryption', 'rot13')
        ->set('values.mail.from_address', 'not-an-email')
        ->call('save')
        ->assertHasErrors(['values.mail.port', 'values.mail.encryption', 'values.mail.from_address'])
        ->set('values.mail.port', '465')
        ->set('values.mail.encryption', 'ssl')
        ->set('values.mail.from_address', 'noreply@example.com')
        ->call('save')
        ->assertHasNoErrors();

    expect(Setting::getValue('mail.port'))->toBe(465)
        ->and(Setting::getValue('mail.encryption'))->toBe('ssl');
});

test('secrets are stored encrypted and never sent back to the browser', function () {
    $this->actingAs(superAdmin());

    Livewire::test('pages::system-settings.index-page', ['group' => 'mail'])
        ->set('values.mail.password', 'smtp-secret')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('values.mail.password', '');

    expect(DB::table('settings')->where('key', 'password')->value('value'))->not->toContain('smtp-secret')
        ->and(Setting::getValue('mail.password'))->toBe('smtp-secret');

    Livewire::test('pages::system-settings.index-page', ['group' => 'mail'])
        ->assertSet('values.mail.password', '')
        ->assertDontSee('smtp-secret')
        ->assertSee(__('system_settings.secret.placeholder_set'));
});

test('an empty secret input keeps the stored secret, and it can be cleared on purpose', function () {
    $this->actingAs(superAdmin());
    Setting::setValue('mail.password', 'smtp-secret', encrypted: true);

    Livewire::test('pages::system-settings.index-page', ['group' => 'mail'])
        ->set('values.mail.host', 'smtp.example.com')
        ->call('save');

    expect(Setting::getValue('mail.password'))->toBe('smtp-secret');

    Livewire::test('pages::system-settings.index-page', ['group' => 'mail'])
        ->call('clearSecret', 'mail.password')
        ->call('undoClearSecret', 'mail.password')
        ->call('save');

    expect(Setting::getValue('mail.password'))->toBe('smtp-secret');

    Livewire::test('pages::system-settings.index-page', ['group' => 'mail'])
        ->call('clearSecret', 'mail.password')
        ->call('save')
        ->assertSee(__('system_settings.secret.placeholder_unset'));

    expect(Setting::hasValue('mail.password'))->toBeFalse();
});

test('an unknown group falls back to the first one', function () {
    $this->actingAs(superAdmin());

    Livewire::test('pages::system-settings.index-page', ['group' => 'unknown'])
        ->assertSet('group', 'site')
        ->call('selectGroup', 'unknown')
        ->assertSet('group', 'site');
});

test('users who may only view settings cannot save them', function () {
    $this->actingAs(userWithPermissions(Permission::SettingsView));

    $this->get(route('system-settings.edit'))
        ->assertOk()
        ->assertSee(__('system_settings.read_only'))
        ->assertDontSee(__('system_settings.save'));

    Livewire::test('pages::system-settings.index-page')
        ->set('values.site.name', 'Hacked')
        ->call('save')
        ->assertForbidden();

    expect(Setting::hasValue('site.name'))->toBeFalse();
});

test('users with the update permission can save settings', function () {
    $this->actingAs(userWithPermissions(Permission::SettingsView, Permission::SettingsUpdate));

    Livewire::test('pages::system-settings.index-page')
        ->set('values.site.name', 'Mailbat')
        ->call('save')
        ->assertHasNoErrors();

    expect(Setting::getValue('site.name'))->toBe('Mailbat');
});

test('the bounces tab shows the webhook address of each provider to those who may edit the settings', function () {
    $this->actingAs(userWithPermissions(Permission::SettingsView, Permission::SettingsUpdate));

    $page = Livewire::test('pages::system-settings.index-page', ['group' => 'bounces'])
        ->assertSee('data-test="bounce-webhooks-card"', false);

    foreach (BounceProvider::webhookProviders() as $provider) {
        $page->assertSee(e($provider->webhookUrl()), false)
            ->assertSee(Js::from($provider->webhookUrl())->toHtml(), false);
    }

    $this->actingAs(userWithPermissions(Permission::SettingsView));

    Livewire::test('pages::system-settings.index-page', ['group' => 'bounces'])
        ->assertDontSee('data-test="bounce-webhooks-card"', false)
        ->assertDontSee(BounceProvider::webhookToken());
});

test('a new token replaces the webhook addresses', function () {
    $this->actingAs(userWithPermissions(Permission::SettingsView, Permission::SettingsUpdate));
    $oldUrl = BounceProvider::Postmark->webhookUrl();

    Livewire::test('pages::system-settings.index-page', ['group' => 'bounces'])
        ->call('regenerateWebhookToken')
        ->assertDontSee(e($oldUrl), false)
        ->assertSee(e(BounceProvider::Postmark->webhookUrl()), false);

    $this->postJson($oldUrl, ['RecordType' => 'Bounce'])->assertNotFound();
    $this->postJson(BounceProvider::Postmark->webhookUrl(), ['RecordType' => 'Bounce'])->assertNoContent();
    expect(DB::table('settings')->where('key', 'webhook_token')->value('value'))->not->toContain(BounceProvider::webhookToken());
});

test('users who may only view settings cannot replace the webhook token', function () {
    $this->actingAs(userWithPermissions(Permission::SettingsView));
    $token = BounceProvider::webhookToken();

    Livewire::test('pages::system-settings.index-page', ['group' => 'bounces'])
        ->call('regenerateWebhookToken')
        ->assertForbidden();

    expect(BounceProvider::webhookToken())->toBe($token);
});

test('the signing keys of the providers are stored as secrets', function () {
    $this->actingAs(superAdmin());

    Livewire::test('pages::system-settings.index-page', ['group' => 'bounces'])
        ->set('values.bounces.mailgun_signing_key', 'mailgun-key')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('values.bounces.mailgun_signing_key', '');

    expect(DB::table('settings')->where('key', 'mailgun_signing_key')->value('value'))->not->toContain('mailgun-key')
        ->and(Setting::getValue(SettingField::BouncesMailgunSigningKey->value))->toBe('mailgun-key');
});

test('every setting has a label in every language', function (string $locale) {
    app()->setLocale($locale);

    $missingLabels = collect(SettingField::cases())
        ->map(fn (SettingField $field): string => "system_settings.fields.{$field->group()}.{$field->key()}.label")
        ->filter(fn (string $translationKey): bool => __($translationKey) === $translationKey)
        ->values()
        ->all();

    expect($missingLabels)->toBe([]);
})->with(['en', 'hu']);
