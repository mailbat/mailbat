<?php

use App\Enums\CampaignDeliveryStatus;
use App\Enums\ConsentSource;
use App\Enums\MachineTrafficReason;
use App\Enums\Permission;
use App\Enums\UnsubscribeReason;
use App\Models\BounceEvent;
use App\Models\Campaign;
use App\Models\CampaignClick;
use App\Models\CampaignDelivery;
use App\Models\CampaignEmail;
use App\Models\CampaignRecipient;
use App\Models\MailingList;
use App\Models\MailingListSubscription;
use App\Models\Subscriber;
use App\Models\TransactionalMessage;
use App\Models\Unsubscription;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

/**
 * A delivery of an email of the campaign to the subscriber.
 *
 * @param  array<string, mixed>  $attributes
 */
function timelineDelivery(Campaign $campaign, Subscriber $subscriber, array $attributes = []): CampaignDelivery
{
    $recipient = CampaignRecipient::query()->where(['campaign_id' => $campaign->id, 'subscriber_id' => $subscriber->id])->first()
        ?? CampaignRecipient::factory()->create(['campaign_id' => $campaign->id, 'subscriber_id' => $subscriber->id]);

    return CampaignDelivery::factory()->create([
        'campaign_email_id' => CampaignEmail::factory()->for($campaign)->create(['subject' => 'Spring is here'])->id,
        'campaign_recipient_id' => $recipient->id,
    ] + $attributes);
}

/**
 * The types of the events on the subscriber's timeline, the latest first.
 *
 * @return list<string>
 */
function timelineTypes(Subscriber $subscriber): array
{
    return collect(Livewire::test('pages::subscribers.form-page', ['subscriber' => $subscriber])->get('timeline')['events'])
        ->map(fn ($event): string => $event->type->value)
        ->all();
}

test('the timeline shows what happened to the subscriber, the latest first', function () {
    $this->actingAs(superAdmin());
    $this->travelTo('2027-03-01 10:00:00');
    $subscriber = Subscriber::factory()->create();
    Mail::fake();
    $list = MailingList::factory()->doubleOptIn()->create(['name' => 'Newsletter']);
    $list->subscribers()->attach($subscriber, ConsentSource::Form->membership('Footer form', '203.0.113.7'));
    MailingListSubscription::query()->update(['confirmed_at' => now()->addHour()]);
    $campaign = Campaign::factory()->create(['name' => 'Spring sale']);

    $this->travelTo('2027-03-02 10:00:00');
    $delivery = timelineDelivery($campaign, $subscriber, ['sent_at' => now(), 'opened_at' => now()->addHours(2), 'open_count' => 3, 'machine_open_count' => 2]);
    CampaignClick::factory()->for($delivery, 'delivery')->create(['url' => 'https://example.com/sale', 'clicked_at' => now()->addHours(3)]);
    CampaignClick::factory()->for($delivery, 'delivery')->create(['url' => 'https://example.com/scanned', 'clicked_at' => now()->addMinute(), 'machine_reason' => MachineTrafficReason::UserAgent]);
    timelineDelivery($campaign, $subscriber, ['status' => CampaignDeliveryStatus::Failed, 'sent_at' => now()->addHours(4), 'error' => 'Mailbox unavailable']);

    $this->travelTo('2027-03-03 10:00:00');
    BounceEvent::factory()->soft()->create(['subscriber_id' => $subscriber->id, 'email' => $subscriber->email, 'occurred_at' => now(), 'campaign_id' => $campaign->id]);

    $this->travelTo('2027-03-04 10:00:00');
    Unsubscription::factory()->create(['subscriber_id' => $subscriber->id, 'campaign_id' => $campaign->id, 'reason' => UnsubscribeReason::TooMany]);
    MailingListSubscription::query()->update(['unsubscribed_at' => now()->addSeconds(2)]);

    $this->travelTo('2027-03-05 10:00:00');
    TransactionalMessage::factory()->sent()->create(['subscriber_id' => $subscriber->id, 'to' => $subscriber->email, 'subject' => 'Your receipt']);

    // Someone else's email is not on it.
    timelineDelivery($campaign, Subscriber::factory()->create());

    expect(timelineTypes($subscriber))->toBe([
        'transactional_sent', 'unsubscribed', 'bounced', 'email_failed', 'link_clicked', 'email_opened', 'email_sent', 'confirmed', 'subscribed', 'added',
    ]);

    $this->get(route('subscribers.edit', $subscriber))
        ->assertOk()
        ->assertSee('Joined the list Newsletter')
        ->assertSee('Footer form')
        ->assertSee('Opened an email of Spring sale')
        ->assertSee('opened 3 times')
        ->assertSee('https://example.com/sale')
        ->assertDontSee('https://example.com/scanned')
        ->assertSee('Mailbox unavailable')
        ->assertSee('Reason: '.UnsubscribeReason::TooMany->label().' · Lists: Newsletter')
        ->assertSee('Your receipt')
        ->assertSee(route('campaigns.stats', $campaign));
});

test('lists left at the same moment without an unsubscribe link are one event', function () {
    $this->actingAs(superAdmin());
    $subscriber = Subscriber::factory()->create();
    MailingList::factory()->create(['name' => 'Alpha'])->subscribers()->attach($subscriber, ['unsubscribed_at' => now()]);
    MailingList::factory()->create(['name' => 'Beta'])->subscribers()->attach($subscriber, ['unsubscribed_at' => now()->addSeconds(5)]);
    MailingList::factory()->create(['name' => 'Gamma'])->subscribers()->attach($subscriber, ['unsubscribed_at' => now()->addDays(3)]);

    expect(array_count_values(timelineTypes($subscriber))['left_lists'])->toBe(2);

    $this->get(route('subscribers.edit', $subscriber))
        ->assertSee('Left the lists Alpha, Beta')
        ->assertSee('Left the list Gamma');
});

test('the timeline shows the latest events first and more on request', function () {
    $this->actingAs(superAdmin());
    $subscriber = Subscriber::factory()->create(['created_at' => now()->subYear()]);
    $campaign = Campaign::factory()->create();

    foreach (range(1, 30) as $daysAgo) {
        timelineDelivery($campaign, $subscriber, ['sent_at' => now()->subDays($daysAgo)]);
    }

    $component = Livewire::test('pages::subscribers.form-page', ['subscriber' => $subscriber]);

    expect($component->get('timeline')['events'])->toHaveCount(25)
        ->and($component->get('timeline')['events'][0]->occurredAt->isSameDay(now()->subDay()))->toBeTrue()
        ->and($component->get('timeline')['hasMore'])->toBeTrue();

    $component->call('showMoreTimeline');

    expect($component->get('timeline')['events'])->toHaveCount(31)
        ->and($component->get('timeline')['hasMore'])->toBeFalse();
});

test('the campaigns are linked only for those who can view them', function () {
    $subscriber = Subscriber::factory()->create();
    $campaign = Campaign::factory()->create(['name' => 'Spring sale']);
    timelineDelivery($campaign, $subscriber);

    $this->actingAs(userWithPermissions(Permission::SubscribersView, Permission::SubscribersUpdate))
        ->get(route('subscribers.edit', $subscriber))
        ->assertSee('Received an email of Spring sale')
        ->assertDontSee(route('campaigns.stats', $campaign));
});
