<?php

use App\Enums\SettingField;
use App\Models\Setting;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Client;
use Livewire\Livewire;

function registerAiApp(string $redirectUri): TestResponse
{
    return test()->postJson(route('mcp.oauth.register'), ['client_name' => 'Claude', 'redirect_uris' => [$redirectUri]]);
}

test('any app may register while the registration is not restricted', function () {
    registerAiApp('https://ai.example.com/callback')->assertCreated();
});

test('restricted, only the apps with a listed address may register', function () {
    Setting::setValue(SettingField::McpClients->value, 'restricted');

    registerAiApp('https://claude.ai/api/mcp/auth_callback')->assertCreated();
    registerAiApp('https://chatgpt.com/connector_platform_oauth_redirect')->assertCreated();

    registerAiApp('https://claude.ai.example.com/callback')->assertStatus(400);
    registerAiApp('http://localhost:6274/oauth/callback')->assertStatus(400);

    expect(Client::query()->count())->toBe(2);
});

test('restricted, the addresses of the setting are used', function () {
    Setting::setValue(SettingField::McpClients->value, 'restricted');
    Setting::setValue(SettingField::McpRedirectDomains->value, "https://ai.example.com\nhttp://localhost");

    registerAiApp('https://ai.example.com/callback')->assertCreated();
    registerAiApp('http://localhost:6274/oauth/callback')->assertCreated();
    registerAiApp('https://claude.ai/api/mcp/auth_callback')->assertStatus(400);
});

test('the allowed addresses are validated and stored one per line', function () {
    $this->actingAs(superAdmin());

    Livewire::test('pages::system-settings.index-page')
        ->call('selectGroup', 'mcp')
        ->assertSet('values.mcp.clients', 'any')
        ->set('values.mcp.clients', 'restricted')
        ->set('values.mcp.redirect_domains', "https://claude.ai/api/callback\n")
        ->call('save')
        ->assertHasErrors('values.mcp.redirect_domains')
        ->set('values.mcp.redirect_domains', " https://claude.ai \n\nhttp://localhost:6274\nhttps://claude.ai")
        ->call('save')
        ->assertHasNoErrors();

    expect(Setting::getValue(SettingField::McpClients->value))->toBe('restricted')
        ->and(Setting::mcpRedirectDomains())->toBe(['https://claude.ai', 'http://localhost:6274']);
});
