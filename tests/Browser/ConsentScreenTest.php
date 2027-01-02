<?php

use App\Models\User;
use Laravel\Passport\Client;

/**
 * Passport accepts the auth token of the consent screen once, so a double click must send the form only once: the
 * second submission would fail with 403 and hide the redirect of the first.
 */
test('the consent screen sends only the first click', function () {
    $this->actingAs(User::factory()->create());
    $client = Client::factory()->asPublic()->create(['name' => 'Claude', 'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback']]);

    $page = visit(route('passport.authorizations.authorize', [
        'client_id' => $client->id,
        'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback',
        'response_type' => 'code',
        'scope' => 'mcp:use',
        'code_challenge' => str_repeat('a', 43),
        'code_challenge_method' => 'S256',
    ]))->assertSee(__('mcp.authorize.approve'));

    $result = $page->script(<<<'JS'
        () => {
            const approve = document.querySelector('[data-test=approve-button]');
            const deny = document.querySelector('[data-test=deny-button]');
            let sent = 0;

            for (const form of [approve.form, deny.form]) {
                form.addEventListener('submit', (event) => {
                    sent += event.defaultPrevented ? 0 : 1;
                    event.preventDefault();
                });
            }

            approve.form.requestSubmit();
            approve.form.requestSubmit();
            deny.form.requestSubmit();

            return new Promise((resolve) => setTimeout(() => resolve({ sent, disabled: approve.disabled && deny.disabled }), 50));
        }
    JS);

    expect($result)->toBe(['sent' => 1, 'disabled' => true]);
});
