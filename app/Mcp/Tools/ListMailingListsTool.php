<?php

namespace App\Mcp\Tools;

use App\Enums\Permission;
use App\Http\Resources\V1\MailingListResource;
use App\Mcp\Tools\Concerns\AuthorizesAndPaginates;
use App\Models\MailingList;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list_mailing_lists')]
#[Description('Lists the mailing lists by name, with their number of subscribers. Archived lists are left out unless asked for.')]
#[IsReadOnly]
class ListMailingListsTool extends Tool
{
    use AuthorizesAndPaginates;

    public function handle(Request $request): ResponseFactory
    {
        $filters = $request->validate([
            'archived' => ['sometimes', 'boolean'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $lists = MailingList::query()
            ->withCount('subscribers')
            ->when(! ($filters['archived'] ?? false), fn ($query) => $query->where('is_archived', false))
            ->orderBy('name')
            ->orderBy('id')
            ->paginate($filters['per_page'] ?? 50, page: $filters['page'] ?? 1);

        return Response::structured($this->page($lists, MailingListResource::class));
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'archived' => $schema->boolean()->description('Include the archived lists too.'),
            'page' => $schema->integer()->min(1)->description('The page of results, from 1.'),
            'per_page' => $schema->integer()->min(1)->max(100)->description('Lists per page (default 50).'),
        ];
    }

    protected function permission(): Permission
    {
        return Permission::ListsView;
    }
}
