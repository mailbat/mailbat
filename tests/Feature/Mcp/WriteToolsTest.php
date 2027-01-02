<?php

use App\Enums\CampaignStatus;
use App\Enums\ConsentSource;
use App\Enums\Permission;
use App\Enums\SubscriberStatus;
use App\Mcp\Servers\MailbatServer;
use App\Mcp\Tools\AddSubscriberToListTool;
use App\Mcp\Tools\AddSubscriberTool;
use App\Mcp\Tools\CreateCampaignDraftTool;
use App\Mcp\Tools\RemoveSubscriberFromListTool;
use App\Mcp\Tools\UpdateSubscriberTool;
use App\Models\Campaign;
use App\Models\MailingList;
use App\Models\Subscriber;
use Illuminate\Support\Str;
use Laravel\Passport\AccessToken;
use Laravel\Passport\Client;

test('a write tool the role of the user does not allow cannot be called', function (string $tool, Permission $otherPermission) {
    MailbatServer::actingAs(userWithPermissions($otherPermission))
        ->tool($tool, ['id' => (string) Str::uuid()])
        ->assertHasErrors();
})->with([
    'add subscriber' => [AddSubscriberTool::class, Permission::SubscribersUpdate],
    'update subscriber' => [UpdateSubscriberTool::class, Permission::SubscribersCreate],
    'add to list' => [AddSubscriberToListTool::class, Permission::SubscribersCreate],
    'remove from list' => [RemoveSubscriberFromListTool::class, Permission::SubscribersCreate],
    'campaign draft' => [CreateCampaignDraftTool::class, Permission::CampaignsUpdate],
]);

test('a subscriber is added to a list with the user and the ai app as the source of consent', function () {
    $list = MailingList::factory()->create();
    $user = userWithPermissions(Permission::SubscribersCreate);
    $user->update(['name' => 'Anna Kovács']);
    $app = Client::factory()->create(['name' => 'Claude']);
    $user->withAccessToken(new AccessToken(['oauth_client_id' => $app->id, 'oauth_scopes' => ['mcp:use']]));

    MailbatServer::actingAs($user)
        ->tool(AddSubscriberTool::class, ['email' => ' Bela@Example.com ', 'first_name' => 'Béla', 'lists' => [$list->uuid]])
        ->assertOk()
        ->assertStructuredContentPath('email', 'bela@example.com')
        ->assertStructuredContentPath('lists.0.id', $list->uuid);

    $subscriber = Subscriber::query()->where('email', 'bela@example.com')->sole();
    expect($subscriber->status)->toBe(SubscriberStatus::Subscribed)
        ->and(membershipOf($subscriber, $list))
        ->source->toBe(ConsentSource::Admin)
        ->source_name->toBe('Anna Kovács (Claude)')
        ->ip_address->toBeNull();
});

test('an invalid subscriber is refused with the validation message', function () {
    MailbatServer::actingAs(userWithPermissions(Permission::SubscribersCreate))
        ->tool(AddSubscriberTool::class, ['email' => 'not-an-email'])
        ->assertHasErrors();

    expect(Subscriber::query()->count())->toBe(0);
});

test('a subscriber is renamed, their fields are merged and they can be unsubscribed', function () {
    $subscriber = Subscriber::factory()->create(['first_name' => 'Anna', 'attributes' => ['city' => 'Pécs', 'plan' => 'free']]);
    $server = MailbatServer::actingAs(userWithPermissions(Permission::SubscribersUpdate));

    $server->tool(UpdateSubscriberTool::class, ['id' => $subscriber->uuid, 'first_name' => 'Anikó', 'attributes' => ['plan' => 'pro', 'city' => null]])
        ->assertOk()
        ->assertStructuredContentPath('first_name', 'Anikó')
        ->assertStructuredContentPath('attributes', ['plan' => 'pro']);

    $server->tool(UpdateSubscriberTool::class, ['id' => $subscriber->uuid, 'unsubscribe' => true])
        ->assertStructuredContentPath('status', SubscriberStatus::Unsubscribed->value);

    $server->tool(UpdateSubscriberTool::class, ['id' => $missing = (string) Str::uuid()])
        ->assertHasErrors([__('mcp.errors.not_found', ['id' => $missing])]);
});

test('a subscriber is put on a list, but not on an archived one', function () {
    $subscriber = Subscriber::factory()->create();
    $list = MailingList::factory()->create();
    $archived = MailingList::factory()->archived()->create();
    $server = MailbatServer::actingAs(userWithPermissions(Permission::SubscribersUpdate));

    $server->tool(AddSubscriberToListTool::class, ['id' => $subscriber->uuid, 'list' => $list->uuid])
        ->assertOk()
        ->assertStructuredContentPath('lists.0.id', $list->uuid);
    expect(membershipOf($subscriber, $list)->source)->toBe(ConsentSource::Admin);

    $server->tool(AddSubscriberToListTool::class, ['id' => $subscriber->uuid, 'list' => $archived->uuid])
        ->assertHasErrors([__('api_tokens.errors.list_archived')]);
});

test('a subscriber is taken off a list', function () {
    $subscriber = Subscriber::factory()->create();
    $list = MailingList::factory()->create();
    $subscriber->mailingLists()->attach($list);

    MailbatServer::actingAs(userWithPermissions(Permission::SubscribersUpdate))
        ->tool(RemoveSubscriberFromListTool::class, ['id' => $subscriber->uuid, 'list' => $list->uuid])
        ->assertOk()
        ->assertStructuredContentCount(0, 'lists');

    expect($subscriber->mailingLists()->count())->toBe(0);
});

test('a draft campaign is created with its lists and emails', function () {
    $list = MailingList::factory()->create();

    MailbatServer::actingAs(userWithPermissions(Permission::CampaignsCreate))
        ->tool(CreateCampaignDraftTool::class, [
            'name' => 'Spring sale',
            'type' => 'broadcast',
            'lists' => [$list->uuid],
            'emails' => [
                ['subject' => 'Sale starts', 'body' => 'Hello {{ first_name }}'],
                ['subject' => 'Last day', 'body' => 'Hurry', 'delay_value' => 3, 'delay_unit' => 'days'],
            ],
        ])
        ->assertOk()
        ->assertStructuredContentPath('status', CampaignStatus::Draft->value)
        ->assertStructuredContentPath('lists.0.id', $list->uuid)
        ->assertStructuredContentPath('emails.1.subject', 'Last day')
        ->assertStructuredContentPath('emails.1.delay_value', 3);

    expect(Campaign::query()->sole())->name->toBe('Spring sale')->status->toBe(CampaignStatus::Draft);
});
