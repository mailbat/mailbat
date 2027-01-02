<?php

use App\Enums\CampaignStatus;
use App\Enums\Permission;
use App\Mcp\Servers\MailbatServer;
use App\Mcp\Tools\DeleteSubscriberTool;
use App\Mcp\Tools\PauseCampaignTool;
use App\Mcp\Tools\ResumeCampaignTool;
use App\Mcp\Tools\StartCampaignTool;
use App\Mcp\Tools\StopCampaignTool;
use App\Models\Campaign;
use App\Models\CampaignEmail;
use App\Models\MailingList;
use App\Models\Subscriber;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;

/**
 * A draft broadcast that can be started: a list with a subscriber and an email with content.
 */
function startableMcpCampaign(): Campaign
{
    $campaign = Campaign::factory()->create(['type' => 'broadcast']);
    $list = MailingList::factory()->create();
    $list->subscribers()->attach(Subscriber::factory()->create());
    $campaign->mailingLists()->attach($list);
    CampaignEmail::factory()->for($campaign)->create();

    return $campaign;
}

test('a dangerous tool the role of the user does not allow cannot be called', function (string $tool, Permission $otherPermission) {
    MailbatServer::actingAs(userWithPermissions($otherPermission))
        ->tool($tool, ['id' => (string) Str::uuid(), 'email' => 'anna@example.com'])
        ->assertHasErrors();
})->with([
    'start' => [StartCampaignTool::class, Permission::CampaignsUpdate],
    'pause' => [PauseCampaignTool::class, Permission::CampaignsUpdate],
    'resume' => [ResumeCampaignTool::class, Permission::CampaignsUpdate],
    'stop' => [StopCampaignTool::class, Permission::CampaignsUpdate],
    'delete subscriber' => [DeleteSubscriberTool::class, Permission::SubscribersUpdate],
]);

test('the ai app is told which tools are destructive', function () {
    Passport::actingAs(superAdmin(), ['mcp:use']);

    $tools = collect($this->postJson(route('mcp'), ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->json('result.tools'))
        ->mapWithKeys(fn (array $tool): array => [$tool['name'] => $tool['annotations']['destructiveHint'] ?? null]);

    expect($tools->filter(fn (?bool $isDestructive): bool => $isDestructive === true)->keys()->all())
        ->toEqualCanonicalizing(['start_campaign', 'resume_campaign', 'stop_campaign', 'delete_subscriber', 'remove_subscriber_from_list'])
        ->and($tools->only(['add_subscriber', 'add_subscriber_to_list', 'create_campaign_draft', 'pause_campaign'])->unique()->values()->all())
        ->toBe([false]);
});

test('a draft is started, paused, resumed and stopped', function () {
    $campaign = startableMcpCampaign();
    $server = MailbatServer::actingAs(userWithPermissions(Permission::CampaignsSend));

    $server->tool(StartCampaignTool::class, ['id' => $campaign->uuid])
        ->assertOk()
        ->assertStructuredContentPath('campaign.status', CampaignStatus::Active->value)
        ->assertStructuredContentPath('subscribers_count', 1);

    $server->tool(StartCampaignTool::class, ['id' => $campaign->uuid])->assertHasErrors([__('api.campaigns.not_draft')]);
    $server->tool(ResumeCampaignTool::class, ['id' => $campaign->uuid])->assertHasErrors([__('api.campaigns.not_paused')]);

    $server->tool(PauseCampaignTool::class, ['id' => $campaign->uuid])->assertStructuredContentPath('status', CampaignStatus::Paused->value);
    $server->tool(ResumeCampaignTool::class, ['id' => $campaign->uuid])->assertStructuredContentPath('status', CampaignStatus::Active->value);
    $server->tool(StopCampaignTool::class, ['id' => $campaign->uuid])->assertStructuredContentPath('status', CampaignStatus::Stopped->value);

    $server->tool(PauseCampaignTool::class, ['id' => $campaign->uuid])->assertHasErrors([__('api.campaigns.not_active')]);
    $server->tool(StopCampaignTool::class, ['id' => $campaign->uuid])->assertHasErrors([__('api.campaigns.not_stoppable')]);
});

test('a broadcast is scheduled instead of started', function () {
    $campaign = startableMcpCampaign();

    MailbatServer::actingAs(userWithPermissions(Permission::CampaignsSend))
        ->tool(StartCampaignTool::class, ['id' => $campaign->uuid, 'scheduled_at' => now()->addDay()->toIso8601String()])
        ->assertOk()
        ->assertStructuredContentPath('campaign.status', CampaignStatus::Draft->value)
        ->assertStructuredContentPath('subscribers_count', null);

    expect($campaign->fresh()->scheduled_at)->not->toBeNull();
});

test('a campaign that is not ready is not started', function () {
    $campaign = Campaign::factory()->create();

    MailbatServer::actingAs(userWithPermissions(Permission::CampaignsSend))
        ->tool(StartCampaignTool::class, ['id' => $campaign->uuid])
        ->assertHasErrors([__('campaigns.lifecycle.start_requirements')]);

    expect($campaign->fresh()->status)->toBe(CampaignStatus::Draft);
});

test('a subscriber is only deleted with their email address as a check', function () {
    $subscriber = Subscriber::factory()->create(['email' => 'anna@example.com']);
    $server = MailbatServer::actingAs(userWithPermissions(Permission::SubscribersDelete));

    $server->tool(DeleteSubscriberTool::class, ['id' => $subscriber->uuid, 'email' => 'bela@example.com'])
        ->assertHasErrors([__('mcp.errors.email_mismatch')]);
    expect($subscriber->fresh())->not->toBeNull();

    $server->tool(DeleteSubscriberTool::class, ['id' => $subscriber->uuid, 'email' => 'Anna@Example.com'])
        ->assertOk()
        ->assertSee(__('mcp.subscriber_deleted', ['email' => 'anna@example.com']));
    expect($subscriber->fresh())->toBeNull();
});
