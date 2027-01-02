<?php

namespace App\Mcp\Tools;

use App\Enums\Permission;
use App\Http\Resources\V1\SegmentResource;
use App\Mcp\Tools\Concerns\AuthorizesAndPaginates;
use App\Models\Segment;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list_segments')]
#[Description('Lists the segments (saved subscriber filters a campaign can be sent to) by name.')]
#[IsReadOnly]
class ListSegmentsTool extends Tool
{
    use AuthorizesAndPaginates;

    public function handle(Request $request): ResponseFactory
    {
        $filters = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $segments = Segment::query()->orderBy('name')->orderBy('id')->paginate($filters['per_page'] ?? 50, page: $filters['page'] ?? 1);

        return Response::structured($this->page($segments, SegmentResource::class));
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'page' => $schema->integer()->min(1)->description('The page of results, from 1.'),
            'per_page' => $schema->integer()->min(1)->max(100)->description('Segments per page (default 50).'),
        ];
    }

    protected function permission(): Permission
    {
        return Permission::SegmentsView;
    }
}
