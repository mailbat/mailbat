<?php

namespace App\Mcp\Tools;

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
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get_campaign')]
#[Description('Shows one campaign with its lists, segment, sender and the emails of its sequence (subject and delay, without the content).')]
#[IsReadOnly]
class GetCampaignTool extends Tool
{
    use AuthorizesAndPaginates;

    public function handle(Request $request): Response|ResponseFactory
    {
        $validated = $request->validate(['id' => ['required', 'uuid']]);

        $campaign = Campaign::query()->with(['mailingLists', 'segment', 'sender', 'emails'])->where('uuid', $validated['id'])->first();

        if (is_null($campaign)) {
            return Response::error(__('mcp.errors.not_found', ['id' => $validated['id']]));
        }

        return Response::structured(CampaignResource::make($campaign)->resolve());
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
        return Permission::CampaignsView;
    }
}
