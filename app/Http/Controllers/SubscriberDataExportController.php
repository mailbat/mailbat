<?php

namespace App\Http\Controllers;

use App\Models\CampaignDelivery;
use App\Models\MailingList;
use App\Models\MailingListSubscription;
use App\Models\Subscriber;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/**
 * Downloads everything kept about one subscriber as a JSON file, to answer a data access or portability request:
 * their details and custom attributes, the lists with the record of consent, the campaigns they were sent with the
 * opens and clicks tracked, the unsubscriptions with the reason given, and the bounces reported about their address.
 */
class SubscriberDataExportController extends Controller
{
    public function __invoke(Subscriber $subscriber): Response
    {
        $subscriber->load([
            'mailingLists',
            'bounceEvents' => fn ($query) => $query->orderBy('occurred_at'),
            'unsubscriptions' => fn ($query) => $query->orderBy('id'),
            'unsubscriptions.campaign',
            'campaignRecipients.campaign',
            'campaignRecipients.deliveries' => fn ($query) => $query->orderBy('sent_at'),
            'campaignRecipients.deliveries.clicks',
        ]);

        $data = [
            'exported_at' => now()->toIso8601String(),
            'subscriber' => [
                'uuid' => $subscriber->uuid,
                'email' => $subscriber->email,
                'first_name' => $subscriber->first_name,
                'last_name' => $subscriber->last_name,
                'status' => $subscriber->status->value,
                'attributes' => $subscriber->attributes ?? (object) [],
                'created_at' => $subscriber->created_at?->toIso8601String(),
            ],
            'lists' => $subscriber->mailingLists->map(function (MailingList $mailingList): array {
                /** @var MailingListSubscription $membership the pivot the relation loaded with the list */
                $membership = $mailingList->getRelation('pivot');

                return [
                    'name' => $mailingList->name,
                    'subscribed_at' => $membership->created_at?->toIso8601String(),
                    'source' => $membership->source?->value,
                    'source_name' => $membership->source_name,
                    'ip_address' => $membership->ip_address,
                    'confirmed_at' => $membership->confirmed_at?->toIso8601String(),
                    'confirmed_ip_address' => $membership->confirmed_ip_address,
                    'unsubscribed_at' => $membership->unsubscribed_at?->toIso8601String(),
                ];
            })->values()->all(),
            'campaigns' => $subscriber->campaignRecipients->map(fn ($recipient): array => [
                'name' => $recipient->campaign->name,
                'status' => $recipient->status->value,
                'deliveries' => $recipient->deliveries->map(fn (CampaignDelivery $delivery): array => [
                    'subject' => $delivery->subject,
                    'status' => $delivery->status->value,
                    'sent_at' => $delivery->sent_at->toIso8601String(),
                    'opened_at' => $delivery->opened_at?->toIso8601String(),
                    'open_count' => $delivery->open_count,
                    'machine_open_count' => $delivery->machine_open_count,
                    'clicks' => $delivery->clicks->map(fn ($click): array => [
                        'url' => $click->url,
                        'clicked_at' => $click->clicked_at->toIso8601String(),
                        'machine_reason' => $click->machine_reason?->value,
                    ])->values()->all(),
                ])->values()->all(),
            ])->values()->all(),
            'unsubscriptions' => $subscriber->unsubscriptions->map(fn ($unsubscription): array => [
                'campaign' => $unsubscription->campaign?->name,
                'reason' => $unsubscription->reason?->value,
                'unsubscribed_at' => $unsubscription->created_at?->toIso8601String(),
            ])->values()->all(),
            'bounces' => $subscriber->bounceEvents->map(fn ($bounceEvent): array => [
                'type' => $bounceEvent->type->value,
                'provider' => $bounceEvent->provider->value,
                'reason' => $bounceEvent->reason,
                'occurred_at' => $bounceEvent->occurred_at->toIso8601String(),
            ])->values()->all(),
        ];

        $fileName = Str::slug(__('subscribers.data_export.file_name')).'-'.Str::slug($subscriber->email).'-'.now()->format('Y-m-d').'.json';

        // A stored value that is not valid UTF-8 (e.g. on SQLite) gets the replacement character instead of emptying
        // the whole file; any other encoding error fails loudly rather than downloading an empty file.
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);

        return response($json, 200, [
            'Content-Type' => 'application/json; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$fileName.'"',
        ]);
    }
}
