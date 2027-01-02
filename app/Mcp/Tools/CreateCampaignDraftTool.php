<?php

namespace App\Mcp\Tools;

use App\Actions\CreateCampaignDraft;
use App\Enums\CampaignType;
use App\Enums\DelayUnit;
use App\Enums\EmailFormat;
use App\Enums\Permission;
use App\Http\Resources\V1\CampaignResource;
use App\Mcp\Tools\Concerns\AuthorizesAndPaginates;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Arr;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('create_campaign_draft')]
#[Description('Creates a draft campaign with its mailing lists, optional segment and the emails of its sequence. Nothing is sent: the user reviews and starts the draft in Mailbat. A broadcast sends each email at a fixed time after the start to everyone on the lists; a drip walks every subscriber through the sequence from their own enrolment.')]
#[IsDestructive(false)]
class CreateCampaignDraftTool extends Tool
{
    use AuthorizesAndPaginates;

    public function handle(Request $request, CreateCampaignDraft $createCampaignDraft): ResponseFactory
    {
        $campaign = $createCampaignDraft(Arr::only($request->all(), ['name', 'type', 'lists', 'segment', 'tracks_opens', 'emails']));

        return Response::structured(CampaignResource::make($campaign->load(['mailingLists', 'segment', 'sender', 'emails']))->resolve());
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->description('The name of the campaign, only seen by the users.')->required(),
            'type' => $schema->string()->enum(array_column(CampaignType::cases(), 'value'))->description('broadcast or drip.')->required(),
            'lists' => $schema->array()->items($schema->string()->format('uuid'))->description('The ids of the mailing lists to send to (see list_mailing_lists).'),
            'segment' => $schema->string()->format('uuid')->description('The id of a segment to narrow the lists down to (see list_segments).'),
            'tracks_opens' => $schema->boolean()->description('Track the opens of the emails (default true).'),
            'emails' => $schema->array()->max(CreateCampaignDraft::MAX_EMAILS)->items($schema->object([
                'subject' => $schema->string()->description('The subject line; merge tags such as {{ first_name }} may be used.')->required(),
                'format' => $schema->string()->enum([EmailFormat::Markdown->value, EmailFormat::Html->value, EmailFormat::Text->value])->description('The format of the body (default markdown).'),
                'body' => $schema->string()->description('The content of the email in its format.'),
                'delay_value' => $schema->integer()->min(0)->max(CreateCampaignDraft::MAX_DELAY_VALUE)->description('The wait before this email: after the start (broadcast), or after the previous email (drip). Default 0.'),
                'delay_unit' => $schema->string()->enum(array_column(DelayUnit::cases(), 'value'))->description('The unit of the wait (default days).'),
            ]))->description('The emails of the sequence, in order.'),
        ];
    }

    protected function permission(): Permission
    {
        return Permission::CampaignsCreate;
    }
}
