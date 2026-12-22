<?php

namespace App\Http\Controllers;

use App\Models\CampaignDelivery;
use App\Models\Subscriber;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/**
 * Downloads everything kept about one subscriber as a JSON file, to answer a data access or portability request:
 * their details and custom attributes, the lists with the record of consent, the campaigns they were sent with the
 * opens and clicks tracked, and the bounces reported about their address.
 */
class SubscriberDataExportController extends Controller
{
    public function __invoke(Subscriber $subscriber): Response
    {
        $subscriber->load([
            'mailingLists',
            'bounceEvents' => fn ($query) => $query->orderBy('occurred_at'),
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
            'lists' => $subscriber->mailingLists->map(fn ($mailingList): array => [
                'name' => $mailingList->name,
                'subscribed_at' => $mailingList->pivot->created_at?->toIso8601String(),
                'source' => $mailingList->pivot->source?->value,
                'source_name' => $mailingList->pivot->source_name,
                'ip_address' => $mailingList->pivot->ip_address,
                'confirmed_at' => $mailingList->pivot->confirmed_at?->toIso8601String(),
                'confirmed_ip_address' => $mailingList->pivot->confirmed_ip_address,
                'unsubscribed_at' => $mailingList->pivot->unsubscribed_at?->toIso8601String(),
            ])->values()->all(),
            'campaigns' => $subscriber->campaignRecipients->map(fn ($recipient): array => [
                'name' => $recipient->campaign->name,
                'status' => $recipient->status->value,
                'deliveries' => $recipient->deliveries->map(fn (CampaignDelivery $delivery): array => [
                    'subject' => $delivery->subject,
                    'status' => $delivery->status->value,
                    'sent_at' => $delivery->sent_at->toIso8601String(),
                    'opened_at' => $delivery->opened_at?->toIso8601String(),
                    'open_count' => $delivery->open_count,
                    'clicks' => $delivery->clicks->map(fn ($click): array => [
                        'url' => $click->url,
                        'clicked_at' => $click->clicked_at->toIso8601String(),
                    ])->values()->all(),
                ])->values()->all(),
            ])->values()->all(),
            'bounces' => $subscriber->bounceEvents->map(fn ($bounceEvent): array => [
                'type' => $bounceEvent->type->value,
                'provider' => $bounceEvent->provider->value,
                'reason' => $bounceEvent->reason,
                'occurred_at' => $bounceEvent->occurred_at->toIso8601String(),
            ])->values()->all(),
        ];

        $fileName = Str::slug(__('subscribers.data_export.file_name')).'-'.Str::slug($subscriber->email).'-'.now()->format('Y-m-d').'.json';

        return response(json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 200, [
            'Content-Type' => 'application/json; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$fileName.'"',
        ]);
    }
}
