<?php

namespace App\Mcp\Tools;

use App\Enums\Permission;
use App\Http\Resources\V1\SubscriberResource;
use App\Mcp\Tools\Concerns\AuthorizesAndPaginates;
use App\Models\Subscriber;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get_subscriber')]
#[Description('Shows one subscriber with their custom fields and lists.')]
#[IsReadOnly]
class GetSubscriberTool extends Tool
{
    use AuthorizesAndPaginates;

    public function handle(Request $request): Response|ResponseFactory
    {
        $validated = $request->validate(['id' => ['required', 'uuid']]);

        $subscriber = Subscriber::query()->with('mailingLists')->where('uuid', $validated['id'])->first();

        if (is_null($subscriber)) {
            return Response::error(__('mcp.errors.not_found', ['id' => $validated['id']]));
        }

        return Response::structured(SubscriberResource::make($subscriber)->resolve());
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->string()->format('uuid')->description('The id of the subscriber (see list_subscribers).')->required(),
        ];
    }

    protected function permission(): Permission
    {
        return Permission::SubscribersView;
    }
}
