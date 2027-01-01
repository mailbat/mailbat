<?php

use App\Actions\ProofOfWorkCaptcha;
use App\Enums\Permission;
use App\Models\Subscriber;
use App\Models\SubscriptionForm;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

beforeEach(function () {
    Mail::fake();
});

/**
 * Solve a challenge the way the browser does: try the numbers until the hash matches.
 *
 * @param  array<string, mixed>  $challenge
 * @param  array<string, mixed>  $overrides
 */
function solvedCaptcha(array $challenge, array $overrides = []): string
{
    $number = 0;

    while (hash('sha256', $challenge['salt'].$number) !== $challenge['challenge']) {
        $number++;
    }

    return base64_encode(json_encode([
        'algorithm' => $challenge['algorithm'],
        'challenge' => $challenge['challenge'],
        'number' => $number,
        'salt' => $challenge['salt'],
        'signature' => $challenge['signature'],
        ...$overrides,
    ]));
}

function captchaForm(): SubscriptionForm
{
    return SubscriptionForm::factory()->create(['requires_captcha' => true]);
}

test('a form with a captcha gives out challenges that any website may fetch', function () {
    $form = captchaForm();

    $response = $this->get(route('subscription-forms.challenge', $form));

    $response->assertOk()
        ->assertHeader('Access-Control-Allow-Origin', '*')
        ->assertJsonStructure(['algorithm', 'challenge', 'salt', 'maxnumber', 'signature'])
        ->assertJsonPath('maxnumber', ProofOfWorkCaptcha::MAX_NUMBER);
});

test('a form without a captcha gives out no challenge', function () {
    $this->get(route('subscription-forms.challenge', SubscriptionForm::factory()->create()))->assertNotFound();
});

test('a submission with a solved challenge subscribes, once', function () {
    $form = captchaForm();
    $solution = solvedCaptcha($this->get(route('subscription-forms.challenge', $form))->json());

    $this->post(route('subscription-forms.store', $form), ['email' => 'anna@example.com', ProofOfWorkCaptcha::FIELD => $solution])
        ->assertRedirect(route('subscription-forms.show', $form))
        ->assertSessionHasNoErrors();
    $this->post(route('subscription-forms.store', $form), ['email' => 'bea@example.com', ProofOfWorkCaptcha::FIELD => $solution])
        ->assertSessionHasErrors('captcha');

    expect(Subscriber::query()->pluck('email')->all())->toBe(['anna@example.com']);
});

test('a submission without a valid solution is sent back to the form page and subscribes nobody', function (Closure $solutionFor) {
    $form = captchaForm();
    $challenge = $this->get(route('subscription-forms.challenge', $form))->json();

    $this->post(route('subscription-forms.store', $form), ['email' => 'anna@example.com', ProofOfWorkCaptcha::FIELD => $solutionFor($challenge, $this)])
        ->assertRedirect(route('subscription-forms.show', $form))
        ->assertSessionHasErrors(['captcha' => __('subscription_forms.public.captcha_failed')]);

    expect(Subscriber::query()->count())->toBe(0);
})->with([
    'none' => fn (array $challenge) => null,
    'not base64 JSON' => fn (array $challenge) => 'nonsense',
    'wrong number' => fn (array $challenge) => solvedCaptcha($challenge, ['number' => -1]),
    'forged signature' => fn (array $challenge) => solvedCaptcha($challenge, ['signature' => hash('sha256', 'forged')]),
    'expired' => function (array $challenge, $test) {
        $solution = solvedCaptcha($challenge);
        $test->travel(ProofOfWorkCaptcha::EXPIRES_IN_MINUTES + 1)->minutes();

        return $solution;
    },
]);

test('a solution is not used up by a submission that fails on other input', function () {
    $form = captchaForm();
    $solution = solvedCaptcha($this->get(route('subscription-forms.challenge', $form))->json());

    $this->post(route('subscription-forms.store', $form), ['email' => 'not an address', ProofOfWorkCaptcha::FIELD => $solution])
        ->assertSessionHasErrors('email')
        ->assertSessionDoesntHaveErrors('captcha');
    $this->post(route('subscription-forms.store', $form), ['email' => 'anna@example.com', ProofOfWorkCaptcha::FIELD => $solution])
        ->assertSessionHasNoErrors();

    expect(Subscriber::query()->count())->toBe(1);
});

test('the hosted page and the embed code of a form with a captcha carry its script and field', function () {
    $form = captchaForm();

    $this->get(route('subscription-forms.show', $form))
        ->assertOk()
        ->assertSee('data-mailbat-captcha="'.route('subscription-forms.challenge', $form).'"', false)
        ->assertSee('name="'.ProofOfWorkCaptcha::FIELD.'"', false)
        ->assertSee(asset('captcha.js'), false);
    expect($form->embedCode())
        ->toContain('data-mailbat-captcha="'.route('subscription-forms.challenge', $form).'"')
        ->toContain('name="'.ProofOfWorkCaptcha::FIELD.'"')
        ->toContain('<script src="'.asset('captcha.js'));
});

test('a form without a captcha carries neither', function () {
    $form = SubscriptionForm::factory()->create();

    $this->get(route('subscription-forms.show', $form))->assertOk()->assertDontSee('captcha.js');
    expect($form->embedCode())->not->toContain('captcha');
});

test('the captcha is switched on in the form editor', function () {
    $this->actingAs(userWithPermissions(Permission::FormsUpdate));
    $form = SubscriptionForm::factory()->create();

    Livewire::test('pages::subscription-forms.form-page', ['subscriptionForm' => $form])
        ->set('requiresCaptcha', true)
        ->call('save')
        ->assertHasNoErrors();

    expect($form->fresh()->requires_captcha)->toBeTrue();
});
