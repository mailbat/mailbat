<?php

use App\Enums\CustomFieldType;
use App\Enums\Permission;
use App\Models\CustomField;
use App\Models\Subscriber;
use Livewire\Livewire;

test('guests and users without permission cannot reach the pages', function () {
    $field = CustomField::factory()->create();

    $this->get(route('fields.index'))->assertRedirect(route('login'));

    $this->actingAs(userWithPermissions(Permission::SubscribersView));
    $this->get(route('fields.index'))->assertForbidden();
    $this->get(route('fields.create'))->assertForbidden();
    $this->get(route('fields.edit', $field))->assertForbidden();
});

test('the index lists and searches the fields with how many subscribers filled them in', function () {
    $this->actingAs(userWithPermissions(Permission::FieldsView));
    $city = CustomField::factory()->create(['key' => 'city', 'label' => 'Város']);
    CustomField::factory()->create(['key' => 'company', 'label' => 'Cég']);
    Subscriber::factory()->create(['attributes' => ['city' => 'Pécs']]);
    Subscriber::factory()->create(['attributes' => ['city' => '']]);
    Subscriber::factory()->create(['attributes' => null]);

    $page = Livewire::test('pages::custom-fields.index-page');

    expect($page->instance()->fields->firstWhere('key', 'city')->filled_count)->toBe(1);

    $page
        ->assertSee('Város')
        ->assertSee('Cég')
        ->assertSee('{{ city }}')
        ->set('search', 'vár')
        ->assertSee('Város')
        ->assertDontSee('Cég');

    expect($city->subscribersFilledCount())->toBe(1);
});

test('a field can be created', function () {
    $this->actingAs(userWithPermissions(Permission::FieldsCreate));

    Livewire::test('pages::custom-fields.form-page')
        ->set('label', ' Város ')
        ->set('key', ' city ')
        ->set('type', 'text')
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect(route('fields.index'));

    $field = CustomField::sole();

    expect($field->key)->toBe('city')
        ->and($field->label)->toBe('Város')
        ->and($field->type)->toBe(CustomFieldType::Text);
});

test('the key has to be a unique, safe name that no built-in or reserved tag uses', function (string $key) {
    $this->actingAs(userWithPermissions(Permission::FieldsCreate));
    CustomField::factory()->create(['key' => 'city']);

    Livewire::test('pages::custom-fields.form-page')
        ->set('label', 'Mező')
        ->set('key', $key)
        ->call('save')
        ->assertHasErrors('key');

    expect(CustomField::count())->toBe(1);
})->with(['city', 'first_name', 'email', 'unsubscribe_url', 'preferences_url', 'webversion_url', 'has space', '1st', 'a->b', '']);

test('the key of a saved field cannot be changed', function () {
    $this->actingAs(userWithPermissions(Permission::FieldsUpdate));
    $field = CustomField::factory()->create(['key' => 'city', 'label' => 'Város']);

    Livewire::test('pages::custom-fields.form-page', ['customField' => $field])
        ->set('key', 'town')
        ->set('label', 'Település')
        ->set('type', 'number')
        ->call('save')
        ->assertHasNoErrors();

    expect($field->refresh()->key)->toBe('city')
        ->and($field->label)->toBe('Település')
        ->and($field->type)->toBe(CustomFieldType::Number);
});

test('deleting a field keeps the values saved on the subscribers', function () {
    $this->actingAs(userWithPermissions(Permission::FieldsView, Permission::FieldsDelete));
    $field = CustomField::factory()->create(['key' => 'city']);
    $subscriber = Subscriber::factory()->create(['attributes' => ['city' => 'Pécs']]);

    Livewire::test('pages::custom-fields.index-page')
        ->call('confirmDelete', $field->uuid)
        ->call('delete');

    expect(CustomField::count())->toBe(0)
        ->and($subscriber->refresh()->attributes)->toBe(['city' => 'Pécs']);
});

test('deleting needs the delete permission', function () {
    $this->actingAs(userWithPermissions(Permission::FieldsView));
    $field = CustomField::factory()->create();

    Livewire::test('pages::custom-fields.index-page')
        ->call('confirmDelete', $field->uuid)
        ->assertForbidden();
});

test('the subscriber form edits the defined fields with their own inputs', function () {
    $this->actingAs(superAdmin());
    CustomField::factory()->create(['key' => 'city', 'label' => 'Város']);
    CustomField::factory()->ofType(CustomFieldType::Number)->create(['key' => 'age', 'label' => 'Kor']);
    CustomField::factory()->ofType(CustomFieldType::Date)->create(['key' => 'birthday', 'label' => 'Születésnap']);

    Livewire::test('pages::subscribers.form-page')
        ->assertSee('Város')
        ->assertSeeHtml('type="number"')
        ->assertSeeHtml('type="date"')
        ->set('email', 'anna@example.com')
        ->set('fieldValues.city', ' Pécs ')
        ->set('fieldValues.age', '42')
        ->set('fieldValues.birthday', '1984-05-17')
        ->call('save')
        ->assertHasNoErrors();

    expect(Subscriber::sole()->attributes)->toEqual(['city' => 'Pécs', 'age' => 42, 'birthday' => '1984-05-17']);
});

test('the values of the defined fields are validated by their type', function () {
    $this->actingAs(superAdmin());
    CustomField::factory()->ofType(CustomFieldType::Number)->create(['key' => 'age']);
    CustomField::factory()->ofType(CustomFieldType::Date)->create(['key' => 'birthday']);

    Livewire::test('pages::subscribers.form-page')
        ->set('email', 'anna@example.com')
        ->set('fieldValues.age', 'old')
        ->set('fieldValues.birthday', 'yesterday')
        ->call('save')
        ->assertHasErrors(['fieldValues.age', 'fieldValues.birthday']);

    expect(Subscriber::count())->toBe(0);
});

test('a defined field is loaded and cleared separately from the other attributes', function () {
    $this->actingAs(superAdmin());
    CustomField::factory()->create(['key' => 'city']);
    $subscriber = Subscriber::factory()->create(['attributes' => ['city' => 'Pécs', 'company' => 'Mailbat Kft.']]);

    Livewire::test('pages::subscribers.form-page', ['subscriber' => $subscriber])
        ->assertSet('fieldValues.city', 'Pécs')
        ->assertSet('customAttributes.0.key', 'company')
        ->assertCount('customAttributes', 1)
        ->set('fieldValues.city', '')
        ->call('save')
        ->assertHasNoErrors();

    expect($subscriber->refresh()->attributes)->toBe(['company' => 'Mailbat Kft.']);
});

test('an other attribute cannot reuse the key of a defined field', function () {
    $this->actingAs(superAdmin());
    CustomField::factory()->create(['key' => 'city']);

    Livewire::test('pages::subscribers.form-page')
        ->set('email', 'anna@example.com')
        ->call('addAttribute')
        ->set('customAttributes.0.key', 'city')
        ->set('customAttributes.0.value', 'Pécs')
        ->call('save')
        ->assertHasErrors('customAttributes.0.key');
});

test('the values a subscriber already has keep their type when left unchanged', function () {
    $this->actingAs(superAdmin());
    CustomField::factory()->ofType(CustomFieldType::Number)->create(['key' => 'age']);
    $subscriber = Subscriber::factory()->create(['attributes' => ['age' => 42.5]]);

    Livewire::test('pages::subscribers.form-page', ['subscriber' => $subscriber])
        ->call('save')
        ->assertHasNoErrors();

    expect($subscriber->refresh()->attributes)->toBe(['age' => 42.5]);
});
