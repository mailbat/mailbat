<?php

use App\Enums\SegmentField;
use App\Enums\SegmentOperator;
use App\Models\Campaign;
use App\Models\CampaignDelivery;
use App\Models\CampaignEmail;
use App\Models\CampaignRecipient;
use App\Models\MailingList;
use App\Models\Segment;
use App\Models\Subscriber;

/**
 * The emails of the subscribers in a segment, sorted.
 *
 * @param  list<array<string, mixed>>  $conditions
 * @return list<string>
 */
function segmentEmails(array $conditions, bool $matchAny = false): array
{
    $segment = Segment::factory()->withConditions($conditions)->when($matchAny, fn ($factory) => $factory->matchingAny())->create();

    return $segment->subscribers()->orderBy('email')->pluck('email')->all();
}

/**
 * Condition rows, as the form stores them.
 *
 * @return array{field: string, key: string|null, operator: string, value: string|null}
 */
function condition(SegmentField $field, SegmentOperator $operator, ?string $value = null, ?string $key = null): array
{
    return ['field' => $field->value, 'key' => $key, 'operator' => $operator->value, 'value' => $value];
}

/**
 * Send an email of the campaign to the subscriber; the delivery can be given an opened_at or clicked_at.
 *
 * @param  array<string, mixed>  $delivery
 */
function deliverTo(Campaign $campaign, Subscriber $subscriber, array $delivery = []): void
{
    $email = CampaignEmail::factory()->for($campaign)->create();
    $recipient = CampaignRecipient::factory()->create(['campaign_id' => $campaign->id, 'subscriber_id' => $subscriber->id]);

    CampaignDelivery::factory()->create(['campaign_email_id' => $email->id, 'campaign_recipient_id' => $recipient->id] + $delivery);
}

test('text fields can be compared in every way', function () {
    Subscriber::factory()->create(['email' => 'anna@example.com', 'first_name' => 'Anna']);
    Subscriber::factory()->create(['email' => 'bela@test.hu', 'first_name' => 'Béla']);
    Subscriber::factory()->create(['email' => 'cili@example.com', 'first_name' => null]);

    expect(segmentEmails([condition(SegmentField::FirstName, SegmentOperator::Equals, 'Anna')]))->toBe(['anna@example.com'])
        ->and(segmentEmails([condition(SegmentField::FirstName, SegmentOperator::NotEquals, 'Anna')]))->toBe(['bela@test.hu', 'cili@example.com'])
        ->and(segmentEmails([condition(SegmentField::Email, SegmentOperator::Contains, 'example')]))->toBe(['anna@example.com', 'cili@example.com'])
        ->and(segmentEmails([condition(SegmentField::Email, SegmentOperator::NotContains, 'example')]))->toBe(['bela@test.hu'])
        ->and(segmentEmails([condition(SegmentField::Email, SegmentOperator::StartsWith, 'be')]))->toBe(['bela@test.hu'])
        ->and(segmentEmails([condition(SegmentField::FirstName, SegmentOperator::IsSet)]))->toBe(['anna@example.com', 'bela@test.hu'])
        ->and(segmentEmails([condition(SegmentField::FirstName, SegmentOperator::IsNotSet)]))->toBe(['cili@example.com']);
});

test('the wildcards of a pattern match themselves only', function () {
    Subscriber::factory()->create(['email' => 'a@example.com', 'first_name' => '100% sure']);
    Subscriber::factory()->create(['email' => 'b@example.com', 'first_name' => '1000 sure']);
    Subscriber::factory()->create(['email' => 'c@example.com', 'first_name' => 'a_b']);
    Subscriber::factory()->create(['email' => 'd@example.com', 'first_name' => 'axb']);

    expect(segmentEmails([condition(SegmentField::FirstName, SegmentOperator::Contains, '100%')]))->toBe(['a@example.com'])
        ->and(segmentEmails([condition(SegmentField::FirstName, SegmentOperator::Contains, 'a_b')]))->toBe(['c@example.com']);
});

test('custom attributes can be compared', function () {
    Subscriber::factory()->create(['email' => 'a@example.com', 'attributes' => ['city' => 'Budapest', 'vip' => 'yes']]);
    Subscriber::factory()->create(['email' => 'b@example.com', 'attributes' => ['city' => 'Debrecen']]);
    Subscriber::factory()->create(['email' => 'c@example.com', 'attributes' => null]);

    expect(segmentEmails([condition(SegmentField::Attribute, SegmentOperator::Equals, 'Budapest', 'city')]))->toBe(['a@example.com'])
        ->and(segmentEmails([condition(SegmentField::Attribute, SegmentOperator::NotEquals, 'Budapest', 'city')]))->toBe(['b@example.com', 'c@example.com'])
        ->and(segmentEmails([condition(SegmentField::Attribute, SegmentOperator::Contains, 'brec', 'city')]))->toBe(['b@example.com'])
        ->and(segmentEmails([condition(SegmentField::Attribute, SegmentOperator::IsSet, null, 'vip')]))->toBe(['a@example.com'])
        ->and(segmentEmails([condition(SegmentField::Attribute, SegmentOperator::IsNotSet, null, 'vip')]))->toBe(['b@example.com', 'c@example.com']);
});

test('an attribute name that is not safe in a JSON path matches nobody', function () {
    Subscriber::factory()->create(['attributes' => ['city' => 'Budapest']]);

    expect(segmentEmails([condition(SegmentField::Attribute, SegmentOperator::IsSet, null, 'city"] or 1=1 --')]))->toBe([])
        ->and(segmentEmails([condition(SegmentField::Attribute, SegmentOperator::IsSet, null, '')]))->toBe([]);
});

test('subscribers can be told apart by their lists', function () {
    $newsletter = MailingList::factory()->create();
    $customers = MailingList::factory()->create();
    $newsletter->subscribers()->attach(Subscriber::factory()->create(['email' => 'a@example.com']));
    $customers->subscribers()->attach(Subscriber::factory()->create(['email' => 'b@example.com']));
    Subscriber::factory()->create(['email' => 'c@example.com']);

    expect(segmentEmails([condition(SegmentField::List, SegmentOperator::Member, $newsletter->uuid)]))->toBe(['a@example.com'])
        ->and(segmentEmails([condition(SegmentField::List, SegmentOperator::NotMember, $newsletter->uuid)]))->toBe(['b@example.com', 'c@example.com']);
});

test('subscribers can be told apart by when they were added', function () {
    Subscriber::factory()->create(['email' => 'old@example.com', 'created_at' => '2026-01-10 12:00:00']);
    Subscriber::factory()->create(['email' => 'new@example.com', 'created_at' => '2026-06-10 12:00:00']);

    expect(segmentEmails([condition(SegmentField::CreatedAt, SegmentOperator::Before, '2026-03-01')]))->toBe(['old@example.com'])
        ->and(segmentEmails([condition(SegmentField::CreatedAt, SegmentOperator::After, '2026-03-01')]))->toBe(['new@example.com'])
        ->and(segmentEmails([condition(SegmentField::CreatedAt, SegmentOperator::After, 'not a date')]))->toBe([]);
});

test('subscribers can be told apart by what they did with a campaign', function () {
    $campaign = Campaign::factory()->create();
    $opener = Subscriber::factory()->create(['email' => 'opener@example.com']);
    $clicker = Subscriber::factory()->create(['email' => 'clicker@example.com']);
    $ignorer = Subscriber::factory()->create(['email' => 'ignorer@example.com']);
    $failed = Subscriber::factory()->create(['email' => 'failed@example.com']);
    Subscriber::factory()->create(['email' => 'never-got-it@example.com']);

    deliverTo($campaign, $opener, ['opened_at' => now(), 'open_count' => 1]);
    deliverTo($campaign, $clicker, ['opened_at' => now(), 'open_count' => 1, 'clicked_at' => now(), 'click_count' => 1]);
    deliverTo($campaign, $ignorer);
    deliverTo($campaign, $failed, ['status' => 'failed']);

    // Opening something of another campaign does not count.
    deliverTo(Campaign::factory()->create(), $ignorer, ['opened_at' => now(), 'open_count' => 1]);

    expect(segmentEmails([condition(SegmentField::Campaign, SegmentOperator::Opened, $campaign->uuid)]))->toBe(['clicker@example.com', 'opener@example.com'])
        ->and(segmentEmails([condition(SegmentField::Campaign, SegmentOperator::NotOpened, $campaign->uuid)]))->toBe(['ignorer@example.com'])
        ->and(segmentEmails([condition(SegmentField::Campaign, SegmentOperator::Clicked, $campaign->uuid)]))->toBe(['clicker@example.com'])
        ->and(segmentEmails([condition(SegmentField::Campaign, SegmentOperator::NotClicked, $campaign->uuid)]))->toBe(['ignorer@example.com', 'opener@example.com']);
});

test('a condition on a deleted campaign matches nobody, not even with "not"', function () {
    $campaign = Campaign::factory()->create();
    $ignorer = Subscriber::factory()->create(['email' => 'ignorer@example.com', 'first_name' => 'Anna']);
    deliverTo($campaign, $ignorer);
    $uuid = $campaign->uuid;
    $campaign->delete();

    expect(segmentEmails([condition(SegmentField::Campaign, SegmentOperator::Opened, $uuid)]))->toBe([])
        ->and(segmentEmails([condition(SegmentField::Campaign, SegmentOperator::NotOpened, $uuid)]))->toBe([])
        ->and(segmentEmails([condition(SegmentField::Campaign, SegmentOperator::NotClicked, $uuid)]))->toBe([])
        // In "any" mode the other conditions still count.
        ->and(segmentEmails([
            condition(SegmentField::Campaign, SegmentOperator::NotOpened, $uuid),
            condition(SegmentField::FirstName, SegmentOperator::Equals, 'Anna'),
        ], matchAny: true))->toBe(['ignorer@example.com']);
});

test('the conditions combine with all or any', function () {
    Subscriber::factory()->create(['email' => 'anna@example.com', 'first_name' => 'Anna']);
    Subscriber::factory()->create(['email' => 'anna@test.hu', 'first_name' => 'Anna']);
    Subscriber::factory()->create(['email' => 'bela@example.com', 'first_name' => 'Béla']);

    $conditions = [
        condition(SegmentField::FirstName, SegmentOperator::Equals, 'Anna'),
        condition(SegmentField::Email, SegmentOperator::Contains, 'example'),
    ];

    expect(segmentEmails($conditions))->toBe(['anna@example.com'])
        ->and(segmentEmails($conditions, matchAny: true))->toBe(['anna@example.com', 'anna@test.hu', 'bela@example.com']);
});

test('only subscribed subscribers are in a segment', function () {
    Subscriber::factory()->create(['email' => 'in@example.com']);
    Subscriber::factory()->unsubscribed()->create(['email' => 'unsubscribed@example.com']);
    Subscriber::factory()->bounced()->create(['email' => 'bounced@example.com']);

    expect(segmentEmails([condition(SegmentField::Email, SegmentOperator::Contains, '@')]))->toBe(['in@example.com']);
});

test('a segment without conditions or with a condition that makes no sense never widens the audience', function () {
    Subscriber::factory()->create(['email' => 'anna@example.com', 'first_name' => 'Anna']);

    $broken = [
        ['field' => 'nonsense', 'operator' => 'equals', 'value' => 'x'],
        ['field' => 'email', 'operator' => 'opened', 'value' => 'x'],
        ['field' => 'email', 'operator' => 'contains', 'value' => ''],
    ];

    expect(segmentEmails([]))->toBe([])
        ->and(segmentEmails($broken))->toBe([])
        // In "any" mode a broken condition adds nobody, while the sound ones still count.
        ->and(segmentEmails([...$broken, condition(SegmentField::FirstName, SegmentOperator::Equals, 'Anna')], matchAny: true))->toBe(['anna@example.com']);
});

test('a number attribute is compared as a number, and a value that is no number matches neither way', function () {
    Subscriber::factory()->create(['email' => 'nine@example.com', 'attributes' => ['orders' => 9]]);
    Subscriber::factory()->create(['email' => 'ten@example.com', 'attributes' => ['orders' => '10']]);
    Subscriber::factory()->create(['email' => 'half@example.com', 'attributes' => ['orders' => 2.5]]);
    Subscriber::factory()->create(['email' => 'text@example.com', 'attributes' => ['orders' => 'many']]);
    Subscriber::factory()->create(['email' => 'none@example.com']);

    expect(segmentEmails([condition(SegmentField::Attribute, SegmentOperator::GreaterThan, '9', 'orders')]))->toBe(['ten@example.com'])
        ->and(segmentEmails([condition(SegmentField::Attribute, SegmentOperator::LessThan, '9.5', 'orders')]))->toBe(['half@example.com', 'nine@example.com'])
        ->and(segmentEmails([condition(SegmentField::Attribute, SegmentOperator::GreaterThan, '-1', 'orders')]))->toBe(['half@example.com', 'nine@example.com', 'ten@example.com']);
});

test('a date attribute is compared as a date, absolutely and relatively', function () {
    $this->travelTo('2027-06-15 12:00:00');
    Subscriber::factory()->create(['email' => 'recent@example.com', 'attributes' => ['last_order' => '2027-06-10']]);
    Subscriber::factory()->create(['email' => 'old@example.com', 'attributes' => ['last_order' => '2026-01-01']]);
    Subscriber::factory()->create(['email' => 'future@example.com', 'attributes' => ['last_order' => '2027-12-24']]);
    Subscriber::factory()->create(['email' => 'text@example.com', 'attributes' => ['last_order' => 'last week']]);

    expect(segmentEmails([condition(SegmentField::Attribute, SegmentOperator::Before, '2027-06-10', 'last_order')]))->toBe(['old@example.com'])
        ->and(segmentEmails([condition(SegmentField::Attribute, SegmentOperator::After, '2027-06-10', 'last_order')]))->toBe(['future@example.com'])
        ->and(segmentEmails([condition(SegmentField::Attribute, SegmentOperator::WithinLastDays, '30', 'last_order')]))->toBe(['recent@example.com'])
        ->and(segmentEmails([condition(SegmentField::Attribute, SegmentOperator::MoreThanDaysAgo, '90', 'last_order')]))->toBe(['old@example.com']);
});

test('subscribers can be told apart by how long ago they were added', function () {
    Subscriber::factory()->create(['email' => 'new@example.com', 'created_at' => now()->subDays(3)]);
    Subscriber::factory()->create(['email' => 'old@example.com', 'created_at' => now()->subDays(100)]);

    expect(segmentEmails([condition(SegmentField::CreatedAt, SegmentOperator::WithinLastDays, '30')]))->toBe(['new@example.com'])
        ->and(segmentEmails([condition(SegmentField::CreatedAt, SegmentOperator::MoreThanDaysAgo, '90')]))->toBe(['old@example.com']);
});

test('subscribers can be told apart by their status', function () {
    Subscriber::factory()->create(['email' => 'anna@example.com']);
    Subscriber::factory()->unsubscribed()->create(['email' => 'bela@example.com']);
    Subscriber::factory()->bounced()->create(['email' => 'cili@example.com']);

    $emailsOf = fn (SegmentOperator $operator, string $status): array => Segment::factory()
        ->withConditions([condition(SegmentField::Status, $operator, $status)])
        ->create()
        ->constrain(Subscriber::query())
        ->orderBy('email')
        ->pluck('email')
        ->all();

    expect($emailsOf(SegmentOperator::Equals, 'unsubscribed'))->toBe(['bela@example.com'])
        ->and($emailsOf(SegmentOperator::NotEquals, 'unsubscribed'))->toBe(['anna@example.com', 'cili@example.com'])
        ->and($emailsOf(SegmentOperator::Equals, 'nonsense'))->toBe([]);
});

test('subscribers can be told apart by whether they opened or clicked lately', function () {
    $campaign = Campaign::factory()->create();
    $opener = Subscriber::factory()->create(['email' => 'opener@example.com']);
    $clicker = Subscriber::factory()->create(['email' => 'clicker@example.com']);
    $inactive = Subscriber::factory()->create(['email' => 'inactive@example.com']);
    $newcomer = Subscriber::factory()->create(['email' => 'newcomer@example.com']);
    Subscriber::factory()->create(['email' => 'never-mailed@example.com']);

    deliverTo($campaign, $opener, ['sent_at' => now()->subDays(100), 'opened_at' => now()->subDays(5)]);
    deliverTo($campaign, $clicker, ['sent_at' => now()->subDays(100), 'opened_at' => now()->subDays(10), 'clicked_at' => now()->subDays(10)]);
    deliverTo($campaign, $inactive, ['sent_at' => now()->subDays(100), 'opened_at' => now()->subDays(95)]);
    deliverTo(Campaign::factory()->create(), $inactive, ['sent_at' => now()->subDays(20)]);
    // Got their first email a week ago: too early to call them inactive.
    deliverTo($campaign, $newcomer, ['sent_at' => now()->subDays(7)]);

    expect(segmentEmails([condition(SegmentField::Activity, SegmentOperator::OpenedWithinDays, '30')]))->toBe(['clicker@example.com', 'opener@example.com'])
        ->and(segmentEmails([condition(SegmentField::Activity, SegmentOperator::NotOpenedWithinDays, '30')]))->toBe(['inactive@example.com'])
        ->and(segmentEmails([condition(SegmentField::Activity, SegmentOperator::ClickedWithinDays, '30')]))->toBe(['clicker@example.com'])
        ->and(segmentEmails([condition(SegmentField::Activity, SegmentOperator::NotClickedWithinDays, '30')]))->toBe(['inactive@example.com', 'opener@example.com']);
});

test('a value of the wrong kind matches nobody', function (array $condition) {
    Subscriber::factory()->create(['attributes' => ['orders' => 3]]);

    expect(segmentEmails([$condition]))->toBe([]);
})->with([
    'a number of days that is no number' => [['field' => 'created_at', 'key' => null, 'operator' => 'within_last_days', 'value' => 'thirty']],
    'no days at all' => [['field' => 'activity', 'key' => null, 'operator' => 'not_opened_within_days', 'value' => '0']],
    'a number that is no number' => [['field' => 'attribute', 'key' => 'orders', 'operator' => 'greater_than', 'value' => 'many']],
    'a date that is no date' => [['field' => 'attribute', 'key' => 'orders', 'operator' => 'before', 'value' => 'tomorrow']],
    'an operator of another field' => [['field' => 'email', 'key' => null, 'operator' => 'greater_than', 'value' => '1']],
]);
