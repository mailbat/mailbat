<?php

namespace App\Mcp\Tools;

use App\Actions\SaveSubscriber;
use App\Enums\Permission;
use App\Http\Resources\V1\SubscriberResource;
use App\Mcp\Tools\Concerns\AuthorizesAndPaginates;
use App\Mcp\Tools\Concerns\RecordsConsent;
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

#[Name('add_subscriber_to_list')]
#[Description('Puts an existing subscriber on a mailing list that is not archived. Only do it if they agreed to receive emails from that list.')]
#[IsDestructive(false)]
#[IsIdempotent]
class AddSubscriberToListTool extends Tool
{
    use AuthorizesAndPaginates, RecordsConsent;

    public function handle(Request $request, SaveSubscriber $saveSubscriber): Response|ResponseFactory
    {
        $validated = $request->validate(['id' => ['required', 'uuid'], 'list' => ['required', 'uuid']]);

        $subscriber = Subscriber::query()->where('uuid', $validated['id'])->first();
        $list = MailingList::query()->where('uuid', $validated['list'])->first();

        if (is_null($subscriber) || is_null($list)) {
            return Response::error(__('mcp.errors.not_found', ['id' => is_null($subscriber) ? $validated['id'] : $validated['list']]));
        }

        $saveSubscriber->addToList($subscriber, $list, $this->membership($request));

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
