<?php

use App\Enums\ApiAbility;
use App\Enums\CampaignRecipientStatus;
use App\Enums\CampaignStatus;
use App\Enums\EmailFormat;
use App\Models\ApiToken;
use App\Models\Campaign;
use App\Models\CampaignDelivery;
use App\Models\CampaignEmail;
use App\Models\EmailTemplate;
use App\Models\MailingList;
use App\Models\Segment;
use App\Models\Subscriber;
use App\Models\User;

/**
 * The plain text of a token with the given abilities.
 *
 * @param  list<ApiAbility>  $abilities
 */
function campaignsApiToken(array $abilities): string
{
    return ApiToken::issue(User::factory()->create(), 'Automation', array_map(fn (ApiAbility $ability): string => $ability->value, $abilities))[1];
}

/**
 * A draft campaign that can be started: a list with a subscriber and an email with content.
 */
function startableApiCampaign(array $attributes = []): Campaign
{
    $campaign = Campaign::factory()->create(['type' => 'broadcast', ...$attributes]);
    $list = MailingList::factory()->create();
    $list->subscribers()->attach(Subscriber::factory()->create());
    $campaign->mailingLists()->attach($list);
    CampaignEmail::factory()->for($campaign)->create();

    return $campaign;
}

test('each endpoint needs its ability', function (string $method, Closure $route, ApiAbility $ability) {
    $campaign = startableApiCampaign();
    $others = array_values(array_filter(ApiAbility::cases(), fn (ApiAbility $other): bool => $other !== $ability));

    $this->withToken(campaignsApiToken($others))->json($method, $route($campaign))->assertForbidden();
    $this->withToken(campaignsApiToken([$ability]))->json($method, $route($campaign))->assertSuccessful();
})->with([
    'list' => ['GET', fn (Campaign $campaign) => route('api.v1.campaigns.index'), ApiAbility::CampaignsRead],
    'show' => ['GET', fn (Campaign $campaign) => route('api.v1.campaigns.show', $campaign), ApiAbility::CampaignsRead],
    'segments' => ['GET', fn (Campaign $campaign) => route('api.v1.segments.index'), ApiAbility::CampaignsRead],
    'start' => ['POST', fn (Campaign $campaign) => route('api.v1.campaigns.start', $campaign), ApiAbility::CampaignsSend],
    'stats' => ['GET', fn (Campaign $campaign) => route('api.v1.campaigns.stats', $campaign), ApiAbility::StatsRead],
]);

test('creating a campaign needs the write ability', function () {
    $this->withToken(campaignsApiToken([ApiAbility::CampaignsRead, ApiAbility::CampaignsSend]))
        ->postJson(route('api.v1.campaigns.store'), ['name' => 'Spring', 'type' => 'broadcast'])
        ->assertForbidden();
});

test('campaigns are listed newest first and filtered', function () {
    $older = Campaign::factory()->create(['type' => 'drip']);
    $newer = Campaign::factory()->create(['type' => 'broadcast', 'status' => CampaignStatus::Active]);

    $this->withToken(campaignsApiToken([ApiAbility::CampaignsRead]))
        ->getJson(route('api.v1.campaigns.index'))
        ->assertOk()
        ->assertJsonPath('data.0.id', $newer->uuid)
        ->assertJsonPath('data.1.id', $older->uuid);

    $this->getJson(route('api.v1.campaigns.index', ['status' => 'active']))
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.status', 'active');
    $this->getJson(route('api.v1.campaigns.index', ['type' => 'drip']))
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $older->uuid);
});

test('a draft is created with its lists, segment and emails', function () {
    $list = MailingList::factory()->create();
    $segment = Segment::factory()->create();
    $template = EmailTemplate::factory()->create(['subject' => 'From the template', 'format' => EmailFormat::Html, 'body' => '<p>Template body</p>']);

    $response = $this->withToken(campaignsApiToken([ApiAbility::CampaignsWrite]))
        ->postJson(route('api.v1.campaigns.store'), [
            'name' => ' Welcome series ',
            'type' => 'drip',
            'lists' => [$list->uuid],
            'segment' => $segment->uuid,
            'tracks_opens' => false,
            'emails' => [
                ['subject' => 'Hello {{ first_name }}', 'format' => 'markdown', 'body' => '# Hi'],
                ['template' => $template->uuid, 'delay_value' => 3, 'delay_unit' => 'days'],
            ],
        ])
        ->assertCreated()
        ->assertJsonPath('data.name', 'Welcome series')
        ->assertJsonPath('data.status', 'draft')
        ->assertJsonPath('data.lists.0.id', $list->uuid)
        ->assertJsonPath('data.segment.id', $segment->uuid)
        ->assertJsonPath('data.tracks_opens', false)
        ->assertJsonPath('data.emails.1', ['position' => 2, 'subject' => 'From the template', 'format' => 'html', 'delay_value' => 3, 'delay_unit' => 'days']);

    $campaign = Campaign::query()->where('uuid', $response->json('data.id'))->sole();

    expect($campaign->emails()->pluck('body')->all())->toBe(['# Hi', '<p>Template body</p>'])
        ->and($campaign->canBeStarted())->toBeTrue();
});

test('creating a campaign is validated', function (Closure $payload, string $field) {
    $this->withToken(campaignsApiToken([ApiAbility::CampaignsWrite]))
        ->postJson(route('api.v1.campaigns.store'), ['name' => 'Spring', 'type' => 'broadcast', ...$payload()])
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);

    expect(Campaign::query()->count())->toBe(0);
})->with([
    'no name' => [fn () => ['name' => ''], 'name'],
    'an unknown type' => [fn () => ['type' => 'weekly'], 'type'],
    'an archived list' => [fn () => ['lists' => [MailingList::factory()->create(['is_archived' => true])->uuid]], 'lists.0'],
    'an email without a subject' => [fn () => ['emails' => [['body' => 'Hi']]], 'emails.0.subject'],
    'a drag and drop email without a template' => [fn () => ['emails' => [['subject' => 'Hi', 'format' => 'blocks']]], 'emails.0.format'],
    'too long a wait' => [fn () => ['emails' => [['subject' => 'Hi', 'delay_value' => 10000]]], 'emails.0.delay_value'],
]);

test('a draft is started, paused, resumed and stopped', function () {
    $campaign = startableApiCampaign();
    $this->withToken(campaignsApiToken([ApiAbility::CampaignsSend]));

    $this->postJson(route('api.v1.campaigns.start', $campaign))
        ->assertOk()
        ->assertJsonPath('data.status', 'active')
        ->assertJsonPath('meta.subscribers_count', 1);
    $this->postJson(route('api.v1.campaigns.start', $campaign))->assertStatus(409);

    $this->postJson(route('api.v1.campaigns.pause', $campaign))->assertOk()->assertJsonPath('data.status', 'paused');
    $this->postJson(route('api.v1.campaigns.pause', $campaign))->assertStatus(409);
    $this->postJson(route('api.v1.campaigns.resume', $campaign))->assertOk()->assertJsonPath('data.status', 'active');
    $this->postJson(route('api.v1.campaigns.stop', $campaign))->assertOk()->assertJsonPath('data.status', 'stopped');
    $this->postJson(route('api.v1.campaigns.resume', $campaign))->assertStatus(409);

    expect($campaign->recipients()->sole()->status)->toBe(CampaignRecipientStatus::Stopped);
});

test('a campaign that is not ready is not started', function () {
    $campaign = Campaign::factory()->create();

    $this->withToken(campaignsApiToken([ApiAbility::CampaignsSend]))
        ->postJson(route('api.v1.campaigns.start', $campaign))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('campaign');

    expect($campaign->fresh()->status)->toBe(CampaignStatus::Draft);
});

test('a broadcast is scheduled, a drip campaign is not', function () {
    $this->freezeSecond();
    $broadcast = startableApiCampaign();
    $drip = startableApiCampaign(['type' => 'drip']);
    $this->withToken(campaignsApiToken([ApiAbility::CampaignsSend]));

    $this->postJson(route('api.v1.campaigns.start', $broadcast), ['scheduled_at' => now()->addDay()->toIso8601String()])
        ->assertOk()
        ->assertJsonPath('data.status', 'draft')
        ->assertJsonPath('data.scheduled_at', now()->addDay()->utc()->toIso8601String());
    $this->postJson(route('api.v1.campaigns.start', $drip), ['scheduled_at' => now()->addDay()->toIso8601String()])
        ->assertJsonValidationErrors('scheduled_at');
    $this->postJson(route('api.v1.campaigns.start', $drip), ['scheduled_at' => now()->subHour()->toIso8601String()])
        ->assertJsonValidationErrors('scheduled_at');

    expect($drip->fresh())->status->toBe(CampaignStatus::Draft)->scheduled_at->toBeNull();
});

test('the statistics of a campaign are read', function () {
    $campaign = Campaign::factory()->create(['status' => CampaignStatus::Active, 'started_at' => now()]);
    $email = CampaignEmail::factory()->for($campaign)->create(['subject' => 'Welcome']);
    $opened = CampaignDelivery::factory()->for($email, 'email')->create(['opened_at' => now()]);
    CampaignDelivery::factory()->for($email, 'email')->create();
    $opened->recordClick('https://example.com/shop');

    $this->withToken(campaignsApiToken([ApiAbility::StatsRead]))
        ->getJson(route('api.v1.campaigns.stats', $campaign))
        ->assertOk()
        ->assertJsonPath('data.deliveries', ['sent' => 2, 'failed' => 0, 'opened' => 1, 'clicked' => 1, 'open_rate' => 50, 'click_rate' => 50])
        ->assertJsonPath('data.top_links.0', ['url' => 'https://example.com/shop', 'clicks' => 1, 'recipients' => 1])
        ->assertJsonPath('data.emails.0.subject', 'Welcome')
        ->assertJsonPath('data.deliverability.complaint_rate', 0)
        ->assertJsonPath('data.unsubscriptions.total', 0)
        ->assertJsonPath('data.hourly.opens.0', 1)
        ->assertJsonPath('data.hourly.clicks.0', 1)
        ->assertJsonCount(48, 'data.hourly.opens');
});

test('segments are listed by name', function () {
    Segment::factory()->create(['name' => 'VIP']);
    Segment::factory()->create(['name' => 'Active readers']);

    $this->withToken(campaignsApiToken([ApiAbility::CampaignsRead]))
        ->getJson(route('api.v1.segments.index'))
        ->assertOk()
        ->assertJsonPath('data.*.name', ['Active readers', 'VIP']);
});
