<?php

namespace App\Mcp\Tools;

use App\Enums\CampaignStatus;
use App\Enums\Permission;
use App\Http\Resources\V1\CampaignResource;
use App\Mcp\Tools\Concerns\AuthorizesAndPaginates;
use App\Models\Campaign;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('resume_campaign')]
#[Description('Resumes a paused campaign: the emails that are due go out again. Ask the user before resuming.')]
#[IsDestructive]
class ResumeCampaignTool extends Tool
{
    use AuthorizesAndPaginates;

    public function handle(Request $request): Response|ResponseFactory
    {
        $validated = $request->validate(['id' => ['required', 'uuid']]);

        $campaign = Campaign::query()->where('uuid', $validated['id'])->first();

        if (is_null($campaign)) {
            return Response::error(__('mcp.errors.not_found', ['id' => $validated['id']]));
        }

        if ($campaign->status !== CampaignStatus::Paused) {
            return Response::error(__('api.campaigns.not_paused'));
        }

        $campaign->resume();

        return Response::structured(CampaignResource::make($campaign->load(['mailingLists', 'segment', 'sender']))->resolve());
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->string()->format('uuid')->description('The id of the campaign (see list_campaigns).')->required(),
        ];
    }

    protected function permission(): Permission
    {
        return Permission::CampaignsSend;
    }
}
