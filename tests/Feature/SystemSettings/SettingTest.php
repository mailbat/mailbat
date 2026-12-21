<?php

use App\Models\Setting;
use Database\Seeders\SettingSeeder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

test('settings keep the type of their value', function (mixed $value) {
    Setting::setValue('site.value', $value);

    expect(Setting::getValue('site.value'))->toBe($value);
})->with([
    'string' => 'Mailbat',
    'unicode string' => 'Árvíztűrő tükörfúrógép',
    'integer' => 42,
    'float' => 1.0,
    'boolean' => false,
    'array' => [['host' => 'smtp.example.com', 'port' => 587]],
    'null' => null,
]);

test('missing settings return the default', function () {
    expect(Setting::getValue('site.missing'))->toBeNull()
        ->and(Setting::getValue('site.missing', 'default'))->toBe('default')
        ->and(Setting::hasValue('site.missing'))->toBeFalse();
});

test('setting a value again updates it', function () {
    Setting::setValue('site.name', 'Old');
    Setting::setValue('site.name', 'New');

    expect(Setting::getValue('site.name'))->toBe('New')
        ->and(Setting::count())->toBe(1);
});

test('encrypted settings are not stored in plain text', function () {
    Setting::setValue('mail.password', 'super-secret', encrypted: true);

    $storedValue = DB::table('settings')->where('group', 'mail')->where('key', 'password')->value('value');

    expect($storedValue)->not->toContain('super-secret')
        ->and(json_decode(Crypt::decryptString($storedValue)))->toBe('super-secret')
        ->and(Setting::getValue('mail.password'))->toBe('super-secret');
});

test('updating an encrypted setting keeps it encrypted unless told otherwise', function () {
    Setting::setValue('mail.password', 'first', encrypted: true);
    Setting::setValue('mail.password', 'second');

    expect(DB::table('settings')->value('value'))->not->toContain('second')
        ->and(Setting::getValue('mail.password'))->toBe('second');

    Setting::setValue('mail.password', 'third', encrypted: false);

    expect(DB::table('settings')->value('value'))->toBe('"third"');
});

test('changing the encryption of a stored setting re-encodes its value', function () {
    $setting = Setting::factory()->create(['group' => 'mail', 'key' => 'password', 'value' => 'secret']);

    $setting->update(['is_encrypted' => true]);

    expect(DB::table('settings')->value('value'))->not->toContain('secret')
        ->and($setting->fresh()->value)->toBe('secret');

    $setting->update(['is_encrypted' => false]);

    expect(DB::table('settings')->value('value'))->toBe('"secret"');
});

test('the encrypted factory state stores the value encrypted', function () {
    $setting = Setting::factory()->encrypted()->create(['value' => 'secret']);

    expect(DB::table('settings')->value('value'))->not->toContain('secret')
        ->and($setting->fresh()->value)->toBe('secret');
});

test('the settings of a group can be read together', function () {
    Setting::setValue('site.name', 'Mailbat');
    Setting::setValue('site.logo', 'logo.png');
    Setting::setValue('mail.password', 'secret', encrypted: true);
    Setting::setValue('mail.host', 'smtp.example.com');

    expect(Setting::forGroup('site'))->toBe(['logo' => 'logo.png', 'name' => 'Mailbat'])
        ->and(Setting::forGroup('mail'))->toBe(['host' => 'smtp.example.com', 'password' => 'secret']);
});

test('settings can be deleted', function () {
    Setting::setValue('site.name', 'Mailbat');

    Setting::forget('site.name');

    expect(Setting::hasValue('site.name'))->toBeFalse();
});

test('setting values are left out when a setting is serialized', function () {
    $setting = Setting::setValue('mail.password', 'secret', encrypted: true);

    expect($setting->toArray())->not->toHaveKey('value')
        ->and($setting->toJson())->not->toContain('secret');
});

test('setting names must include a group and a key', function (string $name) {
    Setting::getValue($name);
})->throws(InvalidArgumentException::class)->with(['name', '.name', 'site.']);

test('keys may contain dots', function () {
    Setting::setValue('site.social.facebook', 'https://facebook.com/mailbat');

    expect(Setting::forGroup('site'))->toBe(['social.facebook' => 'https://facebook.com/mailbat']);
});

test('the setting seeder stores the defaults without overwriting existing settings', function () {
    Setting::setValue('site.name', 'Custom name');

    $this->seed(SettingSeeder::class);

    expect(Setting::getValue('site.name'))->toBe('Custom name');

    Setting::forget('site.name');
    $this->seed(SettingSeeder::class);

    expect(Setting::getValue('site.name'))->toBe(config('app.name'));
});
