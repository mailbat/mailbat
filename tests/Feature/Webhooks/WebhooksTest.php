<?php

use App\Actions\DispatchWebhooks;
use App\Enums\CampaignStatus;
use App\Enums\CampaignType;
use App\Enums\ConsentSource;
use App\Enums\Permission;
use App\Enums\SubscriberStatus;
use App\Enums\WebhookDeliveryStatus;
use App\Enums\WebhookEvent;
use App\Jobs\SendWebhook;
use App\Models\Campaign;
use App\Models\MailingList;
use App\Models\Subscriber;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

test('an event is queued for the active webhooks that subscribed to it only', function () {
    Queue::fake();
    $listening = Webhook::factory()->forEvents(WebhookEvent::SubscriberCreated)->create();
    Webhook::factory()->forEvents(WebhookEvent::SubscriberDeleted)->create();
    Webhook::factory()->inactive()->create();

    $count = app(DispatchWebhooks::class)(WebhookEvent::SubscriberCreated, ['subscriber' => ['id' => 'x']]);

    expect($count)->toBe(1);
    Queue::assertPushed(SendWebhook::class, 1);

    $delivery = WebhookDelivery::query()->firstOrFail();
    expect($delivery->webhook_id)->toBe($listening->id)
        ->and($delivery->status)->toBe(WebhookDeliveryStatus::Pending)
        ->and($delivery->payload)->toMatchArray(['id' => $delivery->uuid, 'event' => 'subscriber.created', 'data' => ['subscriber' => ['id' => 'x']]]);
});

test('the call is signed, and a success is recorded', function () {
    Http::fake(['hooks.example.com/*' => Http::response('ok', 200)]);
    $webhook = Webhook::factory()->create(['url' => 'https://hooks.example.com/in']);

    $delivery = app(DispatchWebhooks::class)->queueFor($webhook, WebhookEvent::Ping, ['message' => 'hi'])->refresh();

    Http::assertSent(function ($request) use ($delivery, $webhook) {
        $timestamp = $request->header('X-Mailbat-Timestamp')[0];

        return $request->url() === 'https://hooks.example.com/in'
            && $request->header('X-Mailbat-Event')[0] === 'ping'
            && $request->header('X-Mailbat-Delivery')[0] === $delivery->uuid
            && $request->header('X-Mailbat-Signature')[0] === 'sha256='.hash_hmac('sha256', $timestamp.'.'.$request->body(), $webhook->secret)
            && json_decode($request->body(), true)['data'] === ['message' => 'hi'];
    });

    expect($delivery->status)->toBe(WebhookDeliveryStatus::Succeeded)
        ->and($delivery->attempts)->toBe(1)
        ->and($delivery->response_status)->toBe(200)
        ->and($delivery->delivered_at)->not->toBeNull();
});

test('a failing receiver is retried later and fails for good after the last attempt', function () {
    Http::fake(['*' => Http::response('boom', 500)]);
    $webhook = Webhook::factory()->create(['url' => 'https://hooks.example.com/in']);
    $delivery = WebhookDelivery::factory()->create(['webhook_id' => $webhook->id]);

    $job = (new SendWebhook($delivery))->withFakeQueueInteractions();
    $job->handle();

    $job->assertReleased(30);
    expect($delivery->refresh()->status)->toBe(WebhookDeliveryStatus::Pending)
        ->and($delivery->attempts)->toBe(1)
        ->and($delivery->response_status)->toBe(500);

    $delivery->update(['attempts' => SendWebhook::MAX_ATTEMPTS - 1]);
    (new SendWebhook($delivery->refresh()))->withFakeQueueInteractions()->handle();

    expect($delivery->refresh()->status)->toBe(WebhookDeliveryStatus::Failed)
        ->and($delivery->attempts)->toBe(SendWebhook::MAX_ATTEMPTS);
});

test('an address inside the server network is never called', function (string $url) {
    Http::fake();
    $webhook = Webhook::factory()->create(['url' => $url]);

    $delivery = app(DispatchWebhooks::class)->queueFor($webhook, WebhookEvent::Ping, [])->refresh();

    Http::assertNothingSent();
    expect($delivery->status)->toBe(WebhookDeliveryStatus::Failed);
})->with(['http://hooks.example.com/in', 'https://localhost/in', 'https://127.0.0.1/in', 'https://10.0.0.5/in', 'https://169.254.169.254/latest', 'https://[::1]/in', 'ftp://example.com/in']);

test('a webhook that was switched off after the call was queued is not called', function () {
    Http::fake();
    $webhook = Webhook::factory()->inactive()->create();
    $delivery = WebhookDelivery::factory()->create(['webhook_id' => $webhook->id]);

    (new SendWebhook($delivery))->handle();

    Http::assertNothingSent();
    expect($delivery->refresh()->status)->toBe(WebhookDeliveryStatus::Failed);
});

test('the subscriber events are sent', function () {
    Queue::fake();
    Webhook::factory()->create();

    $subscriber = Subscriber::factory()->create(['status' => SubscriberStatus::Subscribed]);
    $subscriber->unsubscribe();
    $subscriber->markBounced();
    $subscriber->delete();

    expect(WebhookDelivery::query()->orderBy('id')->pluck('event')->all())->toBe([
        'subscriber.created',
        'subscriber.subscribed',
        'subscriber.unsubscribed',
        'subscriber.bounced',
        'subscriber.deleted',
    ]);
});

test('a subscriber who is not confirmed yet is not announced as subscribed', function () {
    Queue::fake();
    Webhook::factory()->forEvents(WebhookEvent::SubscriberSubscribed)->create();

    $subscriber = Subscriber::factory()->create(['status' => SubscriberStatus::Unconfirmed]);
    expect(WebhookDelivery::query()->count())->toBe(0);

    $subscriber->update(['status' => SubscriberStatus::Subscribed]);
    expect(WebhookDelivery::query()->count())->toBe(1);
});

test('joining and leaving a list are sent', function () {
    Queue::fake();
    Webhook::factory()->forEvents(WebhookEvent::ListMemberAdded, WebhookEvent::ListMemberRemoved)->create();
    $subscriber = Subscriber::factory()->create();
    $list = MailingList::factory()->create();

    $subscriber->mailingLists()->attach($list, ConsentSource::Admin->membership());
    $subscriber->mailingLists()->detach($list);

    $deliveries = WebhookDelivery::query()->orderBy('id')->get();

    expect($deliveries->pluck('event')->all())->toBe(['list.member_added', 'list.member_removed'])
        ->and($deliveries[0]->payload['data']['list']['id'])->toBe($list->uuid)
        ->and($deliveries[0]->payload['data']['subscriber']['id'])->toBe($subscriber->uuid);
});

test('starting and finishing a campaign are sent', function () {
    Queue::fake();
    Webhook::factory()->forEvents(WebhookEvent::CampaignStarted, WebhookEvent::CampaignCompleted)->create();
    $campaign = Campaign::factory()->create(['type' => CampaignType::Broadcast, 'status' => CampaignStatus::Draft]);

    $campaign->start();
    $campaign->completeIfFinished();

    $deliveries = WebhookDelivery::query()->orderBy('id')->get();

    expect($deliveries->pluck('event')->all())->toBe(['campaign.started', 'campaign.completed'])
        ->and($deliveries[0]->payload['data']['campaign'])->toMatchArray(['id' => $campaign->uuid, 'name' => $campaign->name]);
});

test('the webhook pages need their permissions', function () {
    $webhook = Webhook::factory()->create();

    $this->get(route('webhooks.index'))->assertRedirect(route('login'));

    $this->actingAs(userWithPermissions(Permission::WebhooksView));
    $this->get(route('webhooks.index'))->assertOk()->assertSee($webhook->name);
    $this->get(route('webhooks.create'))->assertForbidden();
    $this->get(route('webhooks.edit', $webhook))->assertForbidden();
});

test('a webhook can be created, with a generated secret', function () {
    $this->actingAs(userWithPermissions(Permission::WebhooksView, Permission::WebhooksCreate));

    Livewire::test('pages::webhooks.form-page')
        ->set('name', 'CRM')
        ->set('url', 'https://crm.example.com/hook')
        ->set('events', [WebhookEvent::SubscriberCreated->value])
        ->call('save')
        ->assertHasNoErrors();

    $webhook = Webhook::query()->firstOrFail();

    expect($webhook->secret)->toStartWith('whsec_')
        ->and($webhook->events)->toBe(['subscriber.created'])
        ->and($webhook->is_active)->toBeTrue()
        ->and(DB::table('webhooks')->value('secret'))->not->toBe($webhook->secret);
});

test('the webhook form is validated', function () {
    $this->actingAs(userWithPermissions(Permission::WebhooksCreate));

    Livewire::test('pages::webhooks.form-page')
        ->set('name', '')
        ->set('url', 'https://localhost/hook')
        ->set('events', ['ping'])
        ->call('save')
        ->assertHasErrors(['name', 'url', 'events.0']);

    Livewire::test('pages::webhooks.form-page')
        ->set('name', 'x')
        ->set('url', 'not a url')
        ->set('events', [])
        ->call('save')
        ->assertHasErrors(['url', 'events']);

    expect(Webhook::query()->count())->toBe(0);
});

test('a webhook can be edited, tested, given a new secret and deleted', function () {
    Http::fake(['*' => Http::response('ok')]);
    $webhook = Webhook::factory()->create(['url' => 'https://hooks.example.com/in']);
    $oldSecret = $webhook->secret;
    $this->actingAs(userWithPermissions(Permission::WebhooksView, Permission::WebhooksUpdate, Permission::WebhooksDelete));

    $page = Livewire::test('pages::webhooks.form-page', ['webhook' => $webhook])
        ->set('isActive', false)
        ->call('save')
        ->assertHasNoErrors()
        ->call('sendTest')
        ->call('regenerateSecret');

    $webhook->refresh();
    expect($webhook->is_active)->toBeFalse()
        ->and($webhook->secret)->not->toBe($oldSecret)
        ->and($webhook->deliveries()->where('event', 'ping')->value('status'))->toBe(WebhookDeliveryStatus::Succeeded);

    $page->assertSee('ping');

    Livewire::test('pages::webhooks.index-page')->call('confirmDelete', $webhook->uuid)->call('delete');
    expect(Webhook::query()->count())->toBe(0)->and(WebhookDelivery::query()->count())->toBe(0);
});
