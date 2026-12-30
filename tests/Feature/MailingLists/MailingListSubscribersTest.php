<?php

use App\Enums\Permission;
use App\Models\MailingList;
use App\Models\Subscriber;
use Livewire\Livewire;

test('guests are redirected to the login page', function () {
    $this->get(route('lists.subscribers', MailingList::factory()->create()))->assertRedirect(route('login'));
});

test('the members of a list are shown, newest first, and the list links to them', function () {
    $this->actingAs(userWithPermissions(Permission::ListsView));
    $mailingList = MailingList::factory()->create(['name' => 'Newsletter']);
    $older = Subscriber::factory()->create(['email' => 'older@example.com']);
    $newer = Subscriber::factory()->create(['email' => 'newer@example.com']);
    Subscriber::factory()->create(['email' => 'outsider@example.com']);
    $mailingList->subscribers()->attach($older, ['created_at' => now()->subDay(), 'updated_at' => now()->subDay()]);
    $mailingList->subscribers()->attach($newer);

    $this->get(route('lists.index'))->assertSee(route('lists.subscribers', $mailingList));

    $this->get(route('lists.subscribers', $mailingList))
        ->assertOk()
        ->assertSee('Newsletter')
        ->assertSee(__('mailing_lists.members.count', ['count' => 2]))
        ->assertSeeInOrder(['newer@example.com', 'older@example.com'])
        ->assertSee(now()->subDay()->translatedFormat(__('formats.datetime')))
        ->assertDontSee('outsider@example.com')
        ->assertDontSee(__('mailing_lists.members.add.button'));
});

test('the members can be searched', function () {
    $this->actingAs(superAdmin());
    $mailingList = MailingList::factory()->create();
    $mailingList->subscribers()->attach([
        Subscriber::factory()->create(['first_name' => 'Anna', 'last_name' => 'Kiss', 'email' => 'anna@example.com'])->id,
        Subscriber::factory()->create(['first_name' => 'Peter', 'last_name' => 'Nagy', 'email' => 'peter@example.com'])->id,
    ]);

    Livewire::test('pages::mailing-lists.subscribers-page', ['mailingList' => $mailingList])
        ->set('search', 'Kiss Anna')
        ->assertSee('anna@example.com')
        ->assertDontSee('peter@example.com')
        ->set('search', 'nobody')
        ->assertSee(__('mailing_lists.members.empty_search'));
});

test('the add dialog offers only the subscribers not on the list yet', function () {
    $this->actingAs(superAdmin());
    $mailingList = MailingList::factory()->create();
    $mailingList->subscribers()->attach(Subscriber::factory()->create(['email' => 'member@example.com']));
    Subscriber::factory()->create(['email' => 'anna@example.com']);
    Subscriber::factory()->create(['email' => 'peter@example.com']);

    $component = Livewire::test('pages::mailing-lists.subscribers-page', ['mailingList' => $mailingList])
        ->call('openAddDialog')
        ->assertDispatched('open-modal', name: 'add-subscribers');

    expect($component->get('candidates')->pluck('email')->all())->toBe(['anna@example.com', 'peter@example.com']);

    $component->set('candidateSearch', 'peter');

    expect($component->get('candidates')->pluck('email')->all())->toBe(['peter@example.com']);
});

test('the add dialog shows a limited number of candidates', function () {
    $this->actingAs(superAdmin());
    $mailingList = MailingList::factory()->create();
    Subscriber::factory()->count(25)->create();

    Livewire::test('pages::mailing-lists.subscribers-page', ['mailingList' => $mailingList])
        ->assertSee(__('mailing_lists.members.add.limited', ['count' => 20]));
});

test('selected subscribers can be added to the list', function () {
    $this->actingAs(superAdmin());
    $mailingList = MailingList::factory()->create();
    $member = Subscriber::factory()->create();
    $mailingList->subscribers()->attach($member);
    $anna = Subscriber::factory()->create();
    $peter = Subscriber::factory()->create();
    Subscriber::factory()->create();

    Livewire::test('pages::mailing-lists.subscribers-page', ['mailingList' => $mailingList])
        ->set('selectedSubscribers', [$anna->uuid, $peter->uuid, $member->uuid])
        ->call('addSelectedSubscribers')
        ->assertHasNoErrors()
        ->assertSet('selectedSubscribers', [])
        ->assertDispatched('close-modal', name: 'add-subscribers')
        ->assertSee($anna->email)
        ->assertSee(__('mailing_lists.members.count', ['count' => 3]));

    expect($mailingList->subscribers()->pluck('subscribers.id')->sort()->values()->all())
        ->toBe(collect([$member->id, $anna->id, $peter->id])->sort()->values()->all());
});

test('adding needs a selection of existing subscribers', function () {
    $this->actingAs(superAdmin());
    $mailingList = MailingList::factory()->create();

    Livewire::test('pages::mailing-lists.subscribers-page', ['mailingList' => $mailingList])
        ->call('addSelectedSubscribers')
        ->assertHasErrors(['selectedSubscribers' => 'required'])
        ->set('selectedSubscribers', ['not-a-uuid'])
        ->call('addSelectedSubscribers')
        ->assertHasErrors(['selectedSubscribers.0']);

    expect($mailingList->subscribers()->count())->toBe(0);
});

test('a member can be removed from the list without deleting the subscriber', function () {
    $this->actingAs(superAdmin());
    $mailingList = MailingList::factory()->create(['name' => 'Newsletter']);
    $otherList = MailingList::factory()->create();
    $anna = Subscriber::factory()->create(['email' => 'anna@example.com']);
    $mailingList->subscribers()->attach($anna);
    $otherList->subscribers()->attach($anna);

    Livewire::test('pages::mailing-lists.subscribers-page', ['mailingList' => $mailingList])
        ->call('confirmRemove', $anna->uuid)
        ->assertDispatched('open-modal', name: 'remove-subscriber')
        ->assertSee(__('mailing_lists.members.remove.message', ['email' => 'anna@example.com', 'list' => 'Newsletter']))
        ->call('removeSubscriber')
        ->assertSee(__('mailing_lists.members.empty'));

    expect($mailingList->subscribers()->count())->toBe(0)
        ->and($otherList->subscribers()->count())->toBe(1)
        ->and($anna->fresh())->not->toBeNull();
});

test('only members of the list can be removed', function () {
    $this->actingAs(superAdmin());
    $mailingList = MailingList::factory()->create();
    $outsider = Subscriber::factory()->create();

    Livewire::test('pages::mailing-lists.subscribers-page', ['mailingList' => $mailingList])
        ->call('confirmRemove', $outsider->uuid)
        ->assertNotFound();
});

test('adding and removing need the update permission', function () {
    $this->actingAs(userWithPermissions(Permission::ListsView));
    $mailingList = MailingList::factory()->create();
    $member = Subscriber::factory()->create();
    $mailingList->subscribers()->attach($member);
    $outsider = Subscriber::factory()->create();

    Livewire::test('pages::mailing-lists.subscribers-page', ['mailingList' => $mailingList])
        ->assertDontSee(__('mailing_lists.members.add.button'))
        ->call('openAddDialog')
        ->assertForbidden();

    Livewire::test('pages::mailing-lists.subscribers-page', ['mailingList' => $mailingList])
        ->set('selectedSubscribers', [$outsider->uuid])
        ->call('addSelectedSubscribers')
        ->assertForbidden();

    Livewire::test('pages::mailing-lists.subscribers-page', ['mailingList' => $mailingList])
        ->set('subscriberToRemove', $member->uuid)
        ->call('removeSubscriber')
        ->assertForbidden();

    expect($mailingList->subscribers()->pluck('subscribers.id')->all())->toBe([$member->id]);
});
