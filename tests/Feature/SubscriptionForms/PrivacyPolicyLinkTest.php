<?php

use App\Enums\SettingField;
use App\Models\MailingList;
use App\Models\Setting;
use App\Models\Subscriber;
use App\Models\SubscriptionForm;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;

/**
 * The public pages that carry the privacy policy link, by name.
 *
 * @return array<string, string>
 */
function publicSubscriptionPages(): array
{
    $form = SubscriptionForm::factory()->create();
    $mailingList = MailingList::factory()->doubleOptIn()->create();
    $subscriber = Subscriber::factory()->unconfirmed()->create();
    $mailingList->subscribers()->attach($subscriber);

    return [
        'subscription form' => route('subscription-forms.show', $form),
        'confirmation' => URL::signedRoute('subscriptions.confirm', [$subscriber, $mailingList]),
        'unsubscribe' => $subscriber->unsubscribeUrl(),
    ];
}

test('the subscription, confirmation and unsubscribe pages link to the privacy policy', function () {
    Setting::setValue(SettingField::SitePrivacyPolicyUrl->value, 'https://example.com/privacy');

    foreach (publicSubscriptionPages() as $url) {
        $this->get($url)
            ->assertOk()
            ->assertSeeHtml('href="https://example.com/privacy"')
            ->assertSeeHtml('data-test="privacy-policy-link"');
    }
});

test('the pages show no link while no address is set', function () {
    foreach (publicSubscriptionPages() as $url) {
        $this->get($url)->assertOk()->assertDontSeeHtml('data-test="privacy-policy-link"');
    }
});

test('the forms have an acceptance checkbox only while the address is set', function () {
    $hosted = SubscriptionForm::factory()->create();
    $embedded = SubscriptionForm::factory()->embedded()->create();

    $this->get(route('subscription-forms.show', $hosted))->assertDontSeeHtml('name="privacy"');
    expect($embedded->embedCode())->not->toContain('name="privacy"');

    Setting::setValue(SettingField::SitePrivacyPolicyUrl->value, 'https://example.com/privacy');

    $this->get(route('subscription-forms.show', $hosted))->assertSeeHtml('name="privacy"')->assertSeeHtml('data-test="privacy-consent"');
    expect($embedded->embedCode())->toContain('name="privacy"')->toContain('href="https://example.com/privacy"');
});

test('a subscription needs the acceptance while the address is set', function () {
    Mail::fake();
    $form = SubscriptionForm::factory()->create();

    $this->post(route('subscription-forms.store', $form), ['email' => 'anna@example.com'])->assertRedirect();
    expect(Subscriber::count())->toBe(1);

    Setting::setValue(SettingField::SitePrivacyPolicyUrl->value, 'https://example.com/privacy');

    $this->post(route('subscription-forms.store', $form), ['email' => 'bela@example.com'])->assertSessionHasErrors('privacy');
    expect(Subscriber::where('email', 'bela@example.com')->exists())->toBeFalse();

    $this->post(route('subscription-forms.store', $form), ['email' => 'bela@example.com', 'privacy' => '1'])->assertSessionHasNoErrors();
    expect(Subscriber::where('email', 'bela@example.com')->exists())->toBeTrue();
});

test('the form page warns while the address is not set, when creating and editing', function () {
    $this->actingAs(superAdmin());
    $form = SubscriptionForm::factory()->create();

    Livewire::test('pages::subscription-forms.form-page')->assertSeeHtml('data-test="privacy-policy-warning"');
    Livewire::test('pages::subscription-forms.form-page', ['subscriptionForm' => $form])->assertSeeHtml('data-test="privacy-policy-warning"');

    Setting::setValue(SettingField::SitePrivacyPolicyUrl->value, 'https://example.com/privacy');

    Livewire::test('pages::subscription-forms.form-page')->assertDontSeeHtml('data-test="privacy-policy-warning"');
    Livewire::test('pages::subscription-forms.form-page', ['subscriptionForm' => $form])->assertDontSeeHtml('data-test="privacy-policy-warning"');
});

test('the address is saved on the system settings page and has to be a url', function () {
    $this->actingAs(superAdmin());

    Livewire::test('pages::system-settings.index-page')
        ->set('values.site.privacy_policy_url', 'not a url')
        ->call('save')
        ->assertHasErrors('values.site.privacy_policy_url')
        ->set('values.site.privacy_policy_url', 'https://example.com/privacy')
        ->call('save')
        ->assertHasNoErrors();

    expect(Setting::getValue(SettingField::SitePrivacyPolicyUrl->value))->toBe('https://example.com/privacy');
});
