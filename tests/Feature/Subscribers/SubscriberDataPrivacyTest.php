<?php

use App\Enums\ConsentSource;
use App\Enums\Permission;
use App\Models\BounceEvent;
use App\Models\Campaign;
use App\Models\CampaignClick;
use App\Models\CampaignDelivery;
use App\Models\CampaignEmail;
use App\Models\CampaignRecipient;
use App\Models\MailingList;
use App\Models\Subscriber;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/**
 * A subscriber with a list, a campaign delivery that was opened and clicked, and a bounce.
 */
function trackedSubscriber(string $email = 'anna@example.com'): Subscriber
{
    $subscriber = Subscriber::factory()->create(['email' => $email, 'first_name' => 'Anna', 'attributes' => ['city' => 'Szeged']]);
    MailingList::factory()->create(['name' => 'Newsletter'])
        ->subscribers()->attach($subscriber, ConsentSource::Form->membership('Footer form', '203.0.113.7'));

    $campaign = Campaign::factory()->create(['name' => 'Spring sale']);
    $recipient = CampaignRecipient::factory()->create(['campaign_id' => $campaign->id, 'subscriber_id' => $subscriber->id]);
    $delivery = CampaignDelivery::factory()->opened()->create([
        'campaign_email_id' => CampaignEmail::factory()->for($campaign)->create(['subject' => 'Hello'])->id,
        'campaign_recipient_id' => $recipient->id,
    ]);
    CampaignClick::factory()->create(['campaign_delivery_id' => $delivery->id, 'url' => 'https://example.com/shop']);
    BounceEvent::factory()->soft()->create(['subscriber_id' => $subscriber->id, 'email' => $email]);

    return $subscriber;
}

test('deleting a subscriber erases every trace of them, tracking data and bounces included', function () {
    $this->actingAs(superAdmin());
    $subscriber = trackedSubscriber();
    $other = trackedSubscriber('peter@example.com');
    // A bounce reported about the address before the subscriber existed, or after it lost its link.
    BounceEvent::factory()->create(['subscriber_id' => null, 'email' => 'anna@example.com', 'reason' => 'mailbox full']);

    Livewire::test('pages::subscribers.form-page', ['subscriber' => $subscriber])->call('delete');

    expect(Subscriber::where('email', 'anna@example.com')->exists())->toBeFalse()
        ->and(DB::table('mailing_list_subscriber')->where('subscriber_id', $subscriber->id)->exists())->toBeFalse()
        ->and(CampaignRecipient::where('subscriber_id', $subscriber->id)->exists())->toBeFalse()
        ->and(BounceEvent::where('email', 'anna@example.com')->exists())->toBeFalse();

    // Only the deleted subscriber's data is gone.
    expect(CampaignDelivery::count())->toBe(1)
        ->and(CampaignClick::count())->toBe(1)
        ->and(BounceEvent::where('subscriber_id', $other->id)->count())->toBe(1);
});

test('the data of a subscriber can be downloaded as JSON', function () {
    $this->actingAs(userWithPermissions(Permission::SubscribersExport));
    $subscriber = trackedSubscriber();

    $response = $this->get(route('subscribers.data-export', $subscriber))->assertOk();

    expect($response->headers->get('Content-Disposition'))->toContain('attachment')->toContain('.json');

    $data = json_decode($response->getContent(), true);

    expect($data['subscriber'])->toMatchArray(['email' => 'anna@example.com', 'first_name' => 'Anna', 'attributes' => ['city' => 'Szeged']])
        ->and($data['lists'][0])->toMatchArray(['name' => 'Newsletter', 'source' => 'form', 'source_name' => 'Footer form', 'ip_address' => '203.0.113.7'])
        ->and($data['campaigns'][0]['name'])->toBe('Spring sale')
        ->and($data['campaigns'][0]['deliveries'][0]['subject'])->toBe('Hello')
        ->and($data['campaigns'][0]['deliveries'][0]['open_count'])->toBe(1)
        ->and($data['campaigns'][0]['deliveries'][0]['clicks'][0]['url'])->toBe('https://example.com/shop')
        ->and($data['bounces'][0]['type'])->toBe('soft');
});

test('the data download needs the export permission', function () {
    $subscriber = Subscriber::factory()->create();

    $this->get(route('subscribers.data-export', $subscriber))->assertRedirect(route('login'));

    $this->actingAs(userWithPermissions(Permission::SubscribersView, Permission::SubscribersUpdate));
    $this->get(route('subscribers.data-export', $subscriber))->assertForbidden();
});

test('the edit page offers the data download only to those who may export', function () {
    $subscriber = Subscriber::factory()->create();

    $this->actingAs(userWithPermissions(Permission::SubscribersUpdate));
    $this->get(route('subscribers.edit', $subscriber))->assertDontSeeHtml('data-test="data-export-button"');

    $this->actingAs(userWithPermissions(Permission::SubscribersUpdate, Permission::SubscribersExport));
    $this->get(route('subscribers.edit', $subscriber))->assertSeeHtml('href="'.route('subscribers.data-export', $subscriber).'"', false);
});

test('a stored value that is not valid UTF-8 does not empty the data download', function () {
    $this->actingAs(userWithPermissions(Permission::SubscribersExport));
    $subscriber = Subscriber::factory()->create(['email' => 'anna@example.com', 'first_name' => "Ann\xE1"]);

    $response = $this->get(route('subscribers.data-export', $subscriber))->assertOk();

    expect(json_decode($response->getContent(), true)['subscriber'])
        ->toMatchArray(['email' => 'anna@example.com', 'first_name' => "Ann\u{FFFD}"]);
})->skip(fn (): bool => DB::connection()->getDriverName() !== 'sqlite', 'MariaDB and MySQL refuse to store a value that is not valid UTF-8.');
