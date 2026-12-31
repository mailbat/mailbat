<?php

use App\Enums\ApiAbility;
use App\Enums\ConsentSource;
use App\Enums\CustomFieldType;
use App\Enums\SubscriberStatus;
use App\Mail\SubscriptionConfirmationMail;
use App\Models\ApiToken;
use App\Models\CustomField;
use App\Models\MailingList;
use App\Models\MailingListSubscription;
use App\Models\Subscriber;
use App\Models\User;
use Illuminate\Support\Facades\Mail;

/**
 * An API token with the given abilities (all of them by default), and its plain text.
 *
 * @param  list<ApiAbility>|null  $abilities
 */
function apiToken(?array $abilities = null, array $state = []): string
{
    [, $plainText] = ApiToken::issue(
        User::factory()->create(),
        $state['name'] ?? 'Web shop',
        array_map(fn (ApiAbility $ability) => $ability->value, $abilities ?? ApiAbility::cases()),
        $state['expires_at'] ?? null,
    );

    return $plainText;
}

test('the API needs a valid token with the ability of the endpoint', function () {
    $this->getJson(route('api.v1.lists.index'))->assertUnauthorized();
    $this->getJson(route('api.v1.lists.index'), ['Authorization' => 'Bearer mb_wrong'])->assertUnauthorized();

    $expired = ApiToken::factory()->expired()->create();
    $this->getJson(route('api.v1.lists.index'), ['Authorization' => 'Bearer '.apiToken(state: ['expires_at' => now()->subDay()])])->assertUnauthorized();

    $readOnly = apiToken([ApiAbility::SubscribersRead]);
    $this->withToken($readOnly)->getJson(route('api.v1.subscribers.index'))->assertOk();
    $this->withToken($readOnly)->getJson(route('api.v1.lists.index'))->assertForbidden();
    $this->withToken($readOnly)->postJson(route('api.v1.subscribers.store'), ['email' => 'a@example.com'])->assertForbidden();
    $this->withToken($readOnly)->deleteJson(route('api.v1.subscribers.destroy', Subscriber::factory()->create()))->assertForbidden();
});

test('a used token remembers when it was last used', function () {
    $this->freezeSecond();
    $plainText = apiToken();

    $this->withToken($plainText)->getJson(route('api.v1.lists.index'))->assertOk();

    expect(ApiToken::findByPlainText($plainText)->last_used_at->equalTo(now()))->toBeTrue();
});

test('the token is stored as a hash', function () {
    $plainText = apiToken();

    expect(ApiToken::query()->where('token_hash', $plainText)->exists())->toBeFalse()
        ->and(ApiToken::findByPlainText($plainText))->not->toBeNull()
        ->and($plainText)->toStartWith(ApiToken::PREFIX);
});

test('the lists endpoint shows the active lists only, unless archived ones are asked for', function () {
    MailingList::factory()->create(['name' => 'News']);
    MailingList::factory()->archived()->create(['name' => 'Old']);

    $this->withToken(apiToken())->getJson(route('api.v1.lists.index'))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.name', 'News');

    $this->withToken(apiToken())->getJson(route('api.v1.lists.index', ['archived' => 1]))->assertJsonCount(2, 'data');
});

test('the lists endpoint rejects a page size over 100 like the subscribers endpoint', function () {
    $this->withToken(apiToken())->getJson(route('api.v1.lists.index', ['per_page' => 101]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('per_page');
});

test('the same address in other letters is the same subscriber, and is found by the email filter', function () {
    $first = $this->withToken(apiToken())->postJson(route('api.v1.subscribers.store'), ['email' => ' Anna@Example.COM ']);
    $second = $this->withToken(apiToken())->postJson(route('api.v1.subscribers.store'), ['email' => 'anna@example.com']);

    $first->assertCreated()->assertJsonPath('data.email', 'anna@example.com');
    $second->assertOk()->assertJsonPath('data.id', $first->json('data.id'));
    expect(Subscriber::query()->count())->toBe(1);
    $this->withToken(apiToken())->getJson(route('api.v1.subscribers.index', ['email' => 'ANNA@example.com']))
        ->assertOk()
        ->assertJsonCount(1, 'data');
});

test('a subscriber can be created from an external system and is put on the lists with the API as consent source', function () {
    $list = MailingList::factory()->create();

    $response = $this->withToken(apiToken(state: ['name' => 'Web shop']))->postJson(route('api.v1.subscribers.store'), [
        'email' => 'anna@example.com',
        'first_name' => 'Anna',
        'attributes' => ['city' => 'Pécs'],
        'lists' => [$list->uuid],
    ]);

    $response->assertCreated()
        ->assertJsonPath('data.email', 'anna@example.com')
        ->assertJsonPath('data.status', 'subscribed')
        ->assertJsonPath('data.attributes.city', 'Pécs')
        ->assertJsonPath('data.lists.0.id', $list->uuid);

    $subscriber = Subscriber::query()->where('email', 'anna@example.com')->firstOrFail();
    $membership = $list->subscribers()->first()->pivot;

    expect($subscriber->first_name)->toBe('Anna')
        ->and($membership->source)->toBe(ConsentSource::Api)
        ->and($membership->source_name)->toBe('Web shop');
});

test('a double opt-in list leaves the subscriber unconfirmed and sends the confirmation email', function () {
    Mail::fake();
    $list = MailingList::factory()->doubleOptIn()->create();

    $this->withToken(apiToken())->postJson(route('api.v1.subscribers.store'), ['email' => 'anna@example.com', 'lists' => [$list->uuid]])
        ->assertCreated()
        ->assertJsonPath('data.status', 'unconfirmed');

    Mail::assertQueued(SubscriptionConfirmationMail::class);
});

test('creating a known subscriber again fills only the gaps, adds the new lists and keeps an unsubscribed status', function () {
    $first = MailingList::factory()->create();
    $second = MailingList::factory()->create();
    $subscriber = Subscriber::factory()->create([
        'email' => 'anna@example.com',
        'first_name' => 'Anna',
        'last_name' => null,
        'status' => SubscriberStatus::Unsubscribed,
        'attributes' => ['city' => 'Pécs'],
    ]);
    $subscriber->mailingLists()->attach($first, ConsentSource::Admin->membership());

    $this->withToken(apiToken())->postJson(route('api.v1.subscribers.store'), [
        'email' => 'anna@example.com',
        'first_name' => 'Other',
        'last_name' => 'Kiss',
        'attributes' => ['city' => 'Budapest', 'company' => 'Acme'],
        'lists' => [$first->uuid, $second->uuid],
    ])->assertOk()->assertJsonPath('data.status', 'unsubscribed');

    $subscriber->refresh();

    expect($subscriber->first_name)->toBe('Anna')
        ->and($subscriber->last_name)->toBe('Kiss')
        ->and($subscriber->attributes)->toEqual(['city' => 'Pécs', 'company' => 'Acme'])
        ->and($subscriber->mailingLists()->count())->toBe(2)
        ->and($first->subscribers()->first()->pivot->source)->toBe(ConsentSource::Admin);
    expect(Subscriber::query()->where('email', 'anna@example.com')->count())->toBe(1);
});

test('the creation is validated', function () {
    $archived = MailingList::factory()->archived()->create();
    CustomField::factory()->ofType(CustomFieldType::Number)->create(['key' => 'age']);

    $this->withToken(apiToken())->postJson(route('api.v1.subscribers.store'), [
        'email' => 'not-an-email',
        'lists' => [$archived->uuid, 'nope'],
    ])->assertUnprocessable()->assertJsonValidationErrors(['email', 'lists.0', 'lists.1']);

    $this->withToken(apiToken())->postJson(route('api.v1.subscribers.store'), [
        'email' => 'anna@example.com',
        'attributes' => ['age' => 'old', 'bad{key}' => 'x'],
    ])->assertUnprocessable()->assertJsonValidationErrors(['attributes.age', 'attributes.bad{key}']);

    $this->withToken(apiToken())->postJson(route('api.v1.subscribers.store'), [
        'email' => 'anna@example.com',
        'attributes' => ['nested' => ['a']],
    ])->assertUnprocessable()->assertJsonValidationErrors(['attributes.nested']);

    expect(Subscriber::query()->count())->toBe(0);
});

test('a subscriber can be read, searched and filtered', function () {
    $list = MailingList::factory()->create();
    $anna = Subscriber::factory()->create(['email' => 'anna@example.com']);
    Subscriber::factory()->create(['email' => 'bela@example.com', 'status' => SubscriberStatus::Bounced]);
    $anna->mailingLists()->attach($list, ConsentSource::Admin->membership());
    $token = apiToken();

    $this->withToken($token)->getJson(route('api.v1.subscribers.show', $anna))->assertOk()->assertJsonPath('data.email', 'anna@example.com');
    $this->withToken($token)->getJson(route('api.v1.subscribers.index', ['email' => 'bela@example.com']))->assertJsonCount(1, 'data');
    $this->withToken($token)->getJson(route('api.v1.subscribers.index', ['status' => 'bounced']))->assertJsonCount(1, 'data')->assertJsonPath('data.0.email', 'bela@example.com');
    $this->withToken($token)->getJson(route('api.v1.subscribers.index', ['list' => $list->uuid]))->assertJsonCount(1, 'data')->assertJsonPath('data.0.email', 'anna@example.com');
    $this->withToken($token)->getJson(route('api.v1.subscribers.index', ['status' => 'bogus']))->assertUnprocessable();
});

test('a subscriber can be updated, unsubscribed, put on a list and taken off it', function () {
    $list = MailingList::factory()->create();
    $subscriber = Subscriber::factory()->create(['attributes' => ['city' => 'Pécs', 'company' => 'Acme']]);
    $token = apiToken();

    $this->withToken($token)->patchJson(route('api.v1.subscribers.update', $subscriber), [
        'first_name' => 'Anna',
        'attributes' => ['city' => null, 'plan' => 'pro'],
    ])->assertOk()->assertJsonPath('data.first_name', 'Anna');

    expect($subscriber->refresh()->attributes)->toEqual(['company' => 'Acme', 'plan' => 'pro']);

    $this->withToken($token)->putJson(route('api.v1.subscribers.lists.add', [$subscriber, $list]))->assertOk()->assertJsonPath('data.lists.0.id', $list->uuid);
    expect($subscriber->mailingLists()->count())->toBe(1);

    $this->withToken($token)->deleteJson(route('api.v1.subscribers.lists.remove', [$subscriber, $list]))->assertNoContent();
    expect($subscriber->mailingLists()->count())->toBe(0);

    $this->withToken($token)->patchJson(route('api.v1.subscribers.update', $subscriber), ['status' => 'unsubscribed'])->assertOk()->assertJsonPath('data.status', 'unsubscribed');
    $this->withToken($token)->patchJson(route('api.v1.subscribers.update', $subscriber), ['status' => 'subscribed'])->assertUnprocessable();
});

test('an archived list cannot be joined through the API', function () {
    $subscriber = Subscriber::factory()->create();
    $list = MailingList::factory()->archived()->create();

    $this->withToken(apiToken())->putJson(route('api.v1.subscribers.lists.add', [$subscriber, $list]))->assertUnprocessable();
});

test('a subscriber can be deleted with the delete ability', function () {
    $subscriber = Subscriber::factory()->create();

    $this->withToken(apiToken())->deleteJson(route('api.v1.subscribers.destroy', $subscriber))->assertNoContent();

    expect(Subscriber::query()->whereKey($subscriber->id)->exists())->toBeFalse();
});

test('an unknown subscriber is a 404 in JSON', function () {
    $this->withToken(apiToken())->getJson('/api/v1/subscribers/'.fake()->uuid())->assertNotFound()->assertJsonStructure(['message']);
});

test('a subscribed address put on a double opt-in list through the API gets the confirmation email and waits for it', function () {
    Mail::fake();
    $list = MailingList::factory()->doubleOptIn()->create();
    $subscriber = Subscriber::factory()->create(['email' => 'anna@example.com']);

    $this->withToken(apiToken())->putJson(route('api.v1.subscribers.lists.add', [$subscriber, $list]))
        ->assertOk()
        ->assertJsonPath('data.status', 'subscribed');

    $this->assertDatabaseHas('mailing_list_subscriber', [
        'mailing_list_id' => $list->id,
        'subscriber_id' => $subscriber->id,
        'requires_confirmation' => true,
        'confirmed_at' => null,
    ]);
    Mail::assertQueued(SubscriptionConfirmationMail::class, fn (SubscriptionConfirmationMail $mail): bool => $mail->hasTo('anna@example.com'));
});

test('putting an address that still waits for confirmation on its list again resends the confirmation email', function () {
    Mail::fake();
    $list = MailingList::factory()->doubleOptIn()->create();
    $subscriber = Subscriber::factory()->create();
    $token = apiToken();
    $this->withToken($token)->putJson(route('api.v1.subscribers.lists.add', [$subscriber, $list]))->assertOk();
    $this->travel(MailingListSubscription::CONFIRMATION_MAIL_INTERVAL_MINUTES)->minutes();

    $this->withToken($token)->putJson(route('api.v1.subscribers.lists.add', [$subscriber, $list]))->assertOk();

    Mail::assertQueued(SubscriptionConfirmationMail::class, 2);
});
