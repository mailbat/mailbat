<?php

namespace App\Mcp\Tools;

use App\Actions\SaveSubscriber;
use App\Enums\Permission;
use App\Enums\SubscriberStatus;
use App\Http\Resources\V1\SubscriberResource;
use App\Mcp\Tools\Concerns\AuthorizesAndPaginates;
use App\Models\Subscriber;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Arr;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;

#[Name('update_subscriber')]
#[Description('Changes the name or the custom fields of a subscriber (the given fields are merged into the existing ones; a null value removes a field), or unsubscribes them from every email.')]
class UpdateSubscriberTool extends Tool
{
    use AuthorizesAndPaginates;

    public function handle(Request $request, SaveSubscriber $saveSubscriber): Response|ResponseFactory
    {
        $validated = $request->validate(['id' => ['required', 'uuid'], 'unsubscribe' => ['sometimes', 'boolean']]);

        $subscriber = Subscriber::query()->where('uuid', $validated['id'])->first();

        if (is_null($subscriber)) {
            return Response::error(__('mcp.errors.not_found', ['id' => $validated['id']]));
        }

        $input = Arr::only($request->all(), ['first_name', 'last_name', 'attributes']);

        if ($validated['unsubscribe'] ?? false) {
            $input['status'] = SubscriberStatus::Unsubscribed->value;
        }

        $saveSubscriber->update($subscriber, $input);

        return Response::structured(SubscriberResource::make($subscriber->load('mailingLists'))->resolve());
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->string()->format('uuid')->description('The id of the subscriber (see list_subscribers).')->required(),
            'first_name' => $schema->string()->description('The new first name; null removes it.'),
            'last_name' => $schema->string()->description('The new last name; null removes it.'),
            'attributes' => $schema->object()->description('Custom fields to set, as key and value pairs; a null value removes the field.'),
            'unsubscribe' => $schema->boolean()->description('Unsubscribe the subscriber: they get no more emails from any list.'),
        ];
    }

    protected function permission(): Permission
    {
        return Permission::SubscribersUpdate;
    }
}
