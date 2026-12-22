<?php

use App\Enums\Permission;
use App\Enums\SubscriberImportStatus;
use App\Models\Campaign;
use App\Models\MailingList;
use App\Models\Subscriber;
use App\Models\SubscriberImport;
use App\Models\SubscriptionForm;
use Livewire\Livewire;

test('guests are redirected to the login page', function () {
    $this->get(route('lists.index'))->assertRedirect(route('login'));
});

test('users without the view permission cannot open the page or see it in the sidebar', function () {
    $this->actingAs(userWithPermissions());

    $this->get(route('lists.index'))->assertForbidden();
    $this->get(route('dashboard'))->assertDontSee(route('lists.index'));
});

test('users with the view permission see the active lists', function () {
    $this->actingAs(userWithPermissions(Permission::ListsView));
    $newsletter = MailingList::factory()->doubleOptIn()->create(['name' => 'Hírlevél', 'description' => 'Havi hírlevél.']);
    $newsletter->subscribers()->attach(Subscriber::factory()->count(3)->create());
    MailingList::factory()->create(['name' => 'Ügyfelek']);
    MailingList::factory()->archived()->create(['name' => 'Régi kampány']);

    $this->get(route('dashboard'))->assertSee(route('lists.index'));

    $this->get(route('lists.index'))
        ->assertOk()
        ->assertSee('<title>'.__('mailing_lists.meta.title').' - '.config('app.name').'</title>', false)
        ->assertSeeInOrder(['Hírlevél', 'Havi hírlevél.', '3', __('mailing_lists.double_opt_in.required')])
        ->assertSee('Ügyfelek')
        ->assertSee(__('mailing_lists.double_opt_in.not_required'))
        ->assertDontSee('Régi kampány');
});

test('the archived lists are on their own tab, with the counts on the tabs', function () {
    $this->actingAs(superAdmin());
    MailingList::factory()->count(2)->create();
    MailingList::factory()->archived()->create(['name' => 'Old campaign']);

    Livewire::test('pages::mailing-lists.index-page')
        ->assertSet('listCounts', ['active' => 2, 'archived' => 1])
        ->assertDontSee('Old campaign')
        ->call('showArchivedLists', true)
        ->assertSee('Old campaign')
        ->assertSee(__('mailing_lists.archived'));

    Livewire::withQueryParams(['archived' => '1'])
        ->test('pages::mailing-lists.index-page')
        ->assertSet('showArchived', true)
        ->assertSee('Old campaign');
});

test('lists can be searched by name', function () {
    $this->actingAs(superAdmin());
    MailingList::factory()->create(['name' => 'Newsletter']);
    MailingList::factory()->create(['name' => 'Customers']);

    Livewire::test('pages::mailing-lists.index-page')
        ->set('search', 'news')
        ->assertSee('Newsletter')
        ->assertDontSee('Customers')
        ->set('search', 'nothing')
        ->assertSee(__('mailing_lists.empty'));
});

test('lists can be sorted by name, subscriber count and date', function () {
    $this->actingAs(superAdmin());
    $beta = MailingList::factory()->create(['name' => 'Beta', 'created_at' => now()->subDays(2)]);
    $alpha = MailingList::factory()->create(['name' => 'Alpha', 'created_at' => now()]);
    $gamma = MailingList::factory()->create(['name' => 'Gamma', 'created_at' => now()->subDay()]);
    $beta->subscribers()->attach(Subscriber::factory()->count(3)->create());
    $gamma->subscribers()->attach(Subscriber::factory()->count(1)->create());

    Livewire::test('pages::mailing-lists.index-page')
        ->assertSeeInOrder(['Alpha', 'Beta', 'Gamma'])
        ->call('sort', 'subscribers_count')
        ->assertSeeInOrder(['Beta', 'Gamma', 'Alpha'])
        ->call('sort', 'created_at')
        ->assertSeeInOrder(['Alpha', 'Gamma', 'Beta'])
        ->call('sort', 'description')
        ->assertSet('sortBy', 'created_at');
});

test('lists are paginated', function () {
    $this->actingAs(superAdmin());
    MailingList::factory()->count(30)->create();

    Livewire::test('pages::mailing-lists.index-page')
        ->assertSee(__('Showing :first to :last of :total results', ['first' => 1, 'last' => 25, 'total' => 30]))
        ->call('nextPage')
        ->assertSee(__('Showing :first to :last of :total results', ['first' => 26, 'last' => 30, 'total' => 30]));
});

test('a list can be deleted with its memberships and forms, and the subscribers stay', function () {
    $this->actingAs(userWithPermissions(Permission::ListsView, Permission::ListsDelete));
    $mailingList = MailingList::factory()->create(['name' => 'Régi']);
    $other = MailingList::factory()->create();
    $subscriber = Subscriber::factory()->create();
    $mailingList->subscribers()->attach($subscriber);
    $other->subscribers()->attach($subscriber);
    $form = SubscriptionForm::factory()->create(['mailing_list_id' => $mailingList->id]);

    Livewire::test('pages::mailing-lists.index-page')
        ->call('confirmDelete', $mailingList->uuid)
        ->assertSet('listToDelete', $mailingList->uuid)
        ->assertSee('Régi')
        ->call('delete');

    expect(MailingList::pluck('id')->all())->toBe([$other->id])
        ->and(SubscriptionForm::find($form->id))->toBeNull()
        ->and($subscriber->refresh()->mailingLists()->pluck('mailing_lists.id')->all())->toBe([$other->id]);
});

test('a list used by a campaign cannot be deleted', function () {
    $this->actingAs(userWithPermissions(Permission::ListsView, Permission::ListsDelete));
    $mailingList = MailingList::factory()->create();
    Campaign::factory()->create()->mailingLists()->attach($mailingList);

    Livewire::test('pages::mailing-lists.index-page')
        ->call('confirmDelete', $mailingList->uuid)
        ->assertSet('listToDelete', null);

    expect($mailingList->canBeDeleted())->toBeFalse()
        ->and(MailingList::count())->toBe(1);
});

test('a list an unfinished import puts subscribers on cannot be deleted', function () {
    $mailingList = MailingList::factory()->create();
    $import = SubscriberImport::factory()->create(['mailing_list_ids' => [$mailingList->id]]);

    foreach ([SubscriberImportStatus::Queued, SubscriberImportStatus::Processing] as $status) {
        $import->update(['status' => $status]);
        expect($mailingList->canBeDeleted())->toBeFalse();
    }

    $import->update(['status' => SubscriberImportStatus::Completed]);
    expect($mailingList->canBeDeleted())->toBeTrue();
});

test('deleting needs the delete permission', function () {
    $this->actingAs(userWithPermissions(Permission::ListsView, Permission::ListsUpdate));
    $mailingList = MailingList::factory()->create();

    Livewire::test('pages::mailing-lists.index-page')
        ->assertDontSeeHtml('data-test="delete-list"')
        ->call('confirmDelete', $mailingList->uuid)
        ->assertForbidden();

    Livewire::test('pages::mailing-lists.index-page')->set('listToDelete', $mailingList->uuid)->call('delete')->assertForbidden();

    expect(MailingList::count())->toBe(1);
});
