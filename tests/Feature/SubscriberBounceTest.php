<?php

use App\Enums\BounceType;
use App\Enums\SubscriberStatus;
use App\Models\BounceEvent;
use App\Models\CampaignDelivery;
use App\Models\CampaignRecipient;
use App\Models\Subscriber;
use Livewire\Livewire;

test('the soft bounce of the limit in a row marks the subscriber bounced', function () {
    $subscriber = Subscriber::factory()->create();

    foreach (range(1, Subscriber::SOFT_BOUNCE_LIMIT - 1) as $bounce) {
        $subscriber->recordBounce(BounceType::Soft);
    }

    expect($subscriber->refresh())
        ->status->toBe(SubscriberStatus::Subscribed)
        ->soft_bounce_count->toBe(Subscriber::SOFT_BOUNCE_LIMIT - 1);

    $subscriber->recordBounce(BounceType::Soft);

    expect($subscriber->refresh())
        ->status->toBe(SubscriberStatus::Bounced)
        ->soft_bounce_count->toBe(0);
});

test('an opened or clicked email starts the soft bounce count again', function (Closure $engage) {
    $subscriber = Subscriber::factory()->create();
    $delivery = CampaignDelivery::factory()->create([
        'campaign_recipient_id' => fn (array $attributes) => CampaignRecipient::factory()->create(['campaign_id' => $attributes['campaign_id'], 'subscriber_id' => $subscriber->id])->id,
    ]);
    $otherSubscriber = Subscriber::factory()->create();
    $otherSubscriber->recordBounce(BounceType::Soft);

    $subscriber->recordBounce(BounceType::Soft);
    $subscriber->recordBounce(BounceType::Soft);
    $engage($delivery);
    $subscriber->recordBounce(BounceType::Soft);

    expect($subscriber->refresh())
        ->status->toBe(SubscriberStatus::Subscribed)
        ->soft_bounce_count->toBe(1);
    expect($otherSubscriber->refresh()->soft_bounce_count)->toBe(1);
})->with([
    'opened' => [fn (CampaignDelivery $delivery) => $delivery->recordOpen()],
    'clicked' => [fn (CampaignDelivery $delivery) => $delivery->recordClick('https://example.com')],
]);

test('a hard bounce of an unconfirmed address marks it bounced', function () {
    $subscriber = Subscriber::factory()->unconfirmed()->create();

    $subscriber->recordBounce(BounceType::Hard);

    expect($subscriber->refresh()->status)->toBe(SubscriberStatus::Bounced);
});

test('an address that gets no mail keeps its status', function (Closure $makeSubscriber, BounceType $type) {
    $subscriber = $makeSubscriber();
    $status = $subscriber->status;

    $subscriber->recordBounce($type);

    expect($subscriber->refresh())
        ->status->toBe($status)
        ->soft_bounce_count->toBe(0);
})->with([
    'unsubscribed, hard bounce' => [fn () => Subscriber::factory()->unsubscribed()->create(), BounceType::Hard],
    'unsubscribed, soft bounce' => [fn () => Subscriber::factory()->unsubscribed()->create(), BounceType::Soft],
    'bounced, complaint' => [fn () => Subscriber::factory()->bounced()->create(), BounceType::Complaint],
]);

test('the edit page lists the bounces of the subscriber', function () {
    $this->actingAs(superAdmin());
    $subscriber = Subscriber::factory()->create(['soft_bounce_count' => 2]);
    BounceEvent::factory()->soft()->for($subscriber)->create(['reason' => 'Mailbox full']);
    BounceEvent::factory()->create(['reason' => 'Someone else']);

    Livewire::test('pages::subscribers.form-page', ['subscriber' => $subscriber])
        ->assertSee('Mailbox full')
        ->assertDontSee('Someone else')
        ->assertSee(__('bounces.history.soft_count', ['count' => 2, 'limit' => Subscriber::SOFT_BOUNCE_LIMIT]));

    Livewire::test('pages::subscribers.form-page', ['subscriber' => Subscriber::factory()->create()])
        ->assertDontSee(__('bounces.history.heading'));
});
