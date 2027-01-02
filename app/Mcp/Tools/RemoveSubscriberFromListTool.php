<?php

namespace App\Mcp\Tools;

use App\Enums\Permission;
use App\Http\Resources\V1\SubscriberResource;
use App\Mcp\Tools\Concerns\AuthorizesAndPaginates;
use App\Models\MailingList;
use App\Models\Subscriber;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Name('remove_subscriber_from_list')]
#[Description('Takes a subscriber off a mailing list. The record of their consent to the list is deleted with it: putting them back needs their consent again.')]
#[IsDestructive]
#[IsIdempotent]
class RemoveSubscriberFromListTool extends Tool
{
    use AuthorizesAndPaginates;

    public function handle(Request $request): Response|ResponseFactory
    {
        $validated = $request->validate(['id' => ['required', 'uuid'], 'list' => ['required', 'uuid']]);

        $subscriber = Subscriber::query()->where('uuid', $validated['id'])->first();
        $list = MailingList::query()->where('uuid', $validated['list'])->first();

        if (is_null($subscriber) || is_null($list)) {
            return Response::error(__('mcp.errors.not_found', ['id' => is_null($subscriber) ? $validated['id'] : $validated['list']]));
        }

        $subscriber->mailingLists()->detach($list);

        return Response::structured(SubscriberResource::make($subscriber->load('mailingLists'))->resolve());
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->string()->format('uuid')->description('The id of the subscriber (see list_subscribers).')->required(),
            'list' => $schema->string()->format('uuid')->description('The id of the mailing list (see list_mailing_lists).')->required(),
        ];
    }

    protected function permission(): Permission
    {
        return Permission::SubscribersUpdate;
    }
}
