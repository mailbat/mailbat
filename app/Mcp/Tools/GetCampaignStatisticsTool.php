<?php

namespace App\Mcp\Tools;

use App\Actions\ReportCampaignStatistics;
use App\Enums\Permission;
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

#[Name('get_campaign_statistics')]
#[Description('The statistics of a campaign: recipients, sent, opened and clicked emails and their rates (percentages, without the opens and clicks of machines), complaints and bounces, unsubscriptions and their reasons, the most clicked links, each email of the sequence, and the opens and clicks in each of the first 48 hours.')]
#[IsReadOnly]
class GetCampaignStatisticsTool extends Tool
{
    use AuthorizesAndPaginates;

    public function handle(Request $request, ReportCampaignStatistics $statistics): Response|ResponseFactory
    {
        $validated = $request->validate(['id' => ['required', 'uuid']]);

        $campaign = Campaign::query()->where('uuid', $validated['id'])->first();

        if (is_null($campaign)) {
            return Response::error(__('mcp.errors.not_found', ['id' => $validated['id']]));
        }

        return Response::structured($statistics($campaign));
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
