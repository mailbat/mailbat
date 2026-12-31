<?php

use App\Models\Subscriber;
use App\Models\SubscriptionForm;
use Illuminate\Testing\TestResponse;

/**
 * The directives of the Content-Security-Policy header, by name.
 *
 * @return array<string, string>
 */
function cspDirectives(TestResponse $response): array
{
    return collect(explode(';', (string) $response->headers->get('Content-Security-Policy')))
        ->map(fn (string $directive): array => explode(' ', trim($directive), 2))
        ->mapWithKeys(fn (array $parts): array => [$parts[0] => $parts[1] ?? ''])
        ->all();
}

test('the public pages may not be framed and send no referrer', function (string $url) {
    $response = $this->get($url);

    $response->assertOk()
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader('Referrer-Policy', 'no-referrer')
        ->assertHeader('X-Content-Type-Options', 'nosniff');
    expect(cspDirectives($response))
        ->toMatchArray([
            'default-src' => "'self'",
            'form-action' => "'self'",
            'object-src' => "'none'",
            'frame-ancestors' => "'none'",
        ]);
})->with([
    'subscription form' => fn () => route('subscription-forms.show', SubscriptionForm::factory()->create()),
    'unsubscribe' => fn () => Subscriber::factory()->create()->unsubscribeUrl(),
]);

test('every script of a public page carries the nonce the policy allows', function () {
    $response = $this->get(route('subscription-forms.show', SubscriptionForm::factory()->create()));

    preg_match("/'nonce-([^']+)'/", cspDirectives($response)['script-src'], $policyNonce);
    preg_match_all('/<script\b[^>]*>/', $response->getContent(), $scriptTags);

    $response->assertOk();
    expect($policyNonce[1] ?? null)->not->toBeEmpty()
        ->and($scriptTags[0])->not->toBeEmpty()
        ->each->toContain('nonce="'.$policyNonce[1].'"');
});

test('the page of an embedded form allows the submission to lead on to its redirect address', function () {
    $form = SubscriptionForm::factory()->embedded('https://example.com:8443/thanks?ref=form')->create();

    $response = $this->get(route('subscription-forms.show', $form));

    $response->assertOk();
    expect(cspDirectives($response)['form-action'])->toBe("'self' https://example.com:8443");
});
