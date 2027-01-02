<?php

namespace App\Mcp\Tools;

use App\Actions\StartCampaign;
use App\Enums\CampaignStatus;
use App\Enums\Permission;
use App\Http\Resources\V1\CampaignResource;
use App\Mcp\Tools\Concerns\AuthorizesAndPaginates;
use App\Models\Campaign;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Arr;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('start_campaign')]
#[Description('Starts a draft campaign now, or schedules a broadcast to start by itself at a later time. This sends real emails to every subscriber on its lists and cannot be undone: always show the user the campaign (name, lists, emails) and get their explicit confirmation first.')]
#[IsDestructive]
class StartCampaignTool extends Tool
{
    use AuthorizesAndPaginates;

    public function handle(Request $request, StartCampaign $startCampaign): Response|ResponseFactory
    {
        $validated = $request->validate(['id' => ['required', 'uuid']]);

        $campaign = Campaign::query()->where('uuid', $validated['id'])->first();

        if (is_null($campaign)) {
            return Response::error(__('mcp.errors.not_found', ['id' => $validated['id']]));
        }

        if ($campaign->status !== CampaignStatus::Draft) {
            return Response::error(__('api.campaigns.not_draft'));
        }

        $enrolledCount = $startCampaign($campaign, Arr::only($request->all(), ['scheduled_at']));

        return Response::structured([
            'campaign' => CampaignResource::make($campaign->load(['mailingLists', 'segment', 'sender']))->resolve(),
            'subscribers_count' => $enrolledCount,
        ]);
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->string()->format('uuid')->description('The id of the draft campaign (see list_campaigns).')->required(),
            'scheduled_at' => $schema->string()->format('date-time')->description('Start a broadcast by itself at this time (ISO 8601, with the timezone), at least a minute from now. Leave out to start now.'),
        ];
    }

    protected function permission(): Permission
    {
        return Permission::CampaignsSend;
    }
}
