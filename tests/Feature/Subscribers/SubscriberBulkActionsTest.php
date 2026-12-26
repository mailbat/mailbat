<?php

use App\Enums\CampaignRecipientStatus;
use App\Enums\ConsentSource;
use App\Enums\Permission;
use App\Enums\SubscriberStatus;
use App\Models\BounceEvent;
use App\Models\CampaignRecipient;
use App\Models\MailingList;
use App\Models\Subscriber;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

beforeEach(function () {
    Mail::fake();
});

function bulkPage(Subscriber ...$subscribers)
{
    return Livewire::test('pages::subscribers.index-page')
        ->set('selected', array_map(fn (Subscriber $subscriber): string => $subscriber->uuid, $subscribers));
}

test('the bulk bar and the checkboxes show only with a permission to edit', function () {
    Subscriber::factory()->create();

    $this->actingAs(userWithPermissions(Permission::SubscribersView));
    Livewire::test('pages::subscribers.index-page')->assertDontSeeHtml('id="select-page"');

    $this->actingAs(userWithPermissions(Permission::SubscribersView, Permission::SubscribersDelete));
    Livewire::test('pages::subscribers.index-page')->assertSeeHtml('id="select-page"')->assertDontSeeHtml('data-test="bulk-bar"');
});

test('the bar shows how many subscribers are selected', function () {
    $this->actingAs(superAdmin());
    [$anna, $bela] = Subscriber::factory()->count(2)->create();

    bulkPage($anna, $bela)->assertSeeHtml('data-test="bulk-bar"')->assertSee(__('subscribers.bulk.selected', ['count' => 2]));
});

test('the page can be selected, and then every subscriber matching the filter', function () {
    $this->actingAs(superAdmin());
    Subscriber::factory()->count(30)->create();

    Livewire::test('pages::subscribers.index-page')
        ->call('togglePage')
        ->assertCount('selected', 25)
        ->assertSeeHtml('data-test="select-all-matching"')
        ->call('selectAllMatching')
        ->assertSet('selectsAllMatching', true)
        ->assertSee(__('subscribers.bulk.selected', ['count' => 30]))
        ->call('togglePage')
        ->assertSet('selectsAllMatching', false)
        ->assertSet('selected', []);
});

test('changing the search or the status clears the selection', function () {
    $this->actingAs(superAdmin());
    $subscriber = Subscriber::factory()->create();

    bulkPage($subscriber)->set('search', 'x')->assertSet('selected', []);
    bulkPage($subscriber)->call('filterByStatus', 'bounced')->assertSet('selected', []);
});

test('the selected subscribers can be added to a list, and the ones already on it stay', function () {
    $this->actingAs(superAdmin());
    $mailingList = MailingList::factory()->create();
    [$anna, $bela, $csaba] = Subscriber::factory()->count(3)->create();
    $mailingList->subscribers()->attach($anna, ConsentSource::Import->membership('old.csv'));

    bulkPage($anna, $bela)
        ->set('bulkList', $mailingList->uuid)
        ->call('addSelectedToList')
        ->assertHasNoErrors()
        ->assertSet('selected', []);

    expect($mailingList->subscribers()->pluck('subscribers.id')->sort()->values()->all())->toBe([$anna->id, $bela->id])
        ->and($mailingList->subscribers()->find($anna->id)->pivot->source)->toBe(ConsentSource::Import)
        ->and($mailingList->subscribers()->find($bela->id)->pivot->source)->toBe(ConsentSource::Admin);
});

test('an archived or unknown list cannot be chosen', function () {
    $this->actingAs(superAdmin());
    $archived = MailingList::factory()->create(['is_archived' => true]);
    $subscriber = Subscriber::factory()->create();

    bulkPage($subscriber)->set('bulkList', $archived->uuid)->call('addSelectedToList')->assertHasErrors('bulkList');
    bulkPage($subscriber)->set('bulkList', '')->call('removeSelectedFromList')->assertHasErrors('bulkList');

    expect($archived->subscribers()->count())->toBe(0);
});

test('the selected subscribers can be removed from a list without being deleted', function () {
    $this->actingAs(superAdmin());
    $mailingList = MailingList::factory()->create();
    [$anna, $bela] = Subscriber::factory()->count(2)->create();
    $mailingList->subscribers()->attach([$anna->id, $bela->id]);

    bulkPage($anna)->set('bulkList', $mailingList->uuid)->call('removeSelectedFromList')->assertHasNoErrors();

    expect($mailingList->subscribers()->pluck('subscribers.id')->all())->toBe([$bela->id])
        ->and(Subscriber::count())->toBe(2);
});

test('the status of the selected subscribers can be changed', function () {
    $this->actingAs(superAdmin());
    [$anna, $bela, $csaba] = Subscriber::factory()->unconfirmed()->count(3)->create();

    bulkPage($anna, $bela)->set('bulkStatus', 'subscribed')->call('changeSelectedStatus')->assertHasNoErrors();

    expect($anna->refresh()->status)->toBe(SubscriberStatus::Subscribed)
        ->and($bela->refresh()->status)->toBe(SubscriberStatus::Subscribed)
        ->and($csaba->refresh()->status)->toBe(SubscriberStatus::Unconfirmed);

    bulkPage($anna)->set('bulkStatus', 'nonsense')->call('changeSelectedStatus')->assertHasErrors('bulkStatus');
});

test('unsubscribing subscribers in bulk also takes them out of their campaigns', function () {
    $this->actingAs(superAdmin());
    $subscriber = Subscriber::factory()->create();
    $recipient = CampaignRecipient::factory()->create(['subscriber_id' => $subscriber->id]);

    bulkPage($subscriber)->set('bulkStatus', 'unsubscribed')->call('changeSelectedStatus');

    expect($subscriber->refresh()->status)->toBe(SubscriberStatus::Unsubscribed)
        ->and($recipient->refresh()->status)->toBe(CampaignRecipientStatus::Cancelled);
});

test('the selected subscribers are deleted with what is kept about them', function () {
    $this->actingAs(superAdmin());
    [$anna, $bela] = Subscriber::factory()->count(2)->create();
    BounceEvent::factory()->create(['subscriber_id' => $anna->id, 'email' => $anna->email]);

    bulkPage($anna)->call('deleteSelected')->assertHasNoErrors();

    expect(Subscriber::pluck('id')->all())->toBe([$bela->id])
        ->and(BounceEvent::count())->toBe(0);
});

test('an action on every matching subscriber respects the filter', function () {
    $this->actingAs(superAdmin());
    Subscriber::factory()->count(3)->unsubscribed()->create();
    $kept = Subscriber::factory()->count(2)->create();

    Livewire::test('pages::subscribers.index-page')
        ->call('filterByStatus', 'unsubscribed')
        ->call('selectAllMatching')
        ->call('deleteSelected');

    expect(Subscriber::pluck('id')->sort()->values()->all())->toBe($kept->pluck('id')->sort()->values()->all());
});

test('each bulk action needs its own permission', function (string $method, Permission $missing) {
    $permissions = collect(Permission::cases())->reject(fn (Permission $permission) => $permission === $missing)->all();
    $this->actingAs(userWithPermissions(...$permissions));
    $mailingList = MailingList::factory()->create();
    $subscriber = Subscriber::factory()->create();

    bulkPage($subscriber)->set('bulkList', $mailingList->uuid)->set('bulkStatus', 'bounced')->call($method)->assertForbidden();

    expect($subscriber->refresh()->status)->toBe(SubscriberStatus::Subscribed)
        ->and($mailingList->subscribers()->count())->toBe(0);
})->with([
    ['addSelectedToList', Permission::ListsUpdate],
    ['removeSelectedFromList', Permission::ListsUpdate],
    ['changeSelectedStatus', Permission::SubscribersUpdate],
    ['deleteSelected', Permission::SubscribersDelete],
]);

test('an unknown dialog is not found', function () {
    $this->actingAs(superAdmin());

    Livewire::test('pages::subscribers.index-page')->call('openBulkDialog', 'nonsense')->assertNotFound();
});

test('subscribing unsubscribed subscribers again in bulk brings back their lists', function () {
    $this->actingAs(superAdmin());
    $subscriber = Subscriber::factory()->create();
    $subscriber->mailingLists()->attach(MailingList::factory()->count(2)->create());
    $subscriber->unsubscribe();

    bulkPage($subscriber)->set('bulkStatus', 'subscribed')->call('changeSelectedStatus')->assertHasNoErrors();

    expect($subscriber->activeMailingLists()->count())->toBe(2);
});
