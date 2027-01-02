<?php

namespace App\Actions;

use App\Enums\CampaignStatus;
use App\Enums\CampaignType;
use App\Enums\DelayUnit;
use App\Enums\EmailFormat;
use App\Models\Campaign;
use App\Models\EmailTemplate;
use App\Models\MailingList;
use App\Models\Segment;
use App\Models\Sender;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Creates a draft campaign with its lists, segment and emails, for the REST API and the MCP server. The input is
 * validated here, and a ValidationException says what is wrong with it. Nothing is sent: the draft is started on the
 * campaign's page or with a separate call.
 */
class CreateCampaignDraft
{
    /**
     * The most emails a campaign can be created with in one call.
     */
    public const int MAX_EMAILS = 50;

    /**
     * The longest wait before an email, as in the sequence editor.
     */
    public const int MAX_DELAY_VALUE = 9999;

    /**
     * @param  array<string, mixed>  $input  name, type, lists, segment, sender (uuids), rotates_senders, tracks_opens, emails
     *
     * @throws ValidationException
     */
    public function __invoke(array $input): Campaign
    {
        $data = Validator::validate($input, [
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', Rule::enum(CampaignType::class)],
            'lists' => ['sometimes', 'array', 'max:50'],
            'lists.*' => ['required', 'uuid', Rule::exists('mailing_lists', 'uuid')->where('is_archived', false)],
            'segment' => ['sometimes', 'nullable', 'uuid', Rule::exists('segments', 'uuid')],
            'sender' => ['sometimes', 'nullable', 'uuid', Rule::exists('senders', 'uuid')],
            'rotates_senders' => ['sometimes', 'boolean'],
            'tracks_opens' => ['sometimes', 'boolean'],
            'emails' => ['sometimes', 'array', 'max:'.self::MAX_EMAILS],
            'emails.*' => ['array:template,subject,format,body,delay_value,delay_unit'],
            'emails.*.template' => ['nullable', 'uuid', Rule::exists('email_templates', 'uuid')],
            'emails.*.subject' => ['nullable', 'string', 'max:255'],
            'emails.*.format' => ['nullable', Rule::in([EmailFormat::Markdown->value, EmailFormat::Html->value, EmailFormat::Text->value])],
            'emails.*.body' => ['nullable', 'string', 'max:1000000'],
            'emails.*.delay_value' => ['sometimes', 'integer', 'min:0', 'max:'.self::MAX_DELAY_VALUE],
            'emails.*.delay_unit' => ['sometimes', Rule::enum(DelayUnit::class)],
        ]);

        $emails = $this->emailsToCreate($data['emails'] ?? []);

        return DB::transaction(function () use ($data, $emails): Campaign {
            $campaign = Campaign::query()->create([
                'name' => trim($data['name']),
                'type' => $data['type'],
                'segment_id' => isset($data['segment']) ? Segment::query()->where('uuid', $data['segment'])->value('id') : null,
                'sender_id' => isset($data['sender']) ? Sender::query()->where('uuid', $data['sender'])->value('id') : null,
                'rotates_senders' => (bool) ($data['rotates_senders'] ?? false),
                'tracks_opens' => (bool) ($data['tracks_opens'] ?? true),
                'status' => CampaignStatus::Draft,
            ]);

            $campaign->mailingLists()->attach(MailingList::query()->whereIn('uuid', $data['lists'] ?? [])->pluck('id'));

            foreach ($emails as $index => $email) {
                $campaign->emails()->create([...$email, 'position' => $index + 1]);
            }

            return $campaign;
        });
    }

    /**
     * The attributes of the emails to create, each from its template (if any) with what the call sets on top.
     *
     * @param  list<array{template?: string|null, subject?: string|null, format?: string|null, body?: string|null, delay_value?: int, delay_unit?: string}>  $emails
     * @return list<array<string, mixed>>
     */
    private function emailsToCreate(array $emails): array
    {
        $templates = EmailTemplate::query()->whereIn('uuid', array_filter(array_column($emails, 'template')))->get()->keyBy('uuid');
        $attributes = [];
        $errors = [];

        foreach ($emails as $index => $email) {
            $template = isset($email['template']) ? $templates->get($email['template']) : null;
            $content = $template?->contentForEmail() ?? ['format' => $email['format'] ?? EmailFormat::Markdown->value];

            if (filled($email['body'] ?? null) || is_null($template)) {
                $content = ['format' => $email['format'] ?? EmailFormat::Markdown->value, 'body' => (string) ($email['body'] ?? ''), 'blocks' => null, 'email_layout_id' => $template?->email_layout_id];
            }

            $subject = trim((string) ($email['subject'] ?? '')) ?: (string) ($content['subject'] ?? '');

            if ($subject === '') {
                $errors["emails.{$index}.subject"] = __('api.campaigns.subject_required');
            }

            $attributes[] = [
                ...$content,
                'subject' => $subject,
                'delay_value' => (int) ($email['delay_value'] ?? 0),
                'delay_unit' => $email['delay_unit'] ?? DelayUnit::Days->value,
            ];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $attributes;
    }
}
