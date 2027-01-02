<?php

namespace App\Mcp\Tools;

use App\Enums\Permission;
use App\Enums\SubscriberStatus;
use App\Http\Resources\V1\SubscriberResource;
use App\Mcp\Tools\Concerns\AuthorizesAndPaginates;
use App\Models\Subscriber;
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

#[Name('list_subscribers')]
#[Description('Searches the subscribers, newest first, with their lists. Filter by exact email, a search in the email and name, status or list.')]
#[IsReadOnly]
class ListSubscribersTool extends Tool
{
    use AuthorizesAndPaginates;

    public function handle(Request $request): ResponseFactory
    {
        $filters = $request->validate([
            'email' => ['sometimes', 'string', 'max:255'],
            'search' => ['sometimes', 'string', 'max:255'],
            'status' => ['sometimes', Rule::enum(SubscriberStatus::class)],
            'list' => ['sometimes', 'uuid'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $subscribers = Subscriber::query()
            ->with('mailingLists')
            ->when(isset($filters['email']), fn ($query) => $query->where('email', mb_strtolower(trim($filters['email']))))
            ->when(isset($filters['search']), fn ($query) => $query->search($filters['search']))
            ->when(isset($filters['status']), fn ($query) => $query->where('status', $filters['status']))
            ->when(isset($filters['list']), fn ($query) => $query->whereHas('mailingLists', fn ($lists) => $lists->where('mailing_lists.uuid', $filters['list'])))
            ->orderByDesc('id')
            ->paginate($filters['per_page'] ?? 20, page: $filters['page'] ?? 1);

        return Response::structured($this->page($subscribers, SubscriberResource::class));
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'email' => $schema->string()->description('The exact email address.'),
            'search' => $schema->string()->description('Part of the email address or the name.'),
            'status' => $schema->string()->enum(array_column(SubscriberStatus::cases(), 'value'))->description('The status of the subscriber.'),
            'list' => $schema->string()->format('uuid')->description('The id of a mailing list (see list_mailing_lists).'),
            'page' => $schema->integer()->min(1)->description('The page of results, from 1.'),
            'per_page' => $schema->integer()->min(1)->max(100)->description('Subscribers per page (default 20).'),
        ];
    }

    protected function permission(): Permission
    {
        return Permission::SubscribersView;
    }
}
