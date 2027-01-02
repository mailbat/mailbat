<?php

use App\Enums\CampaignStatus;
use App\Enums\Permission;
use App\Mcp\Servers\MailbatServer;
use App\Mcp\Tools\GetCampaignStatisticsTool;
use App\Mcp\Tools\GetCampaignTool;
use App\Mcp\Tools\GetSubscriberTool;
use App\Mcp\Tools\ListCampaignsTool;
use App\Mcp\Tools\ListMailingListsTool;
use App\Mcp\Tools\ListSegmentsTool;
use App\Mcp\Tools\ListSubscribersTool;
use App\Models\Campaign;
use App\Models\CampaignEmail;
use App\Models\MailingList;
use App\Models\Segment;
use App\Models\Subscriber;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;

test('the ai app is only offered the tools the role of the user allows', function () {
    Passport::actingAs(userWithPermissions(Permission::ListsView, Permission::SegmentsView), ['mcp:use']);

    $response = $this->postJson(route('mcp'), ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);

    expect(array_column($response->json('result.tools'), 'name'))
        ->toEqualCanonicalizing(['list_mailing_lists', 'list_segments']);
});

test('a tool the role of the user does not allow cannot be called', function (string $tool, Permission $otherPermission) {
    MailbatServer::actingAs(userWithPermissions($otherPermission))
        ->tool($tool, ['id' => (string) Str::uuid()])
        ->assertHasErrors();
})->with([
    'lists' => [ListMailingListsTool::class, Permission::SubscribersView],
    'subscribers' => [ListSubscribersTool::class, Permission::ListsView],
    'subscriber' => [GetSubscriberTool::class, Permission::ListsView],
    'segments' => [ListSegmentsTool::class, Permission::CampaignsView],
    'campaigns' => [ListCampaignsTool::class, Permission::SubscribersView],
    'campaign' => [GetCampaignTool::class, Permission::SubscribersView],
    'statistics' => [GetCampaignStatisticsTool::class, Permission::SubscribersView],
]);

test('mailing lists are listed by name without the archived ones unless asked for', function () {
    $newsletter = MailingList::factory()->create(['name' => 'Newsletter']);
    $newsletter->subscribers()->attach(Subscriber::factory()->count(2)->create());
    MailingList::factory()->create(['name' => 'Customers']);
    MailingList::factory()->archived()->create(['name' => 'Old']);
    $server = MailbatServer::actingAs(userWithPermissions(Permission::ListsView));

    $server->tool(ListMailingListsTool::class)
        ->assertOk()
        ->assertStructuredContentPath('data.0.name', 'Customers')
        ->assertStructuredContentPath('data.1.name', 'Newsletter')
        ->assertStructuredContentPath('data.1.subscribers_count', 2)
        ->assertStructuredContentPath('meta.total', 2);

    $server->tool(ListMailingListsTool::class, ['archived' => true])
        ->assertStructuredContentPath('meta.total', 3);
});

test('subscribers are searched on a list, a page at a time', function () {
    $list = MailingList::factory()->create();
    $list->subscribers()->attach([
        Subscriber::factory()->withoutDetails()->create(['email' => 'anna@example.com'])->id,
        Subscriber::factory()->withoutDetails()->create(['email' => 'anita@example.com'])->id,
        Subscriber::factory()->withoutDetails()->create(['email' => 'bela@example.com'])->id,
    ]);
    Subscriber::factory()->withoutDetails()->create(['email' => 'anna@elsewhere.com']);

    MailbatServer::actingAs(userWithPermissions(Permission::SubscribersView))
        ->tool(ListSubscribersTool::class, ['list' => $list->uuid, 'search' => 'an', 'per_page' => 1, 'page' => 2])
        ->assertOk()
        ->assertStructuredContentCount(1, 'data')
        ->assertStructuredContentPath('data.0.email', 'anna@example.com')
        ->assertStructuredContentPath('data.0.lists.0.id', $list->uuid)
        ->assertStructuredContentPaths(['meta.page' => 2, 'meta.last_page' => 2, 'meta.total' => 2]);
});

test('a subscriber is shown by id', function () {
    $subscriber = Subscriber::factory()->create(['email' => 'anna@example.com']);
    $server = MailbatServer::actingAs(userWithPermissions(Permission::SubscribersView));

    $server->tool(GetSubscriberTool::class, ['id' => $subscriber->uuid])
        ->assertOk()
        ->assertStructuredContentPath('email', 'anna@example.com');

    $server->tool(GetSubscriberTool::class, ['id' => $missing = (string) Str::uuid()])
        ->assertHasErrors([__('mcp.errors.not_found', ['id' => $missing])]);
});

test('segments are listed by name', function () {
    Segment::factory()->create(['name' => 'VIP']);
    Segment::factory()->create(['name' => 'Active readers']);

    MailbatServer::actingAs(userWithPermissions(Permission::SegmentsView))
        ->tool(ListSegmentsTool::class)
        ->assertOk()
        ->assertStructuredContentPath('data.0.name', 'Active readers')
        ->assertStructuredContentPath('data.1.name', 'VIP');
});

test('campaigns are listed newest first and filtered by status', function () {
    $older = Campaign::factory()->create();
    $newer = Campaign::factory()->create(['status' => CampaignStatus::Active]);
    $server = MailbatServer::actingAs(userWithPermissions(Permission::CampaignsView));

    $server->tool(ListCampaignsTool::class)
        ->assertStructuredContentPath('data.0.id', $newer->uuid)
        ->assertStructuredContentPath('data.1.id', $older->uuid);

    $server->tool(ListCampaignsTool::class, ['status' => 'active'])
        ->assertStructuredContentCount(1, 'data')
        ->assertStructuredContentPath('data.0.id', $newer->uuid);
});

test('a campaign is shown with the emails of its sequence', function () {
    $campaign = Campaign::factory()->create();
    CampaignEmail::factory()->for($campaign)->create(['subject' => 'Welcome']);

    MailbatServer::actingAs(userWithPermissions(Permission::CampaignsView))
        ->tool(GetCampaignTool::class, ['id' => $campaign->uuid])
        ->assertOk()
        ->assertStructuredContentPath('id', $campaign->uuid)
        ->assertStructuredContentPath('emails.0.subject', 'Welcome');
});

test('the statistics of a campaign are reported', function () {
    $campaign = Campaign::factory()->create();

    MailbatServer::actingAs(userWithPermissions(Permission::CampaignsView))
        ->tool(GetCampaignStatisticsTool::class, ['id' => $campaign->uuid])
        ->assertOk()
        ->assertStructuredContentPath('campaign', $campaign->uuid)
        ->assertStructuredContentPath('deliveries.sent', 0)
        ->assertStructuredContentCount(48, 'hourly.opens');
});
