<?php

namespace App\Mcp\Tools;

use App\Enums\Permission;
use App\Mcp\Tools\Concerns\AuthorizesAndPaginates;
use App\Models\Subscriber;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('delete_subscriber')]
#[Description('Deletes a subscriber with all their data, memberships, consent records and statistics. It cannot be undone: get the explicit confirmation of the user first. To stop emailing someone, unsubscribe them with update_subscriber instead. The email address must be given too, as a check that the right subscriber is deleted.')]
#[IsDestructive]
class DeleteSubscriberTool extends Tool
{
    use AuthorizesAndPaginates;

    public function handle(Request $request): Response
    {
        $validated = $request->validate(['id' => ['required', 'uuid'], 'email' => ['required', 'string']]);

        $subscriber = Subscriber::query()->where('uuid', $validated['id'])->first();

        if (is_null($subscriber)) {
            return Response::error(__('mcp.errors.not_found', ['id' => $validated['id']]));
        }

        if ($subscriber->email !== mb_strtolower(trim($validated['email']))) {
            return Response::error(__('mcp.errors.email_mismatch'));
        }

        $subscriber->delete();

        return Response::text(__('mcp.subscriber_deleted', ['email' => $subscriber->email]));
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->string()->format('uuid')->description('The id of the subscriber (see list_subscribers).')->required(),
            'email' => $schema->string()->format('email')->description('The email address of the subscriber, as a check.')->required(),
        ];
    }

    protected function permission(): Permission
    {
        return Permission::SubscribersDelete;
    }
}
