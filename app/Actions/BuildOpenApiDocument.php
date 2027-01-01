<?php

namespace App\Actions;

use App\Enums\ApiAbility;
use App\Enums\CampaignStatus;
use App\Enums\CampaignType;
use App\Enums\DelayUnit;
use App\Enums\SubscriberStatus;
use App\Enums\TransactionalMessageStatus;
use App\Enums\UnsubscribeReason;
use App\Http\Controllers\Api\V1\CampaignController;
use App\Http\Controllers\Api\V1\TransactionalMessageController;

/**
 * The machine-readable description of the REST API (OpenAPI 3.1), served at /api/v1/openapi.json, so tools such as
 * Zapier, Make, n8n or Postman can import the endpoints. The ability an endpoint needs is in its description and in
 * its "x-mailbat-ability" field. Every route of the API must be described here: a test checks it.
 */
class BuildOpenApiDocument
{
    /**
     * @return array<string, mixed>
     */
    public function __invoke(): array
    {
        return [
            'openapi' => '3.1.0',
            'info' => [
                'title' => 'Mailbat API',
                'version' => '1.0.0',
                'description' => 'The REST API of Mailbat. Every call needs an API token with the ability of the endpoint, made under Integrations → API tokens: `Authorization: Bearer <token>`. Resources are addressed by their id (a UUID). At most 120 calls a minute per token.',
            ],
            'servers' => [['url' => url('/api/v1')]],
            'security' => [['bearerToken' => []]],
            'tags' => [
                ['name' => 'Lists'],
                ['name' => 'Subscribers'],
                ['name' => 'Campaigns'],
                ['name' => 'Segments'],
                ['name' => 'Transactional emails'],
            ],
            'paths' => $this->paths(),
            'components' => [
                'securitySchemes' => [
                    'bearerToken' => ['type' => 'http', 'scheme' => 'bearer', 'description' => 'An API token of Mailbat (mb_…).'],
                ],
                'parameters' => $this->parameters(),
                'responses' => $this->responses(),
                'schemas' => $this->schemas(),
            ],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function paths(): array
    {
        $id = ['$ref' => '#/components/parameters/Id'];
        $perPage = ['$ref' => '#/components/parameters/PerPage'];
        $page = ['$ref' => '#/components/parameters/Page'];

        return [
            '/lists' => [
                'get' => $this->operation('listLists', 'Lists', 'List the mailing lists', ApiAbility::ListsRead, 'The mailing lists by name, with their number of subscribers. Archived lists only with `archived=1`.',
                    parameters: [$perPage, $page, $this->query('archived', ['type' => 'boolean'], 'Include the archived lists.')],
                    responses: ['200' => $this->paginated('MailingList')]),
            ],
            '/subscribers' => [
                'get' => $this->operation('listSubscribers', 'Subscribers', 'List subscribers', ApiAbility::SubscribersRead, 'Subscribers, newest first.',
                    parameters: [
                        $this->query('email', ['type' => 'string', 'format' => 'email'], 'An exact address (case does not matter).'),
                        $this->query('search', ['type' => 'string'], 'Part of the address or the name.'),
                        $this->query('status', ['type' => 'string', 'enum' => $this->values(SubscriberStatus::class)]),
                        $this->query('list', ['type' => 'string', 'format' => 'uuid'], 'Only the subscribers of this list.'),
                        $perPage,
                        $page,
                    ],
                    responses: ['200' => $this->paginated('Subscriber')]),
                'post' => $this->operation('createSubscriber', 'Subscribers', 'Create a subscriber or put them on lists', ApiAbility::SubscribersWrite, 'Returns 201 for a new subscriber and 200 for a known one, so the call can be repeated safely. A known subscriber\'s name and attributes are only filled in where they were empty; an unsubscribed or bounced address keeps its status. If a list requires double opt-in, a new subscriber starts as unconfirmed and gets the confirmation email. A blocked address is refused.',
                    body: ['type' => 'object', 'required' => ['email'], 'properties' => [
                        'email' => ['type' => 'string', 'format' => 'email', 'maxLength' => 255],
                        'first_name' => ['type' => ['string', 'null'], 'maxLength' => 255],
                        'last_name' => ['type' => ['string', 'null'], 'maxLength' => 255],
                        'attributes' => ['$ref' => '#/components/schemas/Attributes'],
                        'lists' => ['type' => 'array', 'maxItems' => 50, 'items' => ['type' => 'string', 'format' => 'uuid']],
                    ]],
                    responses: ['200' => $this->item('Subscriber', 'A known subscriber.'), '201' => $this->item('Subscriber', 'A new subscriber.')]),
            ],
            '/subscribers/{id}' => [
                'parameters' => [$id],
                'get' => $this->operation('getSubscriber', 'Subscribers', 'Get a subscriber', ApiAbility::SubscribersRead, 'One subscriber with their lists.',
                    responses: ['200' => $this->item('Subscriber')]),
                'patch' => $this->operation('updateSubscriber', 'Subscribers', 'Update a subscriber', ApiAbility::SubscribersWrite, 'The attributes given are merged into the existing ones; a null value removes a key. The status can only be changed to `unsubscribed`.',
                    body: ['type' => 'object', 'properties' => [
                        'first_name' => ['type' => ['string', 'null'], 'maxLength' => 255],
                        'last_name' => ['type' => ['string', 'null'], 'maxLength' => 255],
                        'attributes' => ['$ref' => '#/components/schemas/Attributes'],
                        'status' => ['type' => 'string', 'enum' => [SubscriberStatus::Unsubscribed->value]],
                    ]],
                    responses: ['200' => $this->item('Subscriber')]),
                'delete' => $this->operation('deleteSubscriber', 'Subscribers', 'Delete a subscriber', ApiAbility::SubscribersDelete,
                    responses: ['204' => ['description' => 'Deleted.']]),
            ],
            '/subscribers/{id}/lists/{listId}' => [
                'parameters' => [$id, ['name' => 'listId', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string', 'format' => 'uuid']]],
                'put' => $this->operation('addSubscriberToList', 'Subscribers', 'Add a subscriber to a list', ApiAbility::SubscribersWrite, 'An archived list is refused. A subscriber still waiting to confirm the list gets the confirmation email again.',
                    responses: ['200' => $this->item('Subscriber')]),
                'delete' => $this->operation('removeSubscriberFromList', 'Subscribers', 'Remove a subscriber from a list', ApiAbility::SubscribersWrite,
                    responses: ['204' => ['description' => 'Removed.']]),
            ],
            '/campaigns' => [
                'get' => $this->operation('listCampaigns', 'Campaigns', 'List campaigns', ApiAbility::CampaignsRead, 'Campaigns, newest first.',
                    parameters: [
                        $this->query('status', ['type' => 'string', 'enum' => $this->values(CampaignStatus::class)]),
                        $this->query('type', ['type' => 'string', 'enum' => $this->values(CampaignType::class)]),
                        $perPage,
                        $page,
                    ],
                    responses: ['200' => $this->paginated('Campaign')]),
                'post' => $this->operation('createCampaign', 'Campaigns', 'Create a draft campaign', ApiAbility::CampaignsWrite, 'Creates a draft with its emails, in their order. An email is written in the call or taken from a template; a drag and drop email can only come from a template. A body given with a template replaces its content and keeps its layout.',
                    body: ['type' => 'object', 'required' => ['name', 'type'], 'properties' => [
                        'name' => ['type' => 'string', 'maxLength' => 255],
                        'type' => ['type' => 'string', 'enum' => $this->values(CampaignType::class)],
                        'lists' => ['type' => 'array', 'maxItems' => 50, 'items' => ['type' => 'string', 'format' => 'uuid']],
                        'segment' => ['type' => ['string', 'null'], 'format' => 'uuid'],
                        'sender' => ['type' => ['string', 'null'], 'format' => 'uuid'],
                        'rotates_senders' => ['type' => 'boolean', 'default' => false],
                        'tracks_opens' => ['type' => 'boolean', 'default' => true],
                        'emails' => ['type' => 'array', 'maxItems' => CampaignController::MAX_EMAILS, 'items' => ['type' => 'object', 'properties' => [
                            'template' => ['type' => ['string', 'null'], 'format' => 'uuid'],
                            'subject' => ['type' => ['string', 'null'], 'maxLength' => 255, 'description' => 'Required unless the template has a subject.'],
                            'format' => ['type' => ['string', 'null'], 'enum' => ['markdown', 'html', 'text', null], 'default' => 'markdown'],
                            'body' => ['type' => ['string', 'null']],
                            'delay_value' => ['type' => 'integer', 'minimum' => 0, 'maximum' => CampaignController::MAX_DELAY_VALUE, 'default' => 0],
                            'delay_unit' => ['type' => 'string', 'enum' => $this->values(DelayUnit::class), 'default' => DelayUnit::Days->value],
                        ]]],
                    ]],
                    responses: ['201' => $this->item('Campaign')]),
            ],
            '/campaigns/{id}' => [
                'parameters' => [$id],
                'get' => $this->operation('getCampaign', 'Campaigns', 'Get a campaign', ApiAbility::CampaignsRead, 'One campaign with its lists, segment, sender and emails.',
                    responses: ['200' => $this->item('Campaign')]),
            ],
            '/campaigns/{id}/start' => [
                'parameters' => [$id],
                'post' => $this->operation('startCampaign', 'Campaigns', 'Start or schedule a campaign', ApiAbility::CampaignsSend, 'Starts a draft that has lists and emails with content, or schedules a broadcast with `scheduled_at` (at least a minute ahead). 422 when the campaign is not ready, 409 when it is no longer a draft.',
                    body: ['type' => 'object', 'properties' => ['scheduled_at' => ['type' => ['string', 'null'], 'format' => 'date-time']]],
                    responses: ['200' => ['description' => 'Started or scheduled. `meta.subscribers_count` is the number of subscribers enrolled at the start.', 'content' => ['application/json' => ['schema' => [
                        'type' => 'object',
                        'properties' => [
                            'data' => ['$ref' => '#/components/schemas/Campaign'],
                            'meta' => ['type' => 'object', 'properties' => ['subscribers_count' => ['type' => 'integer']]],
                        ],
                    ]]]], '409' => ['$ref' => '#/components/responses/Conflict']],
                    requiredBody: false),
            ],
            '/campaigns/{id}/pause' => [
                'parameters' => [$id],
                'post' => $this->operation('pauseCampaign', 'Campaigns', 'Pause a running campaign', ApiAbility::CampaignsSend,
                    responses: ['200' => $this->item('Campaign'), '409' => ['$ref' => '#/components/responses/Conflict']]),
            ],
            '/campaigns/{id}/resume' => [
                'parameters' => [$id],
                'post' => $this->operation('resumeCampaign', 'Campaigns', 'Resume a paused campaign', ApiAbility::CampaignsSend,
                    responses: ['200' => $this->item('Campaign'), '409' => ['$ref' => '#/components/responses/Conflict']]),
            ],
            '/campaigns/{id}/stop' => [
                'parameters' => [$id],
                'post' => $this->operation('stopCampaign', 'Campaigns', 'Stop a running or paused campaign', ApiAbility::CampaignsSend, 'Nothing more is sent: the recipients still on their way are stopped.',
                    responses: ['200' => $this->item('Campaign'), '409' => ['$ref' => '#/components/responses/Conflict']]),
            ],
            '/campaigns/{id}/stats' => [
                'parameters' => [$id],
                'get' => $this->operation('getCampaignStats', 'Campaigns', 'Get the statistics of a campaign', ApiAbility::StatsRead, 'The figures of the statistics page. Rates are percentages of the sent emails; machine opens and clicks are left out.',
                    responses: ['200' => $this->item('CampaignStats')]),
            ],
            '/segments' => [
                'get' => $this->operation('listSegments', 'Segments', 'List segments', ApiAbility::CampaignsRead, 'Segments by name, to use for a campaign.',
                    parameters: [$perPage, $page],
                    responses: ['200' => $this->paginated('Segment')]),
            ],
            '/tx' => [
                'post' => $this->operation('sendTransactionalEmail', 'Transactional emails', 'Send a transactional email', ApiAbility::TransactionalSend, 'Sends a template of the library to one address, with the data of the call as merge tags (nested objects as dotted tags, e.g. `{{ order.number }}`). The email is sent from the queue: the call answers 202 at once. A blocked address is refused.',
                    body: ['type' => 'object', 'required' => ['template', 'to'], 'properties' => [
                        'template' => ['type' => 'string', 'format' => 'uuid'],
                        'to' => ['type' => 'string', 'format' => 'email', 'maxLength' => 255],
                        'subject' => ['type' => ['string', 'null'], 'maxLength' => 255, 'description' => 'Instead of the template\'s subject; required when the template has none.'],
                        'data' => ['type' => 'object', 'additionalProperties' => true, 'maxProperties' => TransactionalMessageController::MAX_DATA_VALUES],
                        'sender' => ['type' => ['string', 'null'], 'format' => 'uuid', 'description' => 'An active sender.'],
                        'attachments' => ['type' => 'array', 'maxItems' => TransactionalMessageController::MAX_ATTACHMENTS, 'description' => 'At most '.(TransactionalMessageController::MAX_ATTACHMENT_BYTES / 1024 / 1024).' MB together.', 'items' => [
                            'type' => 'object',
                            'required' => ['filename', 'content'],
                            'properties' => [
                                'filename' => ['type' => 'string', 'maxLength' => 255],
                                'content' => ['type' => 'string', 'contentEncoding' => 'base64'],
                                'content_type' => ['type' => ['string', 'null'], 'description' => 'Guessed from the file name when left out.'],
                            ],
                        ]],
                    ]],
                    responses: ['202' => $this->item('TransactionalMessage', 'Accepted; sent from the queue.')]),
            ],
            '/tx/{id}' => [
                'parameters' => [$id],
                'get' => $this->operation('getTransactionalEmail', 'Transactional emails', 'Get a transactional email', ApiAbility::TransactionalSend, 'Whether the email went out. Only the token that sent it can look it up.',
                    responses: ['200' => $this->item('TransactionalMessage')]),
            ],
        ];
    }

    /**
     * An operation with the ability it needs, and the error answers every call can get.
     *
     * @param  list<array<string, mixed>>  $parameters
     * @param  array<string, mixed>|null  $body
     * @param  array<int, array<string, mixed>>  $responses  by status code
     * @return array<string, mixed>
     */
    private function operation(string $operationId, string $tag, string $summary, ApiAbility $ability, string $description = '', array $parameters = [], ?array $body = null, array $responses = [], bool $requiredBody = true): array
    {
        $operation = [
            'operationId' => $operationId,
            'tags' => [$tag],
            'summary' => $summary,
            'description' => trim($description.' Needs the `'.$ability->value.'` ability.'),
            'x-mailbat-ability' => $ability->value,
        ];

        if ($parameters !== []) {
            $operation['parameters'] = $parameters;
        }

        if (! is_null($body)) {
            $operation['requestBody'] = ['required' => $requiredBody, 'content' => ['application/json' => ['schema' => $body]]];
        }

        // A union, not a spread: the status codes are integer keys, which a spread would renumber.
        $operation['responses'] = $responses + [
            401 => ['$ref' => '#/components/responses/Unauthorized'],
            403 => ['$ref' => '#/components/responses/Forbidden'],
            404 => ['$ref' => '#/components/responses/NotFound'],
            422 => ['$ref' => '#/components/responses/ValidationError'],
            429 => ['$ref' => '#/components/responses/TooManyRequests'],
        ];
        ksort($operation['responses']);

        return $operation;
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private function query(string $name, array $schema, ?string $description = null): array
    {
        return array_filter(['name' => $name, 'in' => 'query', 'required' => false, 'schema' => $schema, 'description' => $description]);
    }

    /**
     * @return array<string, mixed>
     */
    private function item(string $schema, string $description = 'OK.'): array
    {
        return ['description' => $description, 'content' => ['application/json' => ['schema' => [
            'type' => 'object',
            'properties' => ['data' => ['$ref' => '#/components/schemas/'.$schema]],
        ]]]];
    }

    /**
     * @return array<string, mixed>
     */
    private function paginated(string $schema): array
    {
        return ['description' => 'A page of the results.', 'content' => ['application/json' => ['schema' => [
            'type' => 'object',
            'properties' => [
                'data' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/'.$schema]],
                'links' => ['$ref' => '#/components/schemas/PaginationLinks'],
                'meta' => ['$ref' => '#/components/schemas/PaginationMeta'],
            ],
        ]]]];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function parameters(): array
    {
        return [
            'Id' => ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string', 'format' => 'uuid']],
            'PerPage' => ['name' => 'per_page', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 50]],
            'Page' => ['name' => 'page', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'integer', 'minimum' => 1, 'default' => 1]],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function responses(): array
    {
        $error = fn (string $description, string $schema = 'Error'): array => ['description' => $description, 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/'.$schema]]]];

        return [
            'Unauthorized' => $error('The token is missing, wrong or expired.'),
            'Forbidden' => $error('The token lacks the ability of the endpoint.'),
            'NotFound' => $error('Not found.'),
            'Conflict' => $error('The campaign is not in a status that allows the call.'),
            'ValidationError' => $error('The data is invalid; `errors` has the messages by field.', 'ValidationError'),
            'TooManyRequests' => $error('Too many calls: at most 120 a minute per token.'),
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function schemas(): array
    {
        $dateTime = ['type' => 'string', 'format' => 'date-time'];
        $nullableDateTime = ['type' => ['string', 'null'], 'format' => 'date-time'];
        $uuid = ['type' => 'string', 'format' => 'uuid'];
        $count = ['type' => 'integer', 'minimum' => 0];
        $rate = ['type' => 'number', 'description' => 'Percent.'];
        $level = ['type' => 'string', 'enum' => ['ok', 'warning', 'danger']];

        return [
            'Error' => ['type' => 'object', 'properties' => ['message' => ['type' => 'string']]],
            'ValidationError' => ['type' => 'object', 'properties' => [
                'message' => ['type' => 'string'],
                'errors' => ['type' => 'object', 'additionalProperties' => ['type' => 'array', 'items' => ['type' => 'string']]],
            ]],
            'PaginationLinks' => ['type' => 'object', 'properties' => [
                'first' => ['type' => ['string', 'null']],
                'last' => ['type' => ['string', 'null']],
                'prev' => ['type' => ['string', 'null']],
                'next' => ['type' => ['string', 'null']],
            ]],
            'PaginationMeta' => ['type' => 'object', 'properties' => [
                'current_page' => ['type' => 'integer'],
                'from' => ['type' => ['integer', 'null']],
                'last_page' => ['type' => 'integer'],
                'per_page' => ['type' => 'integer'],
                'to' => ['type' => ['integer', 'null']],
                'total' => ['type' => 'integer'],
            ]],
            'Attributes' => ['type' => 'object', 'description' => 'Custom data: at most 50 keys of letters, digits, spaces, _ and - (up to 64 characters), scalar values up to 1000 characters.', 'additionalProperties' => ['type' => ['string', 'number', 'boolean', 'null']]],
            'MailingList' => ['type' => 'object', 'properties' => [
                'id' => $uuid,
                'name' => ['type' => 'string'],
                'description' => ['type' => ['string', 'null']],
                'requires_double_opt_in' => ['type' => 'boolean'],
                'is_archived' => ['type' => 'boolean'],
                'subscribers_count' => ['type' => 'integer', 'description' => 'Only in the list of lists.'],
                'created_at' => $nullableDateTime,
            ]],
            'Subscriber' => ['type' => 'object', 'properties' => [
                'id' => $uuid,
                'email' => ['type' => 'string', 'format' => 'email'],
                'first_name' => ['type' => ['string', 'null']],
                'last_name' => ['type' => ['string', 'null']],
                'status' => ['type' => 'string', 'enum' => $this->values(SubscriberStatus::class)],
                'attributes' => ['$ref' => '#/components/schemas/Attributes'],
                'lists' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/MailingList']],
                'created_at' => $nullableDateTime,
                'updated_at' => $nullableDateTime,
            ]],
            'Campaign' => ['type' => 'object', 'properties' => [
                'id' => $uuid,
                'name' => ['type' => 'string'],
                'type' => ['type' => 'string', 'enum' => $this->values(CampaignType::class)],
                'status' => ['type' => 'string', 'enum' => $this->values(CampaignStatus::class)],
                'lists' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['id' => $uuid, 'name' => ['type' => 'string']]]],
                'segment' => ['type' => ['object', 'null'], 'properties' => ['id' => $uuid, 'name' => ['type' => 'string']]],
                'sender' => ['type' => ['string', 'null'], 'format' => 'uuid'],
                'rotates_senders' => ['type' => 'boolean'],
                'tracks_opens' => ['type' => 'boolean'],
                'emails' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                    'position' => ['type' => 'integer'],
                    'subject' => ['type' => 'string'],
                    'format' => ['type' => 'string', 'enum' => ['markdown', 'html', 'text', 'blocks']],
                    'delay_value' => ['type' => 'integer'],
                    'delay_unit' => ['type' => 'string', 'enum' => $this->values(DelayUnit::class)],
                ]]],
                'scheduled_at' => $nullableDateTime,
                'started_at' => $nullableDateTime,
                'paused_at' => $nullableDateTime,
                'completed_at' => $nullableDateTime,
                'stopped_at' => $nullableDateTime,
                'created_at' => $nullableDateTime,
                'updated_at' => $nullableDateTime,
            ]],
            'CampaignStats' => ['type' => 'object', 'properties' => [
                'campaign' => $uuid,
                'recipients' => ['type' => 'object', 'properties' => ['total' => $count, 'active' => $count, 'completed' => $count, 'cancelled' => $count, 'stopped' => $count]],
                'deliveries' => ['type' => 'object', 'properties' => ['sent' => $count, 'failed' => $count, 'opened' => $count, 'clicked' => $count, 'open_rate' => $rate, 'click_rate' => $rate]],
                'machine_traffic' => ['type' => 'object', 'description' => 'The opens and clicks of link scanners and Apple Mail Privacy Protection, left out of the figures.', 'properties' => ['opens' => $count, 'clicks' => $count]],
                'deliverability' => ['type' => 'object', 'properties' => [
                    'complaints' => $count,
                    'hard_bounces' => $count,
                    'soft_bounces' => $count,
                    'complaint_rate' => $rate,
                    'bounce_rate' => $rate,
                    'complaint_level' => $level,
                    'bounce_level' => $level,
                ]],
                'unsubscriptions' => ['type' => 'object', 'properties' => [
                    'total' => $count,
                    'reasons' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                        'reason' => ['type' => ['string', 'null'], 'enum' => [...$this->values(UnsubscribeReason::class), null]],
                        'count' => $count,
                    ]]],
                ]],
                'top_links' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['url' => ['type' => 'string'], 'clicks' => $count, 'recipients' => $count]]],
                'emails' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                    'position' => ['type' => ['integer', 'null'], 'description' => 'Null for the deliveries of deleted emails.'],
                    'subject' => ['type' => 'string'],
                    'waiting' => $count,
                    'sent' => $count,
                    'opened' => $count,
                    'clicked' => $count,
                    'failed' => $count,
                    'unsubscribed' => $count,
                    'bounced' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Hard and soft bounces.'],
                    'complained' => $count,
                ]]],
                'hourly' => ['type' => 'object', 'description' => 'The first openings and the clicks of people in each of the first '.SummarizeCampaign::HOURLY_HOURS.' hours after each email was sent, and the number after that.', 'properties' => [
                    'opens' => ['type' => 'array', 'items' => $count, 'minItems' => SummarizeCampaign::HOURLY_HOURS, 'maxItems' => SummarizeCampaign::HOURLY_HOURS],
                    'clicks' => ['type' => 'array', 'items' => $count, 'minItems' => SummarizeCampaign::HOURLY_HOURS, 'maxItems' => SummarizeCampaign::HOURLY_HOURS],
                    'later_opens' => $count,
                    'later_clicks' => $count,
                ]],
            ]],
            'Segment' => ['type' => 'object', 'properties' => [
                'id' => $uuid,
                'name' => ['type' => 'string'],
                'created_at' => $nullableDateTime,
                'updated_at' => $nullableDateTime,
            ]],
            'TransactionalMessage' => ['type' => 'object', 'properties' => [
                'id' => $uuid,
                'template' => ['type' => ['string', 'null'], 'format' => 'uuid'],
                'to' => ['type' => 'string', 'format' => 'email'],
                'status' => ['type' => 'string', 'enum' => $this->values(TransactionalMessageStatus::class)],
                'error' => ['type' => ['string', 'null']],
                'sent_at' => $nullableDateTime,
                'created_at' => $dateTime,
            ]],
        ];
    }

    /**
     * @param  class-string<\BackedEnum>  $enum
     * @return list<string>
     */
    private function values(string $enum): array
    {
        return array_map(fn (\BackedEnum $case): string => (string) $case->value, $enum::cases());
    }
}
