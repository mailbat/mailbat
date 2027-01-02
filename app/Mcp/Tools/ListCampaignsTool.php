<?php

namespace App\Mcp\Tools;

use App\Enums\CampaignStatus;
use App\Enums\CampaignType;
use App\Enums\Permission;
use App\Http\Resources\V1\CampaignResource;
use App\Mcp\Tools\Concerns\AuthorizesAndPaginates;
use App\Models\Campaign;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list_campaigns')]
#[Description('Lists the campaigns, newest first, with their lists, segment and dates. Filter by status or type.')]
#[IsReadOnly]
class ListCampaignsTool extends Tool
{
    use AuthorizesAndPaginates;

    public function handle(Request $request): ResponseFactory
    {
        $filters = $request->validate([
            'status' => ['sometimes', Rule::enum(CampaignStatus::class)],
            'type' => ['sometimes', Rule::enum(CampaignType::class)],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $campaigns = Campaign::query()
            ->with(['mailingLists', 'segment', 'sender'])
            ->when(isset($filters['status']), fn ($query) => $query->where('status', $filters['status']))
            ->when(isset($filters['type']), fn ($query) => $query->where('type', $filters['type']))
            ->orderByDesc('id')
            ->paginate($filters['per_page'] ?? 20, page: $filters['page'] ?? 1);

        return Response::structured($this->page($campaigns, CampaignResource::class));
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'status' => $schema->string()->enum(array_column(CampaignStatus::cases(), 'value'))->description('The status of the campaign.'),
            'type' => $schema->string()->enum(array_column(CampaignType::cases(), 'value'))->description('The type of the campaign.'),
            'page' => $schema->integer()->min(1)->description('The page of results, from 1.'),
            'per_page' => $schema->integer()->min(1)->max(100)->description('Campaigns per page (default 20).'),
        ];
    }

    protected function permission(): Permission
    {
        return Permission::CampaignsView;
    }
}
