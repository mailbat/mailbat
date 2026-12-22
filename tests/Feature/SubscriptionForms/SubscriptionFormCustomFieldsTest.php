<?php

use App\Enums\CustomFieldType;
use App\Enums\Permission;
use App\Models\CustomField;
use App\Models\MailingList;
use App\Models\Subscriber;
use App\Models\SubscriptionForm;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

beforeEach(function () {
    Mail::fake();
});

test('the custom fields a form asks for are chosen when it is created and edited', function () {
    $this->actingAs(userWithPermissions(Permission::FormsCreate, Permission::FormsUpdate));
    $city = CustomField::factory()->create(['key' => 'city']);
    $age = CustomField::factory()->ofType(CustomFieldType::Number)->create(['key' => 'age']);

    Livewire::test('pages::subscription-forms.form-page')
        ->assertSee($city->label)
        ->set('name', 'Blog')
        ->set('mailingList', MailingList::factory()->create()->uuid)
        ->set('heading', 'Join us')
        ->set('customFieldUuids', [$city->uuid])
        ->call('save')
        ->assertHasNoErrors();

    $form = SubscriptionForm::sole();
    expect($form->customFields->pluck('key')->all())->toBe(['city']);

    Livewire::test('pages::subscription-forms.form-page', ['subscriptionForm' => $form])
        ->assertSet('customFieldUuids', [$city->uuid])
        ->set('customFieldUuids', [$age->uuid])
        ->call('save')
        ->assertHasNoErrors();

    expect($form->refresh()->customFields->pluck('key')->all())->toBe(['age']);
});

test('only existing custom fields can be chosen', function () {
    $this->actingAs(userWithPermissions(Permission::FormsCreate));

    Livewire::test('pages::subscription-forms.form-page')
        ->set('name', 'Blog')
        ->set('mailingList', MailingList::factory()->create()->uuid)
        ->set('heading', 'Join us')
        ->set('customFieldUuids', ['not-a-field'])
        ->call('save')
        ->assertHasErrors('customFieldUuids.0');
});

test('the hosted page and the embed code show the chosen fields only', function () {
    $form = SubscriptionForm::factory()->create();
    $form->customFields()->attach(CustomField::factory()->create(['key' => 'city', 'label' => 'Város']));
    CustomField::factory()->create(['key' => 'company']);

    $this->get(route('subscription-forms.show', $form))
        ->assertOk()
        ->assertSee('Város')
        ->assertSee('name="fields[city]"', false)
        ->assertDontSee('fields[company]', false);

    expect($form->embedCode())->toContain('name="fields[city]"')->not->toContain('fields[company]');
});

test('a visitor\'s answers are saved as attributes of the subscriber', function () {
    $form = SubscriptionForm::factory()->create();
    $form->customFields()->attach([
        CustomField::factory()->create(['key' => 'city'])->id,
        CustomField::factory()->ofType(CustomFieldType::Number)->create(['key' => 'age'])->id,
        CustomField::factory()->create(['key' => 'company'])->id,
    ]);

    $this->post(route('subscription-forms.store', $form), [
        'email' => 'anna@example.com',
        'fields' => ['city' => ' Pécs ', 'age' => '42', 'company' => '', 'other' => 'ignored'],
    ])->assertRedirect(route('subscription-forms.show', $form));

    expect(Subscriber::sole()->attributes)->toEqual(['city' => 'Pécs', 'age' => 42]);
});

test('a number answer is stored as a number, not as text', function (string $answer, int|float $stored) {
    $form = SubscriptionForm::factory()->create();
    $form->customFields()->attach(CustomField::factory()->ofType(CustomFieldType::Number)->create(['key' => 'age']));

    $this->post(route('subscription-forms.store', $form), ['email' => 'anna@example.com', 'fields' => ['age' => $answer]])
        ->assertRedirect(route('subscription-forms.show', $form));

    expect(Subscriber::sole()->attributes['age'])->toBe($stored);
})->with([
    'a whole number' => ['42', 42],
    'a negative whole number' => ['-3', -3],
    'a decimal' => ['4.5', 4.5],
]);

test('the answers are validated by the type of the field', function () {
    $form = SubscriptionForm::factory()->create();
    $form->customFields()->attach(CustomField::factory()->ofType(CustomFieldType::Number)->create(['key' => 'age']));

    $this->post(route('subscription-forms.store', $form), ['email' => 'anna@example.com', 'fields' => ['age' => 'old']])
        ->assertRedirect(route('subscription-forms.show', $form))
        ->assertSessionHasErrors('fields.age');

    expect(Subscriber::count())->toBe(0);
});

test('an existing subscriber keeps the values already stored', function () {
    $form = SubscriptionForm::factory()->create();
    $form->customFields()->attach([
        CustomField::factory()->create(['key' => 'city'])->id,
        CustomField::factory()->create(['key' => 'company'])->id,
    ]);
    $subscriber = Subscriber::factory()->create(['email' => 'anna@example.com', 'attributes' => ['city' => 'Pécs']]);

    $this->post(route('subscription-forms.store', $form), [
        'email' => 'anna@example.com',
        'fields' => ['city' => 'Szeged', 'company' => 'Mailbat Kft.'],
    ]);

    expect($subscriber->refresh()->attributes)->toEqual(['city' => 'Pécs', 'company' => 'Mailbat Kft.']);
});
