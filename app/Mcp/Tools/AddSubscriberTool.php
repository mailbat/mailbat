<?php

namespace App\Mcp\Tools;

use App\Actions\SaveSubscriber;
use App\Enums\Permission;
use App\Http\Resources\V1\SubscriberResource;
use App\Mcp\Tools\Concerns\AuthorizesAndPaginates;
use App\Mcp\Tools\Concerns\RecordsConsent;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('add_subscriber')]
#[Description('Adds a subscriber and puts them on mailing lists. If the email address is already a subscriber, only their missing details are filled in and they are put on the lists. On a double opt-in list a new subscriber gets a confirmation email first. Only add people who agreed to receive emails from these lists.')]
#[IsDestructive(false)]
class AddSubscriberTool extends Tool
{
    use AuthorizesAndPaginates, RecordsConsent;

    public function handle(Request $request, SaveSubscriber $saveSubscriber): ResponseFactory
    {
        $subscriber = $saveSubscriber->create($request->all(), $this->membership($request));

        return Response::structured(SubscriberResource::make($subscriber->load('mailingLists'))->resolve());
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'email' => $schema->string()->format('email')->description('The email address.')->required(),
            'first_name' => $schema->string()->description('The first name.'),
            'last_name' => $schema->string()->description('The last name.'),
            'attributes' => $schema->object()->description('Custom fields, as key and value pairs (e.g. {"city": "Budapest"}).'),
            'lists' => $schema->array()->items($schema->string()->format('uuid'))->description('The ids of the mailing lists to put the subscriber on (see list_mailing_lists).'),
        ];
    }

    protected function permission(): Permission
    {
        return Permission::SubscribersCreate;
    }
}
