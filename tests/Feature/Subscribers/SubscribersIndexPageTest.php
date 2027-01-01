<?php

use App\Enums\Permission;
use App\Enums\SubscriberStatus;
use App\Models\Segment;
use App\Models\Subscriber;
use Livewire\Livewire;

test('guests are redirected to the login page', function () {
    $this->get(route('subscribers.index'))->assertRedirect(route('login'));
});

test('users without the view permission cannot open the page or see it in the sidebar', function () {
    $this->actingAs(userWithPermissions());

    $this->get(route('subscribers.index'))->assertForbidden();
    $this->get(route('dashboard'))->assertDontSee(route('subscribers.index'));
});

test('users with the view permission see the subscribers', function () {
    $this->actingAs(userWithPermissions(Permission::SubscribersView));
    Subscriber::factory()->create([
        'first_name' => 'Anna',
        'last_name' => 'Kiss',
        'email' => 'anna@example.com',
        'attributes' => ['company' => 'Mailbat Kft.', 'city' => 'Győr', 'plan' => 'pro'],
    ]);

    $this->get(route('dashboard'))->assertSee(route('subscribers.index'));

    $this->get(route('subscribers.index'))
        ->assertOk()
        ->assertSee('<title>'.__('subscribers.meta.title').' - '.config('app.name').'</title>', false)
        ->assertSee('Kiss Anna')
        ->assertSee('anna@example.com')
        ->assertSee(SubscriberStatus::Subscribed->label())
        ->assertSee('Mailbat Kft.')
        ->assertSee(__('subscribers.more_attributes', ['count' => 1]));
});

test('subscribers can be searched by name, full name or email', function () {
    $this->actingAs(superAdmin());
    Subscriber::factory()->create(['first_name' => 'Anna', 'last_name' => 'Kiss', 'email' => 'anna@example.com']);
    Subscriber::factory()->create(['first_name' => 'Peter', 'last_name' => 'Nagy', 'email' => 'peter@test.hu']);

    Livewire::test('pages::subscribers.index-page')
        ->set('search', 'Kiss Anna')
        ->assertSee('anna@example.com')
        ->assertDontSee('peter@test.hu')
        ->set('search', 'test.hu')
        ->assertSee('peter@test.hu')
        ->assertDontSee('anna@example.com')
        ->set('search', 'nobody')
        ->assertSee(__('subscribers.empty'));
});

test('subscribers can be filtered by status, with the counts on the tabs', function () {
    $this->actingAs(superAdmin());
    Subscriber::factory()->count(2)->create();
    Subscriber::factory()->bounced()->create(['email' => 'bounced@example.com']);

    Livewire::test('pages::subscribers.index-page')
        ->assertSet('statusCounts', ['bounced' => 1, 'subscribed' => 2])
        ->call('filterByStatus', 'bounced')
        ->assertSet('status', 'bounced')
        ->assertSee('bounced@example.com')
        ->call('filterByStatus', 'not-a-status')
        ->assertSet('status', '');

    Livewire::withQueryParams(['status' => 'subscribed'])
        ->test('pages::subscribers.index-page')
        ->assertDontSee('bounced@example.com');
});

test('the newest subscribers come first, and the table can be sorted', function () {
    $this->actingAs(superAdmin());
    Subscriber::factory()->create(['last_name' => 'Bodnar', 'first_name' => 'Bea', 'created_at' => now()->subDays(2)]);
    Subscriber::factory()->create(['last_name' => 'Antal', 'first_name' => 'Adam', 'created_at' => now()->subDay()]);
    Subscriber::factory()->create(['last_name' => 'Czako', 'first_name' => 'Cecil', 'created_at' => now()]);

    Livewire::test('pages::subscribers.index-page')
        ->assertSeeInOrder(['Czako', 'Antal', 'Bodnar'])
        ->call('sort', 'name')
        ->assertSeeInOrder(['Antal', 'Bodnar', 'Czako'])
        ->call('sort', 'name')
        ->assertSeeInOrder(['Czako', 'Bodnar', 'Antal'])
        ->call('sort', 'status')
        ->assertSet('sortBy', 'name');
});

test('subscribers are paginated', function () {
    $this->actingAs(superAdmin());
    Subscriber::factory()->count(30)->create();

    Livewire::test('pages::subscribers.index-page')
        ->assertSee(__('Showing :first to :last of :total results', ['first' => 1, 'last' => 25, 'total' => 30]))
        ->call('nextPage')
        ->assertSee(__('Showing :first to :last of :total results', ['first' => 26, 'last' => 30, 'total' => 30]));
});

test('the list can be narrowed to a segment, with every status and the counts of the tabs', function () {
    $this->actingAs(superAdmin());
    Subscriber::factory()->create(['email' => 'anna@budapest.example', 'attributes' => ['city' => 'Budapest']]);
    Subscriber::factory()->unsubscribed()->create(['email' => 'bela@budapest.example', 'attributes' => ['city' => 'Budapest']]);
    Subscriber::factory()->create(['email' => 'cili@szeged.example', 'attributes' => ['city' => 'Szeged']]);
    $segment = Segment::factory()->withConditions([['field' => 'attribute', 'key' => 'city', 'operator' => 'equals', 'value' => 'Budapest']])->create();

    $component = Livewire::test('pages::subscribers.index-page')
        ->set('segment', $segment->uuid)
        ->assertSee('anna@budapest.example')
        ->assertSee('bela@budapest.example')
        ->assertDontSee('cili@szeged.example');

    expect($component->get('statusCounts'))->toBe([SubscriberStatus::Subscribed->value => 1, SubscriberStatus::Unsubscribed->value => 1]);

    $component->call('filterByStatus', SubscriberStatus::Unsubscribed->value)
        ->assertSee('bela@budapest.example')
        ->assertDontSee('anna@budapest.example');
});

test('an unknown segment in the address lists nobody', function () {
    $this->actingAs(superAdmin());
    Subscriber::factory()->create(['email' => 'anna@example.com']);

    Livewire::withQueryParams(['segment' => 'not-a-segment'])
        ->test('pages::subscribers.index-page')
        ->assertDontSee('anna@example.com');
});
