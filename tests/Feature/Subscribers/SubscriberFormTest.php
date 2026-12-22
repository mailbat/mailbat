<?php

use App\Enums\Permission;
use App\Enums\SubscriberStatus;
use App\Models\MailingList;
use App\Models\Subscriber;
use Livewire\Livewire;

test('guests are redirected to the login page', function () {
    $subscriber = Subscriber::factory()->create();

    $this->get(route('subscribers.create'))->assertRedirect(route('login'));
    $this->get(route('subscribers.edit', $subscriber))->assertRedirect(route('login'));
});

test('the edit page is addressed by the uuid', function () {
    $this->actingAs(superAdmin());
    $subscriber = Subscriber::factory()->create(['email' => 'anna@example.com']);

    expect(route('subscribers.edit', $subscriber))->toContain($subscriber->uuid);

    $this->get(route('subscribers.edit', $subscriber))
        ->assertOk()
        ->assertSee('<title>'.__('subscribers.form.edit_title').' - '.config('app.name').'</title>', false);

    $this->get("/subscribers/{$subscriber->id}/edit")->assertNotFound();
});

test('a subscriber can be created', function () {
    $this->actingAs(superAdmin());

    Livewire::test('pages::subscribers.form-page')
        ->set('email', '  Anna@Example.com ')
        ->set('lastName', ' Kiss ')
        ->set('firstName', 'Anna')
        ->set('status', 'unconfirmed')
        ->call('addAttribute')
        ->set('customAttributes.0.key', 'company')
        ->set('customAttributes.0.value', 'Mailbat Kft.')
        ->call('addAttribute')
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect(route('subscribers.index'));

    $subscriber = Subscriber::sole();

    expect($subscriber->email)->toBe('anna@example.com')
        ->and($subscriber->last_name)->toBe('Kiss')
        ->and($subscriber->first_name)->toBe('Anna')
        ->and($subscriber->status)->toBe(SubscriberStatus::Unconfirmed)
        ->and($subscriber->attributes)->toBe(['company' => 'Mailbat Kft.']);
});

test('only the email address is required', function () {
    $this->actingAs(superAdmin());

    Livewire::test('pages::subscribers.form-page')
        ->set('email', 'anna@example.com')
        ->call('save')
        ->assertHasNoErrors();

    $subscriber = Subscriber::sole();

    expect($subscriber->last_name)->toBeNull()
        ->and($subscriber->first_name)->toBeNull()
        ->and($subscriber->attributes)->toBeNull()
        ->and($subscriber->status)->toBe(SubscriberStatus::Subscribed);
});

test('the subscriber data is validated', function () {
    $this->actingAs(superAdmin());
    Subscriber::factory()->create(['email' => 'taken@example.com']);

    Livewire::test('pages::subscribers.form-page')
        ->set('email', '')
        ->call('save')
        ->assertHasErrors(['email' => 'required'])
        ->set('email', 'not-an-email')
        ->call('save')
        ->assertHasErrors(['email' => 'email'])
        ->set('email', 'Taken@example.com')
        ->call('save')
        ->assertHasErrors(['email' => 'unique'])
        ->set('email', 'new@example.com')
        ->set('status', 'deleted')
        ->call('save')
        ->assertHasErrors(['status']);

    expect(Subscriber::count())->toBe(1);
});

test('attribute names are required for values and must be distinct', function () {
    $this->actingAs(superAdmin());

    Livewire::test('pages::subscribers.form-page')
        ->set('email', 'anna@example.com')
        ->set('customAttributes', [
            ['id' => 'a', 'key' => 'city', 'value' => 'Győr'],
            ['id' => 'b', 'key' => 'City', 'value' => 'Budapest'],
            ['id' => 'c', 'key' => '', 'value' => 'orphan'],
        ])
        ->call('save')
        ->assertHasErrors(['customAttributes.0.key', 'customAttributes.1.key', 'customAttributes.2.key']);

    expect(Subscriber::count())->toBe(0);
});

test('a subscriber can be edited, keeping the type of unchanged attributes', function () {
    $this->actingAs(superAdmin());
    $subscriber = Subscriber::factory()->create([
        'email' => 'anna@example.com',
        'first_name' => 'Anna',
        'last_name' => 'Kiss',
        'attributes' => ['company' => 'Mailbat Kft.', 'employees' => 12, 'tags' => ['vip'], 'city' => 'Győr'],
    ]);

    $component = Livewire::test('pages::subscribers.form-page', ['subscriber' => $subscriber])
        ->assertSet('email', 'anna@example.com')
        ->assertSet('lastName', 'Kiss')
        ->assertSet('status', 'subscribed');

    $rows = $component->get('customAttributes');

    expect(array_map(fn (array $row): array => [$row['key'], $row['value']], $rows))->toBe([
        ['company', 'Mailbat Kft.'],
        ['employees', '12'],
        ['tags', '["vip"]'],
        ['city', 'Győr'],
    ]);

    $component
        ->set('firstName', 'Annamária')
        ->set('status', 'unsubscribed')
        ->set('customAttributes.0.value', 'Mailbat Zrt.')
        ->call('removeAttribute', $rows[3]['id'])
        ->call('save')
        ->assertHasNoErrors();

    $subscriber->refresh();

    expect($subscriber->first_name)->toBe('Annamária')
        ->and($subscriber->status)->toBe(SubscriberStatus::Unsubscribed)
        ->and($subscriber->attributes)->toBe(['company' => 'Mailbat Zrt.', 'employees' => 12, 'tags' => ['vip']]);
});

test('a subscriber can keep their own email address', function () {
    $this->actingAs(superAdmin());
    $subscriber = Subscriber::factory()->create(['email' => 'anna@example.com']);

    Livewire::test('pages::subscribers.form-page', ['subscriber' => $subscriber])
        ->set('lastName', 'Kiss')
        ->call('save')
        ->assertHasNoErrors();
});

test('removing every attribute clears them', function () {
    $this->actingAs(superAdmin());
    $subscriber = Subscriber::factory()->create(['attributes' => ['city' => 'Győr']]);

    $component = Livewire::test('pages::subscribers.form-page', ['subscriber' => $subscriber]);

    $component
        ->call('removeAttribute', $component->get('customAttributes')[0]['id'])
        ->call('save')
        ->assertHasNoErrors();

    expect($subscriber->fresh()->attributes)->toBeNull();
});

test('creating and editing need their own permissions', function () {
    $subscriber = Subscriber::factory()->create(['email' => 'anna@example.com', 'last_name' => 'Nagy']);
    $this->actingAs(userWithPermissions(Permission::SubscribersView));

    $this->get(route('subscribers.index'))
        ->assertOk()
        ->assertDontSee(route('subscribers.create'))
        ->assertDontSee(route('subscribers.edit', $subscriber));
    $this->get(route('subscribers.create'))->assertForbidden();
    $this->get(route('subscribers.edit', $subscriber))->assertForbidden();

    Livewire::test('pages::subscribers.form-page')
        ->set('email', 'new@example.com')
        ->call('save')
        ->assertForbidden();

    Livewire::test('pages::subscribers.form-page', ['subscriber' => $subscriber])
        ->set('lastName', 'Kiss')
        ->call('save')
        ->assertForbidden();

    expect(Subscriber::count())->toBe(1)
        ->and($subscriber->fresh()->last_name)->toBe('Nagy');

    $this->actingAs(userWithPermissions(Permission::SubscribersView, Permission::SubscribersCreate, Permission::SubscribersUpdate));

    $this->get(route('subscribers.index'))
        ->assertSee(route('subscribers.create'))
        ->assertSee(route('subscribers.edit', $subscriber));
});

test('unsubscribing on the page of the subscriber marks their lists unsubscribed, subscribing again brings them back', function () {
    $this->actingAs(superAdmin());
    $subscriber = Subscriber::factory()->create();
    $subscriber->mailingLists()->attach(MailingList::factory()->count(2)->create());

    Livewire::test('pages::subscribers.form-page', ['subscriber' => $subscriber])->set('status', 'unsubscribed')->call('save')->assertHasNoErrors();

    expect($subscriber->activeMailingLists()->count())->toBe(0);

    Livewire::test('pages::subscribers.form-page', ['subscriber' => $subscriber->fresh()])->set('status', 'subscribed')->call('save')->assertHasNoErrors();

    expect($subscriber->activeMailingLists()->count())->toBe(2);
});
