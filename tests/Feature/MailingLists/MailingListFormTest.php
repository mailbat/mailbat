<?php

use App\Enums\Permission;
use App\Models\MailingList;
use App\Models\Subscriber;
use Livewire\Livewire;

test('guests are redirected to the login page', function () {
    $mailingList = MailingList::factory()->create();

    $this->get(route('lists.create'))->assertRedirect(route('login'));
    $this->get(route('lists.edit', $mailingList))->assertRedirect(route('login'));
});

test('the edit page is addressed by the uuid', function () {
    $this->actingAs(superAdmin());
    $mailingList = MailingList::factory()->create();

    expect(route('lists.edit', $mailingList))->toContain($mailingList->uuid);

    $this->get(route('lists.edit', $mailingList))
        ->assertOk()
        ->assertSee('<title>'.__('mailing_lists.form.edit_title').' - '.config('app.name').'</title>', false);

    $this->get("/lists/{$mailingList->id}/edit")->assertNotFound();
});

test('a list can be created', function () {
    $this->actingAs(superAdmin());

    $this->get(route('lists.create'))->assertOk();

    Livewire::test('pages::mailing-lists.form-page')
        ->set('name', '  Hírlevél ')
        ->set('description', ' Havi hírlevél. ')
        ->set('requiresDoubleOptIn', true)
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect(route('lists.index'));

    $mailingList = MailingList::sole();

    expect($mailingList->name)->toBe('Hírlevél')
        ->and($mailingList->description)->toBe('Havi hírlevél.')
        ->and($mailingList->requires_double_opt_in)->toBeTrue()
        ->and($mailingList->is_archived)->toBeFalse();
});

test('the name is required and the description is optional', function () {
    $this->actingAs(superAdmin());

    Livewire::test('pages::mailing-lists.form-page')
        ->set('name', '   ')
        ->call('save')
        ->assertHasErrors(['name' => 'required'])
        ->set('name', str_repeat('a', 256))
        ->call('save')
        ->assertHasErrors(['name' => 'max'])
        ->set('name', 'Customers')
        ->call('save')
        ->assertHasNoErrors();

    expect(MailingList::sole()->description)->toBeNull();
});

test('a list can be edited without touching its subscribers or archived state', function () {
    $this->actingAs(superAdmin());
    $mailingList = MailingList::factory()->doubleOptIn()->archived()->create([
        'name' => 'Newsletter',
        'description' => 'Monthly.',
    ]);
    $mailingList->subscribers()->attach(Subscriber::factory()->count(2)->create());

    Livewire::test('pages::mailing-lists.form-page', ['mailingList' => $mailingList])
        ->assertSet('name', 'Newsletter')
        ->assertSet('description', 'Monthly.')
        ->assertSet('requiresDoubleOptIn', true)
        ->set('name', 'Weekly newsletter')
        ->set('description', '')
        ->set('requiresDoubleOptIn', false)
        ->call('save')
        ->assertHasNoErrors();

    $mailingList->refresh();

    expect($mailingList->name)->toBe('Weekly newsletter')
        ->and($mailingList->description)->toBeNull()
        ->and($mailingList->requires_double_opt_in)->toBeFalse()
        ->and($mailingList->is_archived)->toBeTrue()
        ->and($mailingList->subscribers)->toHaveCount(2)
        ->and(MailingList::count())->toBe(1);
});

test('creating and editing need their own permissions', function () {
    $mailingList = MailingList::factory()->create(['name' => 'Newsletter']);
    $this->actingAs(userWithPermissions(Permission::ListsView));

    $this->get(route('lists.index'))
        ->assertOk()
        ->assertDontSee(route('lists.create'))
        ->assertDontSee(route('lists.edit', $mailingList));
    $this->get(route('lists.create'))->assertForbidden();
    $this->get(route('lists.edit', $mailingList))->assertForbidden();

    Livewire::test('pages::mailing-lists.form-page')
        ->set('name', 'New list')
        ->call('save')
        ->assertForbidden();

    Livewire::test('pages::mailing-lists.form-page', ['mailingList' => $mailingList])
        ->set('name', 'Renamed')
        ->call('save')
        ->assertForbidden();

    expect(MailingList::count())->toBe(1)
        ->and($mailingList->fresh()->name)->toBe('Newsletter');

    $this->actingAs(userWithPermissions(Permission::ListsView, Permission::ListsCreate, Permission::ListsUpdate));

    $this->get(route('lists.index'))
        ->assertSee(route('lists.create'))
        ->assertSee(route('lists.edit', $mailingList));
});
