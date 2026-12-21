<?php

use App\Enums\Permission;
use App\Enums\SubscriptionFormType;
use App\Models\MailingList;
use App\Models\SubscriptionForm;
use Illuminate\Support\Js;
use Livewire\Livewire;

test('guests are redirected to the login page', function () {
    $form = SubscriptionForm::factory()->create();

    $this->get(route('forms.index'))->assertRedirect(route('login'));
    $this->get(route('forms.create'))->assertRedirect(route('login'));
    $this->get(route('forms.edit', $form))->assertRedirect(route('login'));
});

test('each page needs its permission', function (string $routeName, Permission $permission) {
    $form = SubscriptionForm::factory()->create();
    $url = route($routeName, $routeName === 'forms.edit' ? $form : []);

    $this->actingAs(userWithPermissions())->get($url)->assertForbidden();
    $this->actingAs(userWithPermissions($permission))->get($url)->assertOk();
})->with([
    'index' => ['forms.index', Permission::FormsView],
    'create' => ['forms.create', Permission::FormsCreate],
    'edit' => ['forms.edit', Permission::FormsUpdate],
]);

test('the index lists the forms with their list, type and status', function () {
    $this->actingAs(userWithPermissions(Permission::FormsView));
    SubscriptionForm::factory()->for(MailingList::factory()->state(['name' => 'Newsletter']))->create(['name' => 'Blog footer']);
    SubscriptionForm::factory()->embedded()->inactive()->create(['name' => 'Shop popup']);

    $response = $this->get(route('forms.index'));

    $response->assertOk()
        ->assertSee('Blog footer')
        ->assertSee('Newsletter')
        ->assertSee('Shop popup')
        ->assertSee(SubscriptionFormType::Embedded->label())
        ->assertSee(__('subscription_forms.statuses.inactive'));
});

test('a hosted form can be created and opens for editing', function () {
    $this->actingAs(userWithPermissions(Permission::FormsCreate, Permission::FormsUpdate));
    $mailingList = MailingList::factory()->create();

    $component = Livewire::test('pages::subscription-forms.form-page')
        ->set('name', ' Blog footer ')
        ->set('mailingList', $mailingList->uuid)
        ->set('heading', ' Join us ')
        ->set('description', 'Monthly news.')
        ->set('collectsNames', false)
        ->set('buttonLabel', 'Sign up')
        ->set('redirectUrl', 'https://example.com/thanks')
        ->call('save');

    $form = SubscriptionForm::sole();
    $component->assertHasNoErrors()->assertRedirect(route('forms.edit', $form));
    expect($form)
        ->mailing_list_id->toBe($mailingList->id)
        ->name->toBe('Blog footer')
        ->type->toBe(SubscriptionFormType::Hosted)
        ->heading->toBe('Join us')
        ->description->toBe('Monthly news.')
        ->collects_names->toBeFalse()
        ->button_label->toBe('Sign up')
        ->success_message->toBeNull()
        ->is_active->toBeTrue()
        // A hosted form shows its success text itself, so it keeps no redirect address.
        ->redirect_url->toBeNull();
});

test('an embedded form keeps its redirect address', function () {
    $this->actingAs(userWithPermissions(Permission::FormsCreate));

    Livewire::test('pages::subscription-forms.form-page')
        ->set('name', 'Shop popup')
        ->set('mailingList', MailingList::factory()->create()->uuid)
        ->set('type', SubscriptionFormType::Embedded->value)
        ->set('heading', 'Join us')
        ->set('redirectUrl', 'https://example.com/thanks')
        ->call('save')
        ->assertHasNoErrors();

    expect(SubscriptionForm::sole())
        ->type->toBe(SubscriptionFormType::Embedded)
        ->redirect_url->toBe('https://example.com/thanks');
});

test('the required fields, the list and the redirect address are validated', function () {
    $this->actingAs(userWithPermissions(Permission::FormsCreate));
    $archivedList = MailingList::factory()->archived()->create();

    Livewire::test('pages::subscription-forms.form-page')
        ->set('mailingList', $archivedList->uuid)
        ->set('type', SubscriptionFormType::Embedded->value)
        ->set('buttonLabel', '')
        ->set('redirectUrl', 'javascript:alert(1)')
        ->call('save')
        ->assertHasErrors(['name' => 'required', 'heading' => 'required', 'buttonLabel' => 'required', 'mailingList', 'redirectUrl']);

    expect(SubscriptionForm::count())->toBe(0);
});

test('a form can be edited, and keeps its archived list', function () {
    $this->actingAs(userWithPermissions(Permission::FormsUpdate));
    $archivedList = MailingList::factory()->archived()->create();
    $form = SubscriptionForm::factory()->for($archivedList)->create();

    Livewire::test('pages::subscription-forms.form-page', ['subscriptionForm' => $form])
        ->assertSet('mailingList', $archivedList->uuid)
        ->set('heading', 'New heading')
        ->set('isActive', false)
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect(route('forms.index'));

    expect($form->fresh())
        ->heading->toBe('New heading')
        ->is_active->toBeFalse()
        ->mailing_list_id->toBe($archivedList->id);
});

test('saving needs the matching permission', function () {
    $form = SubscriptionForm::factory()->create();
    $this->actingAs(userWithPermissions(Permission::FormsView));

    Livewire::test('pages::subscription-forms.form-page', ['subscriptionForm' => $form])
        ->set('heading', 'Changed')
        ->call('save')
        ->assertForbidden();

    expect($form->fresh()->heading)->not->toBe('Changed');
});

test('the edit page shows the link of a hosted form and the code of an embedded one', function () {
    $this->actingAs(userWithPermissions(Permission::FormsUpdate));
    $hosted = SubscriptionForm::factory()->create();
    $embedded = SubscriptionForm::factory()->embedded()->create(['description' => 'Monthly news.', 'collects_names' => true]);

    $this->get(route('forms.edit', $hosted))->assertOk()->assertSee(route('subscription-forms.show', $hosted));
    // Copied as it is, so the code must not carry Livewire's morph markers of the page it is shown on.
    $this->get(route('forms.edit', $embedded))
        ->assertOk()
        ->assertSee(e($embedded->embedCode()), false)
        ->assertDontSee(e('<!--[if BLOCK]>'), false);
});

test('a form can be deleted with the delete permission', function () {
    $form = SubscriptionForm::factory()->create();

    $this->actingAs(userWithPermissions(Permission::FormsView));
    Livewire::test('pages::subscription-forms.index-page')->call('confirmDelete', $form->uuid)->assertForbidden();

    $this->actingAs(userWithPermissions(Permission::FormsView, Permission::FormsDelete));
    Livewire::test('pages::subscription-forms.index-page')
        ->call('confirmDelete', $form->uuid)
        ->call('deleteForm')
        ->assertHasNoErrors();

    $this->assertModelMissing($form);
    $this->assertModelExists($form->mailingList);
});

test('the lists menu groups the lists and the forms', function () {
    $this->actingAs(userWithPermissions(Permission::ListsView, Permission::FormsView));

    $response = $this->get(route('forms.index'));

    $response->assertOk()->assertSeeInOrder([route('lists.index'), route('forms.index')]);
});

test('the lists menu shows only the pages the user may open', function () {
    $this->actingAs(userWithPermissions(Permission::FormsView));

    $response = $this->get(route('forms.index'));

    $response->assertOk()->assertDontSee('href="'.route('lists.index').'"', false);
});

test('the copy button copies the text given to Alpine, not an uncompiled Blade directive', function (Closure $makeForm, Closure $publishedText) {
    $this->actingAs(userWithPermissions(Permission::FormsUpdate));
    $form = $makeForm();

    $response = $this->get(route('forms.edit', $form));

    // Blade does not compile directives in the attributes of a component tag, so @js there reaches the browser as it is.
    $response->assertOk()
        ->assertSee('publishedText: '.e(Js::from($publishedText($form))), false)
        ->assertSee('navigator.clipboard.writeText(publishedText)', false)
        ->assertDontSee('@js(', false);
})->with([
    'hosted link' => [fn () => SubscriptionForm::factory()->create(), fn (SubscriptionForm $form): string => route('subscription-forms.show', $form)],
    'embed code' => [fn () => SubscriptionForm::factory()->embedded()->create(), fn (SubscriptionForm $form): string => $form->embedCode()],
]);
