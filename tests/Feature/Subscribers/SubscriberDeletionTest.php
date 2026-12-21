<?php

use App\Enums\Permission;
use App\Models\Role;
use App\Models\Subscriber;
use Livewire\Livewire;

test('a subscriber can be deleted from the edit page after confirming', function () {
    $this->actingAs(superAdmin());
    $subscriber = Subscriber::factory()->create(['email' => 'anna@example.com']);

    $this->get(route('subscribers.edit', $subscriber))
        ->assertSee(__('subscribers.delete.form_button'))
        ->assertSee(__('subscribers.delete.message', ['email' => 'anna@example.com']))
        ->assertSee("\$dispatch('open-modal', 'delete-subscriber')", false)
        ->assertSee('$wire.delete()', false);

    Livewire::test('pages::subscribers.form-page', ['subscriber' => $subscriber])
        ->call('delete')
        ->assertRedirect(route('subscribers.index'));

    expect(Subscriber::count())->toBe(0);
});

test('a subscriber can be deleted from the list after confirming', function () {
    $this->actingAs(superAdmin());
    $subscriber = Subscriber::factory()->create(['email' => 'anna@example.com']);
    Subscriber::factory()->create(['email' => 'peter@example.com']);

    Livewire::test('pages::subscribers.index-page')
        ->call('confirmDelete', $subscriber->uuid)
        ->assertSet('subscriberToDelete', $subscriber->uuid)
        ->assertDispatched('open-modal', name: 'delete-subscriber')
        ->assertSee(__('subscribers.delete.message', ['email' => 'anna@example.com']))
        ->call('deleteSubscriber')
        ->assertSet('subscriberToDelete', null)
        ->assertDontSee('anna@example.com')
        ->assertSee('peter@example.com');

    expect(Subscriber::pluck('email')->all())->toBe(['peter@example.com']);
});

test('deleting the last subscriber of a page goes back a page', function () {
    $this->actingAs(superAdmin());
    Subscriber::factory()->count(26)->create();
    $oldest = Subscriber::orderBy('created_at')->orderBy('id')->first();

    Livewire::test('pages::subscribers.index-page')
        ->call('nextPage')
        ->assertSet('paginators.page', 2)
        ->call('confirmDelete', $oldest->uuid)
        ->call('deleteSubscriber')
        ->assertSet('paginators.page', 1);
});

test('deleting needs the delete permission', function () {
    $subscriber = Subscriber::factory()->create();
    $this->actingAs(userWithPermissions(Permission::SubscribersView, Permission::SubscribersUpdate));

    $this->get(route('subscribers.index'))->assertDontSee(__('subscribers.delete.heading'));
    $this->get(route('subscribers.edit', $subscriber))->assertDontSee(__('subscribers.delete.form_button'));

    Livewire::test('pages::subscribers.form-page', ['subscriber' => $subscriber])
        ->call('delete')
        ->assertForbidden();

    Livewire::test('pages::subscribers.index-page')
        ->call('confirmDelete', $subscriber->uuid)
        ->assertForbidden();

    Livewire::test('pages::subscribers.index-page')
        ->set('subscriberToDelete', $subscriber->uuid)
        ->call('deleteSubscriber')
        ->assertForbidden();

    expect($subscriber->fresh())->not->toBeNull();
});

test('the role delete button opens the confirm modal', function () {
    $this->actingAs(superAdmin());
    $role = Role::create(['name' => 'Editor']);

    $this->get(route('roles.edit', $role))
        ->assertSee("\$dispatch('open-modal', 'delete-role')", false)
        ->assertSee(__('roles.form.delete_confirm'))
        ->assertDontSee('wire:confirm', false);
});
