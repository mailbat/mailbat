<?php

use App\Enums\SubscriberStatus;
use App\Mail\SubscriptionConfirmationMail;
use App\Models\MailingList;
use App\Models\MailingListSubscription;
use App\Models\Subscriber;
use App\Models\SubscriptionForm;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Mail;

beforeEach(function () {
    Mail::fake();
});

test('the hosted page shows the form of the list', function () {
    $form = SubscriptionForm::factory()->create(['heading' => 'Join our newsletter', 'button_label' => 'Sign me up']);

    $response = $this->get(route('subscription-forms.show', $form));

    $response->assertOk()
        ->assertSee('Join our newsletter')
        ->assertSee('Sign me up')
        ->assertSee('name="first_name"', false)
        ->assertSee('name="website"', false);
});

test('the name fields are left out when the form does not collect names', function () {
    $form = SubscriptionForm::factory()->withoutNames()->create();

    $response = $this->get(route('subscription-forms.show', $form));

    $response->assertOk()->assertDontSee('name="first_name"', false)->assertDontSee('name="last_name"', false);
});

test('a visitor subscribes to a list without double opt-in', function () {
    $form = SubscriptionForm::factory()->create();

    $response = $this->post(route('subscription-forms.store', $form), [
        'email' => '  Anna@Example.com ',
        'first_name' => 'Anna',
        'last_name' => 'Kovács',
    ]);

    $response->assertRedirect(route('subscription-forms.show', $form));
    $subscriber = Subscriber::sole();
    expect($subscriber)
        ->email->toBe('anna@example.com')
        ->first_name->toBe('Anna')
        ->last_name->toBe('Kovács')
        ->status->toBe(SubscriberStatus::Subscribed);
    expect($form->mailingList->subscribers()->whereKey($subscriber->id)->exists())->toBeTrue();
    expect($form->fresh()->submissions_count)->toBe(1);
    Mail::assertNothingQueued();
    $this->followRedirects($response)->assertOk()->assertSee(__('subscription_forms.public.success'));
});

test('a visitor of a double opt-in list waits for confirmation and gets the confirmation mail', function () {
    $form = SubscriptionForm::factory()->for(MailingList::factory()->doubleOptIn())->create();

    $response = $this->post(route('subscription-forms.store', $form), ['email' => 'anna@example.com']);

    expect(Subscriber::sole()->status)->toBe(SubscriberStatus::Unconfirmed);
    Mail::assertQueued(SubscriptionConfirmationMail::class, fn (SubscriptionConfirmationMail $mail): bool => $mail->hasTo('anna@example.com'));
    $this->followRedirects($response)->assertSee(__('subscription_forms.public.success_double_opt_in'));
});

test('the form shows its own success text when it has one', function () {
    $form = SubscriptionForm::factory()->create(['success_message' => 'Welcome aboard!']);

    $response = $this->post(route('subscription-forms.store', $form), ['email' => 'anna@example.com']);

    $this->followRedirects($response)->assertSee('Welcome aboard!');
});

test('an existing subscriber is put on the list and keeps the stored name', function () {
    $form = SubscriptionForm::factory()->create();
    $subscriber = Subscriber::factory()->create(['email' => 'anna@example.com', 'first_name' => 'Anna', 'last_name' => null]);

    $this->post(route('subscription-forms.store', $form), ['email' => 'anna@example.com', 'first_name' => 'Hacker', 'last_name' => 'Kovács']);

    expect($subscriber->fresh())
        ->first_name->toBe('Anna')
        ->last_name->toBe('Kovács')
        ->status->toBe(SubscriberStatus::Subscribed);
    expect(Subscriber::count())->toBe(1);
    expect($form->mailingList->subscribers()->whereKey($subscriber->id)->exists())->toBeTrue();
});

test('a subscriber who unsubscribed signs up again like a new address', function () {
    $form = SubscriptionForm::factory()->for(MailingList::factory()->doubleOptIn())->create();
    $subscriber = Subscriber::factory()->unsubscribed()->create(['email' => 'anna@example.com']);

    $this->post(route('subscription-forms.store', $form), ['email' => 'anna@example.com']);

    expect($subscriber->fresh()->status)->toBe(SubscriberStatus::Unconfirmed);
    Mail::assertQueued(SubscriptionConfirmationMail::class, 1);
});

test('a bounced address stays bounced', function () {
    $form = SubscriptionForm::factory()->create();
    $subscriber = Subscriber::factory()->bounced()->create(['email' => 'anna@example.com']);

    $this->post(route('subscription-forms.store', $form), ['email' => 'anna@example.com']);

    expect($subscriber->fresh()->status)->toBe(SubscriberStatus::Bounced);
});

test('an address already on the list is left as it is and gets the same answer', function () {
    $mailingList = MailingList::factory()->doubleOptIn()->create();
    $form = SubscriptionForm::factory()->for($mailingList)->create();
    $subscriber = Subscriber::factory()->unconfirmed()->create(['email' => 'anna@example.com', 'first_name' => null]);
    $mailingList->subscribers()->attach($subscriber);
    Mail::fake();

    $response = $this->post(route('subscription-forms.store', $form), ['email' => 'anna@example.com', 'first_name' => 'Anna']);

    $response->assertRedirect(route('subscription-forms.show', $form));
    expect($subscriber->fresh()->first_name)->toBeNull();
    Mail::assertNothingQueued();
});

test('a filled honeypot gets the success answer but subscribes nobody', function () {
    $form = SubscriptionForm::factory()->create();

    $response = $this->post(route('subscription-forms.store', $form), ['email' => 'bot@example.com', 'website' => 'https://spam.example']);

    $response->assertRedirect(route('subscription-forms.show', $form));
    expect(Subscriber::count())->toBe(0)->and($form->fresh()->submissions_count)->toBe(0);
});

test('invalid input is sent back to the form page with the errors, also from an embedded form', function () {
    $form = SubscriptionForm::factory()->embedded('https://example.com/thanks')->create();

    $response = $this->from('https://other-site.example/signup')
        ->post(route('subscription-forms.store', $form), ['email' => 'not-an-email', 'first_name' => 'Anna']);

    $response->assertRedirect(route('subscription-forms.show', $form))
        ->assertSessionHasErrors('email')
        ->assertSessionHasInput('first_name', 'Anna');
    expect(Subscriber::count())->toBe(0);
});

test('the names are not stored from a form that does not collect them', function () {
    $form = SubscriptionForm::factory()->withoutNames()->create();

    $this->post(route('subscription-forms.store', $form), ['email' => 'anna@example.com', 'first_name' => 'Anna']);

    expect(Subscriber::sole()->first_name)->toBeNull();
});

test('an embedded form sends the visitor to its redirect address', function () {
    $form = SubscriptionForm::factory()->embedded('https://example.com/thanks')->create();

    $response = $this->post(route('subscription-forms.store', $form), ['email' => 'anna@example.com']);

    $response->assertRedirect('https://example.com/thanks');
    expect(Subscriber::count())->toBe(1);
});

test('an embedded form without a redirect address shows the success text on the form page', function () {
    $form = SubscriptionForm::factory()->embedded()->create();

    $response = $this->post(route('subscription-forms.store', $form), ['email' => 'anna@example.com']);

    $response->assertRedirect(route('subscription-forms.show', $form));
});

test('the form posts without a CSRF token, as embedded forms post from other websites', function () {
    // CSRF protection is switched off in tests, so the exclusion is checked on the middleware configuration.
    expect(app(PreventRequestForgery::class)->getExcludedPaths())->toContain('subscribe/*');
});

test('an inactive form or one of an archived list takes no subscriptions', function (Closure $makeForm) {
    $form = $makeForm();

    $this->get(route('subscription-forms.show', $form))->assertOk()->assertSee(__('subscription_forms.public.unavailable_heading'));
    $this->post(route('subscription-forms.store', $form), ['email' => 'anna@example.com'])
        ->assertOk()
        ->assertSee(__('subscription_forms.public.unavailable_heading'));

    expect(Subscriber::count())->toBe(0);
})->with([
    'inactive form' => [fn () => SubscriptionForm::factory()->inactive()->create()],
    'archived list' => [fn () => SubscriptionForm::factory()->for(MailingList::factory()->archived())->create()],
]);

test('the submissions are rate limited per visitor and form', function () {
    $form = SubscriptionForm::factory()->create();

    foreach (range(1, 5) as $attempt) {
        $this->post(route('subscription-forms.store', $form), ['email' => "visitor{$attempt}@example.com"])->assertRedirect();
    }

    $this->post(route('subscription-forms.store', $form), ['email' => 'visitor6@example.com'])->assertTooManyRequests();
    expect(Subscriber::count())->toBe(5);
});

test('an unknown form is not found', function () {
    $this->get('/subscribe/00000000-0000-0000-0000-000000000000')->assertNotFound();
});

test('the embed code posts to the form and carries the honeypot', function () {
    $form = SubscriptionForm::factory()->embedded()->withoutNames()->create(['heading' => 'Join <us>', 'button_label' => 'Go']);

    $code = $form->embedCode();

    expect($code)
        ->toContain('action="'.route('subscription-forms.store', $form).'"')
        ->toContain('name="email"')
        ->toContain('name="website"')
        ->toContain('Join &lt;us&gt;')
        ->not->toContain('name="first_name"')
        ->not->toContain('_token');
});

test('a subscribed address signing up on a double opt-in form gets the confirmation mail and waits for it on that list', function () {
    $mailingList = MailingList::factory()->doubleOptIn()->create();
    $form = SubscriptionForm::factory()->for($mailingList)->create();
    $subscriber = Subscriber::factory()->create(['email' => 'anna@example.com']);

    $this->post(route('subscription-forms.store', $form), ['email' => 'anna@example.com'])->assertRedirect();

    expect($subscriber->fresh()->status)->toBe(SubscriberStatus::Subscribed);
    $this->assertDatabaseHas('mailing_list_subscriber', [
        'mailing_list_id' => $mailingList->id,
        'subscriber_id' => $subscriber->id,
        'requires_confirmation' => true,
        'confirmed_at' => null,
    ]);
    Mail::assertQueued(SubscriptionConfirmationMail::class, fn (SubscriptionConfirmationMail $mail): bool => $mail->hasTo('anna@example.com')
        && $mail->mailingList->is($mailingList));
});

test('an address still waiting for confirmation gets the confirmation mail again when it signs up again', function () {
    $form = SubscriptionForm::factory()->for(MailingList::factory()->doubleOptIn())->create();
    $this->post(route('subscription-forms.store', $form), ['email' => 'anna@example.com']);
    $this->travel(MailingListSubscription::CONFIRMATION_MAIL_INTERVAL_MINUTES)->minutes();

    $response = $this->post(route('subscription-forms.store', $form), ['email' => 'anna@example.com']);

    Mail::assertQueued(SubscriptionConfirmationMail::class, 2);
    expect(Subscriber::sole()->status)->toBe(SubscriberStatus::Unconfirmed);
    $this->followRedirects($response)->assertOk()->assertSee(__('subscription_forms.public.success_double_opt_in'));
});

test('the confirmation mail is not sent again sooner than the interval', function () {
    $form = SubscriptionForm::factory()->for(MailingList::factory()->doubleOptIn())->create();
    $this->post(route('subscription-forms.store', $form), ['email' => 'anna@example.com']);
    $this->travel(MailingListSubscription::CONFIRMATION_MAIL_INTERVAL_MINUTES - 1)->minutes();

    $this->post(route('subscription-forms.store', $form), ['email' => 'anna@example.com'])->assertRedirect();

    Mail::assertQueued(SubscriptionConfirmationMail::class, 1);
});

test('a confirmed membership gets no confirmation mail when the address signs up again', function () {
    $mailingList = MailingList::factory()->doubleOptIn()->create();
    $form = SubscriptionForm::factory()->for($mailingList)->create();
    $subscriber = Subscriber::factory()->create(['email' => 'anna@example.com']);
    $mailingList->subscribers()->attach($subscriber, ['confirmed_at' => now()]);

    $this->post(route('subscription-forms.store', $form), ['email' => 'anna@example.com'])->assertRedirect();

    Mail::assertNothingQueued();
});

test('an address that unsubscribed signs up again on the form of the same list', function () {
    $mailingList = MailingList::factory()->create();
    $form = SubscriptionForm::factory()->for($mailingList)->create(['name' => 'Footer form']);
    $subscriber = Subscriber::factory()->create(['email' => 'anna@example.com']);
    $mailingList->subscribers()->attach($subscriber);
    $subscriber->unsubscribe();

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.5'])
        ->post(route('subscription-forms.store', $form), ['email' => 'anna@example.com'])
        ->assertRedirect();

    expect($subscriber->fresh()->status)->toBe(SubscriberStatus::Subscribed);
    $this->assertDatabaseHas('mailing_list_subscriber', [
        'mailing_list_id' => $mailingList->id,
        'subscriber_id' => $subscriber->id,
        'source' => 'form',
        'source_name' => 'Footer form',
        'ip_address' => '203.0.113.5',
        'unsubscribed_at' => null,
    ]);
});

test('an address that unsubscribed from a double opt-in list has to confirm it again when it signs up again', function () {
    $mailingList = MailingList::factory()->doubleOptIn()->create();
    $form = SubscriptionForm::factory()->for($mailingList)->create();
    $subscriber = Subscriber::factory()->create(['email' => 'anna@example.com']);
    $mailingList->subscribers()->attach($subscriber, ['confirmed_at' => now()]);
    $subscriber->unsubscribe();

    $this->post(route('subscription-forms.store', $form), ['email' => 'anna@example.com'])->assertRedirect();

    expect($subscriber->fresh()->status)->toBe(SubscriberStatus::Unconfirmed);
    $this->assertDatabaseHas('mailing_list_subscriber', [
        'subscriber_id' => $subscriber->id,
        'requires_confirmation' => true,
        'confirmed_at' => null,
        'unsubscribed_at' => null,
    ]);
    Mail::assertQueued(SubscriptionConfirmationMail::class, fn (SubscriptionConfirmationMail $mail): bool => $mail->hasTo('anna@example.com'));
});

test('signing up again brings back only the list of the form', function () {
    [$formList, $otherList] = MailingList::factory()->count(2)->create();
    $form = SubscriptionForm::factory()->for($formList)->create();
    $subscriber = Subscriber::factory()->create(['email' => 'anna@example.com']);
    $subscriber->mailingLists()->attach([$formList->id, $otherList->id]);
    $subscriber->unsubscribe();

    $this->post(route('subscription-forms.store', $form), ['email' => 'anna@example.com'])->assertRedirect();

    expect($subscriber->activeMailingLists()->pluck('mailing_lists.id')->all())->toBe([$formList->id]);
});

test('a bounced address on the list stays bounced when it signs up again', function () {
    $mailingList = MailingList::factory()->create();
    $form = SubscriptionForm::factory()->for($mailingList)->create();
    $subscriber = Subscriber::factory()->bounced()->create(['email' => 'anna@example.com']);
    $mailingList->subscribers()->attach($subscriber);

    $this->post(route('subscription-forms.store', $form), ['email' => 'anna@example.com'])->assertRedirect();

    expect($subscriber->fresh()->status)->toBe(SubscriberStatus::Bounced);
    Mail::assertNothingQueued();
});
