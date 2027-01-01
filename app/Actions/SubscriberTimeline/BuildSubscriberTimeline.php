<?php

namespace App\Actions\SubscriberTimeline;

use App\Enums\BounceType;
use App\Enums\CampaignDeliveryStatus;
use App\Enums\SubscriberEventType;
use App\Enums\TransactionalMessageStatus;
use App\Models\BounceEvent;
use App\Models\CampaignClick;
use App\Models\CampaignDelivery;
use App\Models\MailingList;
use App\Models\MailingListSubscription;
use App\Models\Subscriber;
use App\Models\TransactionalMessage;
use App\Models\Unsubscription;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The events of a subscriber, the latest first, gathered from what Mailbat keeps anyway: the memberships and their
 * consent, the unsubscriptions, the campaign emails with their first opening and the clicks of people, the bounces and
 * complaints, and the transactional emails.
 *
 * A membership keeps only its latest state: a list joined again shows the new joining, and the earlier leaving is gone.
 * Opens and clicks of machines are left out, as on the statistics.
 */
class BuildSubscriberTimeline
{
    /**
     * Lists left within this many seconds of each other are shown as one event: an unsubscription leaves every list at
     * once.
     */
    private const int SAME_MOMENT_SECONDS = 60;

    /**
     * @return array{events: list<TimelineEvent>, hasMore: bool}
     */
    public function __invoke(Subscriber $subscriber, int $limit): array
    {
        $limit = max(1, $limit);

        // Each source gives its latest $limit + 1 events: together they hold the latest $limit + 1 of all.
        $events = collect([
            new TimelineEvent('added', SubscriberEventType::Added, $subscriber->created_at ?? now(), __('subscribers.timeline.events.added')),
            ...$this->membershipEvents($subscriber),
            ...$this->deliveryEvents($subscriber, $limit + 1),
            ...$this->openEvents($subscriber, $limit + 1),
            ...$this->clickEvents($subscriber, $limit + 1),
            ...$this->bounceEvents($subscriber, $limit + 1),
            ...$this->transactionalEvents($subscriber, $limit + 1),
        ])
            ->sort(fn (TimelineEvent $first, TimelineEvent $second): int => [$second->occurredAt->getTimestamp(), $second->type->sequence()]
                <=> [$first->occurredAt->getTimestamp(), $first->type->sequence()])
            ->values();

        return [
            'events' => array_values($events->take($limit)->all()),
            'hasMore' => $events->count() > $limit,
        ];
    }

    /**
     * Joining, confirming and leaving the lists, and the unsubscriptions through the link of an email. The lists left at
     * the moment of such an unsubscription are named on it.
     *
     * @return list<TimelineEvent>
     */
    private function membershipEvents(Subscriber $subscriber): array
    {
        /** @var Collection<int, MailingListSubscription> $memberships */
        $memberships = MailingListSubscription::query()
            ->where('subscriber_id', $subscriber->getKey())
            ->with('mailingList:id,name')
            ->get();

        $events = [];

        foreach ($memberships as $membership) {
            $listName = $membership->mailingList instanceof MailingList ? $membership->mailingList->name : '–';

            if ($membership->created_at) {
                $events[] = new TimelineEvent(
                    "subscribed-{$membership->id}",
                    SubscriberEventType::Subscribed,
                    $membership->created_at,
                    __('subscribers.timeline.events.subscribed', ['list' => $listName]),
                    collect([$membership->source?->label(), $membership->source_name])->filter()->implode(' · ') ?: null,
                );
            }

            if ($membership->requires_confirmation && $membership->confirmed_at) {
                $events[] = new TimelineEvent(
                    "confirmed-{$membership->id}",
                    SubscriberEventType::Confirmed,
                    $membership->confirmed_at,
                    __('subscribers.timeline.events.confirmed', ['list' => $listName]),
                );
            }
        }

        /** @var Collection<int, array{at: CarbonInterface, list: string}> $leftLists */
        $leftLists = $memberships
            ->filter(fn (MailingListSubscription $membership): bool => ! is_null($membership->unsubscribed_at))
            ->map(fn (MailingListSubscription $membership): array => [
                'at' => $membership->unsubscribed_at,
                'list' => $membership->mailingList instanceof MailingList ? $membership->mailingList->name : '–',
            ])
            ->sortBy(fn (array $left): int => $left['at']->getTimestamp())
            ->values();

        /** @var Collection<int, Unsubscription> $unsubscriptions */
        $unsubscriptions = $subscriber->unsubscriptions()->with('campaign:id,uuid,name')->latest('id')->get();

        foreach ($unsubscriptions as $unsubscription) {
            $at = $unsubscription->created_at ?? now();
            $isTheSameMoment = fn (array $left): bool => abs($left['at']->getTimestamp() - $at->getTimestamp()) <= self::SAME_MOMENT_SECONDS;
            $lists = $leftLists->filter($isTheSameMoment)->pluck('list');
            $leftLists = $leftLists->reject($isTheSameMoment)->values();

            $events[] = new TimelineEvent(
                "unsubscribed-{$unsubscription->id}",
                SubscriberEventType::Unsubscribed,
                $at,
                $unsubscription->campaign
                    ? __('subscribers.timeline.events.unsubscribed_from_campaign', ['campaign' => $unsubscription->campaign->name])
                    : __('subscribers.timeline.events.unsubscribed'),
                collect([
                    $unsubscription->reason ? __('subscribers.timeline.reason', ['reason' => $unsubscription->reason->label()]) : null,
                    $lists->isNotEmpty() ? __('subscribers.timeline.lists', ['lists' => $lists->implode(', ')]) : null,
                ])->filter()->implode(' · ') ?: null,
                $unsubscription->campaign?->uuid,
            );
        }

        // The rest of the lists left, the ones of the same moment together.
        $groups = [];

        foreach ($leftLists as $left) {
            $lastIndex = array_key_last($groups);

            if (! is_null($lastIndex) && $left['at']->getTimestamp() - $groups[$lastIndex]['at']->getTimestamp() <= self::SAME_MOMENT_SECONDS) {
                $groups[$lastIndex]['lists'][] = $left['list'];

                continue;
            }

            $groups[] = ['at' => $left['at'], 'lists' => [$left['list']]];
        }

        foreach ($groups as $index => $group) {
            $events[] = new TimelineEvent(
                "left-{$index}-{$group['at']->getTimestamp()}",
                SubscriberEventType::LeftLists,
                $group['at'],
                trans_choice('subscribers.timeline.events.left_lists', count($group['lists']), ['lists' => implode(', ', $group['lists'])]),
            );
        }

        return $events;
    }

    /**
     * The campaign emails sent to the subscriber, or that could not be sent.
     *
     * @return list<TimelineEvent>
     */
    private function deliveryEvents(Subscriber $subscriber, int $limit): array
    {
        $sent = $this->deliveriesOf($subscriber)
            ->where('status', CampaignDeliveryStatus::Sent)
            ->whereNotNull('sent_at')
            ->latest('sent_at')
            ->limit($limit)
            ->get()
            ->map(fn (CampaignDelivery $delivery): TimelineEvent => new TimelineEvent(
                "sent-{$delivery->id}",
                SubscriberEventType::EmailSent,
                $delivery->sent_at ?? now(),
                __('subscribers.timeline.events.email_sent', ['campaign' => $delivery->campaign->name]),
                $delivery->subject,
                $delivery->campaign->uuid,
            ));

        // The sent_at of a failed delivery is the time of the attempt.
        $failed = $this->deliveriesOf($subscriber)
            ->where('status', CampaignDeliveryStatus::Failed)
            ->latest('sent_at')
            ->limit($limit)
            ->get()
            ->map(fn (CampaignDelivery $delivery): TimelineEvent => new TimelineEvent(
                "failed-{$delivery->id}",
                SubscriberEventType::EmailFailed,
                $delivery->sent_at ?? now(),
                __('subscribers.timeline.events.email_failed', ['campaign' => $delivery->campaign->name]),
                $delivery->error ?? $delivery->subject,
                $delivery->campaign->uuid,
            ));

        return [...$sent, ...$failed];
    }

    /**
     * The first opening of each campaign email, by a person.
     *
     * @return list<TimelineEvent>
     */
    private function openEvents(Subscriber $subscriber, int $limit): array
    {
        return array_values($this->deliveriesOf($subscriber)
            ->whereNotNull('opened_at')
            ->latest('opened_at')
            ->limit($limit)
            ->get()
            ->map(fn (CampaignDelivery $delivery): TimelineEvent => new TimelineEvent(
                "opened-{$delivery->id}",
                SubscriberEventType::EmailOpened,
                $delivery->opened_at ?? now(),
                __('subscribers.timeline.events.email_opened', ['campaign' => $delivery->campaign->name]),
                collect([
                    $delivery->subject,
                    $delivery->open_count > 1 ? trans_choice('subscribers.timeline.open_count', $delivery->open_count, ['count' => $delivery->open_count]) : null,
                ])->filter()->implode(' · ') ?: null,
                $delivery->campaign->uuid,
            ))
            ->all());
    }

    /**
     * Every click of a person in a campaign email.
     *
     * @return list<TimelineEvent>
     */
    private function clickEvents(Subscriber $subscriber, int $limit): array
    {
        return array_values(CampaignClick::query()
            ->byPeople()
            ->whereIn('campaign_delivery_id', $this->deliveriesOf($subscriber)->select('campaign_deliveries.id'))
            ->with('campaign:id,uuid,name')
            ->latest('clicked_at')
            ->latest('id')
            ->limit($limit)
            ->get()
            ->map(fn (CampaignClick $click): TimelineEvent => new TimelineEvent(
                "clicked-{$click->id}",
                SubscriberEventType::LinkClicked,
                $click->clicked_at ?? now(),
                __('subscribers.timeline.events.link_clicked', ['campaign' => $click->campaign->name]),
                $click->url,
                $click->campaign->uuid,
            ))
            ->all());
    }

    /**
     * The bounces and complaints the mail providers reported.
     *
     * @return list<TimelineEvent>
     */
    private function bounceEvents(Subscriber $subscriber, int $limit): array
    {
        return array_values($subscriber->bounceEvents()
            ->with('campaign:id,uuid,name')
            ->latest('occurred_at')
            ->latest('id')
            ->limit($limit)
            ->get()
            ->map(fn (BounceEvent $bounce): TimelineEvent => new TimelineEvent(
                "bounce-{$bounce->id}",
                $bounce->type === BounceType::Complaint ? SubscriberEventType::Complained : SubscriberEventType::Bounced,
                $bounce->occurred_at,
                __('subscribers.timeline.events.'.($bounce->type === BounceType::Complaint ? 'complained' : 'bounced'), ['type' => $bounce->type->label()])
                    .($bounce->campaign ? ' · '.$bounce->campaign->name : ''),
                $bounce->reason,
                $bounce->campaign?->uuid,
            ))
            ->all());
    }

    /**
     * The transactional emails sent through the API to the subscriber, or that could not be sent.
     *
     * @return list<TimelineEvent>
     */
    private function transactionalEvents(Subscriber $subscriber, int $limit): array
    {
        return array_values(TransactionalMessage::query()
            ->where('subscriber_id', $subscriber->getKey())
            ->whereIn('status', [TransactionalMessageStatus::Sent, TransactionalMessageStatus::Failed])
            ->latest('updated_at')
            ->latest('id')
            ->limit($limit)
            ->get()
            ->map(fn (TransactionalMessage $message): TimelineEvent => $message->status === TransactionalMessageStatus::Sent
                ? new TimelineEvent("tx-{$message->id}", SubscriberEventType::TransactionalSent, $message->sent_at ?? $message->updated_at ?? now(), __('subscribers.timeline.events.transactional_sent'), $message->subject)
                : new TimelineEvent("tx-{$message->id}", SubscriberEventType::TransactionalFailed, $message->updated_at ?? now(), __('subscribers.timeline.events.transactional_failed'), $message->error ?? $message->subject))
            ->all());
    }

    /**
     * The deliveries of the campaign emails to the subscriber, with their campaign.
     *
     * @return Builder<CampaignDelivery>
     */
    private function deliveriesOf(Subscriber $subscriber): Builder
    {
        return CampaignDelivery::query()
            ->whereIn('campaign_recipient_id', $subscriber->campaignRecipients()->select('campaign_recipients.id'))
            ->with('campaign:id,uuid,name');
    }
}
