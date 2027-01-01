<?php

namespace Database\Seeders;

use App\Enums\BounceProvider;
use App\Enums\BounceType;
use App\Enums\CampaignDeliveryStatus;
use App\Enums\CampaignRecipientStatus;
use App\Enums\CampaignStatus;
use App\Enums\CampaignType;
use App\Enums\ConsentSource;
use App\Enums\CustomFieldType;
use App\Enums\DelayUnit;
use App\Enums\EmailFormat;
use App\Enums\SegmentField;
use App\Enums\SegmentMatch;
use App\Enums\SegmentOperator;
use App\Enums\SubscriberStatus;
use App\Enums\WebhookDeliveryStatus;
use App\Enums\WebhookEvent;
use App\Models\Campaign;
use App\Models\CampaignEmail;
use App\Models\CustomField;
use App\Models\MailingList;
use App\Models\Segment;
use App\Models\User;
use App\Models\Webhook;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Fills an empty database with the data of a large installation, to measure the speed of Mailbat on it: by default
 * 100 thousand subscribers on five lists, 24 past newsletters with about two million deliveries, opens and clicks, a
 * welcome series running on the whole newsletter list, a broadcast ready to be started, segments, bounces and a
 * webhook log. See the mailbat:benchmark-seed command.
 *
 * The data is generated from a fixed random seed, so every run with the same sizes gives the same data and the
 * measurements can be compared. The rows are inserted in bulk and nothing is kept in memory but a few numbers per
 * subscriber: no model events fire, so no email or webhook goes out.
 */
class BenchmarkSeeder extends Seeder
{
    private const int CHUNK_SIZE = 1000;

    private const int DAY = 86_400;

    /**
     * The tables filled in bulk, parents first: a flush inserts them in this order, so every row finds its parent.
     */
    private const array TABLES = [
        'subscribers',
        'mailing_list_subscriber',
        'bounce_events',
        'campaign_recipients',
        'campaign_deliveries',
        'campaign_clicks',
        'webhook_deliveries',
    ];

    /**
     * The mailing lists: name, the share of the subscribers on it, and whether it requires double opt-in.
     *
     * @var list<array{string, float, bool}>
     */
    private const array LISTS = [
        ['Newsletter', 0.8, true],
        ['Customers', 0.4, false],
        ['Webshop buyers', 0.3, false],
        ['Webinar attendees', 0.1, true],
        ['VIP customers', 0.05, false],
    ];

    private const int NEWSLETTER = 0;

    private const int CUSTOMERS = 1;

    private const array FIRST_NAMES = ['Anna', 'Bence', 'Csilla', 'Dániel', 'Eszter', 'Ferenc', 'Gabriella', 'Hunor', 'Ilona', 'János', 'Katalin', 'László', 'Mária', 'Norbert', 'Orsolya', 'Péter', 'Réka', 'Sándor', 'Tímea', 'Zoltán'];

    private const array LAST_NAMES = ['Nagy', 'Kovács', 'Tóth', 'Szabó', 'Horváth', 'Varga', 'Kiss', 'Molnár', 'Németh', 'Farkas', 'Balogh', 'Papp', 'Takács', 'Juhász', 'Lakatos', 'Mészáros', 'Oláh', 'Simon', 'Rácz', 'Fekete'];

    private const array DOMAINS = ['gmail.com', 'gmail.com', 'gmail.com', 'outlook.com', 'yahoo.com', 'freemail.hu', 'citromail.hu', 'icloud.com', 't-online.hu', 'protonmail.com'];

    private const array CITIES = ['Budapest', 'Budapest', 'Budapest', 'Debrecen', 'Szeged', 'Pécs', 'Győr', 'Miskolc', 'Vienna', 'Berlin'];

    private const array URLS = ['https://example.com/offer', 'https://example.com/products', 'https://example.com/blog/latest', 'https://example.com/events'];

    /**
     * The status of each subscriber, by id.
     *
     * @var array<int, SubscriberStatus>
     */
    private array $statuses = [];

    /**
     * When each subscriber joined, as a timestamp, by id.
     *
     * @var array<int, int>
     */
    private array $joinedAt = [];

    /**
     * When each subscriber stopped getting mail (unsubscribed or bounced), as a timestamp, by id; 0 if they did not.
     *
     * @var array<int, int>
     */
    private array $leftAt = [];

    /**
     * The lists of each subscriber, as a bit mask of the indexes of LISTS, by id.
     *
     * @var array<int, int>
     */
    private array $listMasks = [];

    /**
     * @var list<MailingList>
     */
    private array $lists = [];

    /**
     * The rows waiting to be inserted, by table.
     *
     * @var array<string, list<array<string, mixed>>>
     */
    private array $buffers = [];

    private int $now;

    private int $nextRecipientId = 1;

    private int $nextDeliveryId = 1;

    public function __construct(
        public int $subscriberCount = 100_000,
        public int $pastCampaignCount = 24,
        public int $randomSeed = 1,
    ) {}

    /**
     * Create the benchmark data. Run it on an empty database.
     */
    public function run(): void
    {
        mt_srand($this->randomSeed);
        $this->now = now()->getTimestamp();

        if (! User::query()->where('email', 'admin@admin.com')->exists()) {
            $this->call([PermissionSeeder::class, AdminSeeder::class]);
        }

        $this->call(SettingSeeder::class);

        $this->createCustomFields();
        $this->createMailingLists();
        $this->createSubscribers();
        $lastNewsletter = $this->createPastNewsletters();
        $this->createWelcomeSeries();
        $this->createBroadcastToStart();
        $this->createSegments($lastNewsletter);
        $this->createWebhookLog();
        $this->flush();
        $this->resetSequences();
    }

    private function createCustomFields(): void
    {
        foreach ([['city', 'City', CustomFieldType::Text], ['orders', 'Orders', CustomFieldType::Number], ['birthday', 'Birthday', CustomFieldType::Date]] as [$key, $label, $type]) {
            CustomField::query()->forceCreate(['key' => $key, 'label' => $label, 'type' => $type]);
        }
    }

    private function createMailingLists(): void
    {
        foreach (self::LISTS as [$name, , $requiresDoubleOptIn]) {
            $this->lists[] = MailingList::query()->forceCreate([
                'name' => $name,
                'requires_double_opt_in' => $requiresDoubleOptIn,
                'created_at' => $this->time($this->now - 3 * 365 * self::DAY),
            ]);
        }
    }

    /**
     * The subscribers, their list memberships and their bounces, joined over the last three years, more of them lately.
     */
    private function createSubscribers(): void
    {
        $providers = BounceProvider::cases();

        for ($id = 1; $id <= $this->subscriberCount; $id++) {
            $status = $this->pickSubscriberStatus();
            $joinedAt = $this->now - (int) ($this->random() ** 1.5 * 3 * 365 * self::DAY);
            $leftAt = in_array($status, [SubscriberStatus::Unsubscribed, SubscriberStatus::Bounced], true)
                ? $joinedAt + (int) ($this->random() * ($this->now - $joinedAt))
                : 0;
            $hasSoftBounce = $status === SubscriberStatus::Subscribed && $this->chance(0.02);
            $firstName = self::FIRST_NAMES[mt_rand(0, count(self::FIRST_NAMES) - 1)];
            $lastName = self::LAST_NAMES[mt_rand(0, count(self::LAST_NAMES) - 1)];
            $email = Str::lower(Str::ascii("{$firstName}.{$lastName}.{$id}")).'@'.self::DOMAINS[mt_rand(0, count(self::DOMAINS) - 1)];
            $hasName = $this->chance(0.9);

            $this->buffer('subscribers', [
                'id' => $id,
                'uuid' => (string) Str::uuid7(),
                'first_name' => $hasName ? $firstName : null,
                'last_name' => $hasName ? $lastName : null,
                'email' => $email,
                'status' => $status->value,
                'soft_bounce_count' => $hasSoftBounce ? 1 : 0,
                'attributes' => $this->chance(0.75) ? json_encode($this->subscriberAttributes(), JSON_UNESCAPED_UNICODE) : null,
                'created_at' => $this->time($joinedAt),
                'updated_at' => $this->time(max($joinedAt, $leftAt)),
            ]);

            $listMask = $this->pickLists($status);

            foreach (self::LISTS as $index => [, , $requiresDoubleOptIn]) {
                if (($listMask & (1 << $index)) === 0) {
                    continue;
                }

                $this->buffer('mailing_list_subscriber', [
                    'mailing_list_id' => $this->lists[$index]->id,
                    'subscriber_id' => $id,
                    'source' => $this->pickConsentSource()->value,
                    'source_name' => null,
                    'ip_address' => null,
                    'requires_confirmation' => $requiresDoubleOptIn,
                    'confirmed_at' => $requiresDoubleOptIn && $status !== SubscriberStatus::Unconfirmed ? $this->time($joinedAt + mt_rand(60, 3600)) : null,
                    'confirmed_ip_address' => null,
                    'unsubscribed_at' => $status === SubscriberStatus::Unsubscribed ? $this->time($leftAt) : null,
                    'created_at' => $this->time($joinedAt),
                    'updated_at' => $this->time(max($joinedAt, $leftAt)),
                ]);
            }

            $bounceType = match (true) {
                $status === SubscriberStatus::Bounced => BounceType::Hard,
                $status === SubscriberStatus::Unsubscribed && $this->chance(0.1) => BounceType::Complaint,
                $hasSoftBounce => BounceType::Soft,
                default => null,
            };

            if (! is_null($bounceType)) {
                $occurredAt = $leftAt ?: $joinedAt + (int) ($this->random() * ($this->now - $joinedAt));

                $this->buffer('bounce_events', [
                    'subscriber_id' => $id,
                    'provider' => $providers[mt_rand(0, count($providers) - 1)]->value,
                    'provider_event_id' => (string) Str::uuid7(),
                    'type' => $bounceType->value,
                    'email' => $email,
                    'reason' => $bounceType === BounceType::Complaint ? null : '550 5.1.1 The email account does not exist',
                    'occurred_at' => $this->time($occurredAt),
                    'created_at' => $this->time($occurredAt),
                    'updated_at' => $this->time($occurredAt),
                ]);
            }

            $this->statuses[$id] = $status;
            $this->joinedAt[$id] = $joinedAt;
            $this->leftAt[$id] = $leftAt;
            $this->listMasks[$id] = $listMask;
        }

        $this->flush();
    }

    private function pickSubscriberStatus(): SubscriberStatus
    {
        $roll = $this->random();

        return match (true) {
            $roll < 0.85 => SubscriberStatus::Subscribed,
            $roll < 0.90 => SubscriberStatus::Unconfirmed,
            $roll < 0.97 => SubscriberStatus::Unsubscribed,
            default => SubscriberStatus::Bounced,
        };
    }

    /**
     * The lists of a subscriber as a bit mask: an unconfirmed one is only on the lists that need confirmation.
     */
    private function pickLists(SubscriberStatus $status): int
    {
        $mask = 0;

        foreach (self::LISTS as $index => [, $share, $requiresDoubleOptIn]) {
            if ($status === SubscriberStatus::Unconfirmed && ! $requiresDoubleOptIn) {
                continue;
            }

            if ($this->chance($share)) {
                $mask |= 1 << $index;
            }
        }

        return $mask === 0 ? 1 << self::NEWSLETTER : $mask;
    }

    private function pickConsentSource(): ConsentSource
    {
        $roll = $this->random();

        return match (true) {
            $roll < 0.6 => ConsentSource::Import,
            $roll < 0.9 => ConsentSource::Api,
            default => ConsentSource::Admin,
        };
    }

    /**
     * @return array{city: string, orders: int, birthday: string}
     */
    private function subscriberAttributes(): array
    {
        return [
            'city' => self::CITIES[mt_rand(0, count(self::CITIES) - 1)],
            'orders' => mt_rand(0, 30),
            'birthday' => date('Y-m-d', mt_rand(strtotime('1960-01-01'), strtotime('2005-12-31'))),
        ];
    }

    /**
     * Completed one-email broadcasts every two weeks up to two weeks ago, to the newsletter list (every third one to
     * the customers too), each sent to the subscribers who were on its lists at the time.
     *
     * @return Campaign|null The last one.
     */
    private function createPastNewsletters(): ?Campaign
    {
        $campaign = null;

        for ($number = 1; $number <= $this->pastCampaignCount; $number++) {
            $sentAt = $this->now - ($this->pastCampaignCount - $number + 1) * 14 * self::DAY;
            $listIndexes = $number % 3 === 0 ? [self::NEWSLETTER, self::CUSTOMERS] : [self::NEWSLETTER];

            $campaign = $this->createCampaign("Newsletter #{$number}", CampaignType::Broadcast, CampaignStatus::Completed, $sentAt, $listIndexes);
            $campaign->forceFill(['completed_at' => $this->time($sentAt + 3 * 3600)])->save();
            $email = $this->createCampaignEmail($campaign, 1, "Newsletter #{$number}: what is new this month", 0, DelayUnit::Minutes, $sentAt);

            $openRate = 0.2 + $this->random() * 0.2;
            $clickRate = 0.08 + $this->random() * 0.1;
            $listMask = $this->listMask($listIndexes);

            foreach ($this->statuses as $id => $status) {
                if ($status === SubscriberStatus::Unconfirmed
                    || ($this->listMasks[$id] & $listMask) === 0
                    || $this->joinedAt[$id] >= $sentAt
                    || ($this->leftAt[$id] !== 0 && $this->leftAt[$id] <= $sentAt)) {
                    continue;
                }

                $deliveredAt = $sentAt + mt_rand(0, 3 * 3600);
                $recipientId = $this->nextRecipientId++;

                $this->buffer('campaign_recipients', $this->recipientRow($recipientId, $campaign, $id, CampaignRecipientStatus::Completed, null, null, $sentAt, $deliveredAt, $deliveredAt));
                $this->createDelivery($campaign, $email, $recipientId, $deliveredAt, $openRate, $clickRate);
            }

            $this->flush();
        }

        return $campaign;
    }

    /**
     * A running drip campaign of three emails (at once, after two days, after five more) on the newsletter list. Every
     * subscriber it is meant for is enrolled already, as on an installation where it has been running for a long time,
     * and those who left since then are cancelled.
     */
    private function createWelcomeSeries(): void
    {
        $startedAt = $this->now - 400 * self::DAY;
        $campaign = $this->createCampaign('Welcome series', CampaignType::Drip, CampaignStatus::Active, $startedAt, [self::NEWSLETTER]);
        $steps = [
            ['email' => $this->createCampaignEmail($campaign, 1, 'Welcome to our newsletter', 0, DelayUnit::Minutes), 'offset' => 0],
            ['email' => $this->createCampaignEmail($campaign, 2, 'The most popular articles', 2, DelayUnit::Days), 'offset' => 2 * self::DAY],
            ['email' => $this->createCampaignEmail($campaign, 3, 'A gift for new subscribers', 5, DelayUnit::Days), 'offset' => 7 * self::DAY],
        ];
        $newsletter = 1 << self::NEWSLETTER;

        foreach ($this->statuses as $id => $status) {
            if ($status === SubscriberStatus::Unconfirmed || ($this->listMasks[$id] & $newsletter) === 0) {
                continue;
            }

            $leftAt = $this->leftAt[$id];

            if ($leftAt !== 0 && $leftAt <= $startedAt) {
                continue;
            }

            $enrolledAt = max($startedAt, $this->joinedAt[$id]);
            $cutoff = $leftAt ?: $this->now;
            $sentAt = [];

            foreach ($steps as $step) {
                $sendAt = $enrolledAt + $step['offset'] + mt_rand(0, 120);

                if ($sendAt > $cutoff) {
                    break;
                }

                $sentAt[] = $sendAt;
            }

            $progress = count($sentAt);
            $lastSentAt = $progress > 0 ? $sentAt[$progress - 1] : null;
            $recipientStatus = match (true) {
                $progress === count($steps) => CampaignRecipientStatus::Completed,
                $leftAt !== 0 => CampaignRecipientStatus::Cancelled,
                default => CampaignRecipientStatus::Active,
            };
            $nextStep = $recipientStatus === CampaignRecipientStatus::Active ? $steps[$progress] : null;
            $recipientId = $this->nextRecipientId++;

            $this->buffer('campaign_recipients', $this->recipientRow(
                $recipientId,
                $campaign,
                $id,
                $recipientStatus,
                $nextStep['email'] ?? null,
                $nextStep ? $enrolledAt + $nextStep['offset'] : null,
                $enrolledAt,
                $lastSentAt,
                match ($recipientStatus) {
                    CampaignRecipientStatus::Active => null,
                    CampaignRecipientStatus::Cancelled => $leftAt,
                    default => $lastSentAt,
                },
            ));

            foreach ($sentAt as $step => $deliveredAt) {
                $this->createDelivery($campaign, $steps[$step]['email'], $recipientId, $deliveredAt, 0.45 * 0.9 ** $step, 0.15);
            }
        }

        $this->flush();
    }

    /**
     * A broadcast to the newsletter and the customers lists, ready to be started by hand: the big send to measure.
     */
    private function createBroadcastToStart(): void
    {
        $campaign = $this->createCampaign('Benchmark broadcast', CampaignType::Broadcast, CampaignStatus::Draft, null, [self::NEWSLETTER, self::CUSTOMERS]);

        $this->createCampaignEmail($campaign, 1, 'Our biggest sale of the year, {{ first_name|dear reader }}', 0, DelayUnit::Minutes);
    }

    private function createSegments(?Campaign $lastNewsletter): void
    {
        $definitions = [
            ['Budapest', [['field' => SegmentField::Attribute->value, 'key' => 'city', 'operator' => SegmentOperator::Equals->value, 'value' => 'Budapest']]],
            ['Gmail users', [['field' => SegmentField::Email->value, 'operator' => SegmentOperator::Contains->value, 'value' => '@gmail.com']]],
            ['Newsletter, not customers', [
                ['field' => SegmentField::List->value, 'operator' => SegmentOperator::Member->value, 'value' => $this->lists[self::NEWSLETTER]->uuid],
                ['field' => SegmentField::List->value, 'operator' => SegmentOperator::NotMember->value, 'value' => $this->lists[self::CUSTOMERS]->uuid],
            ]],
            ['Joined in the last six months', [['field' => SegmentField::CreatedAt->value, 'operator' => SegmentOperator::After->value, 'value' => date('Y-m-d', $this->now - 182 * self::DAY)]]],
        ];

        if (! is_null($lastNewsletter)) {
            $definitions[] = ['Did not open the last newsletter', [['field' => SegmentField::Campaign->value, 'operator' => SegmentOperator::NotOpened->value, 'value' => $lastNewsletter->uuid]]];
        }

        foreach ($definitions as [$name, $conditions]) {
            Segment::query()->forceCreate(['name' => $name, 'match' => SegmentMatch::All, 'conditions' => $conditions]);
        }
    }

    /**
     * A webhook of a CRM with a call for every tenth subscriber over the last 60 days: half of them older than the
     * default 30 days of the data retention, for mailbat:prune. It is switched off, so the imports and the campaigns
     * started during a measurement call nobody on the internet.
     */
    private function createWebhookLog(): void
    {
        $webhook = Webhook::query()->forceCreate([
            'name' => 'CRM',
            'url' => 'https://crm.example.com/mailbat',
            'secret' => Webhook::generateSecret(),
            'events' => WebhookEvent::subscribableValues(),
            'is_active' => false,
        ]);
        $events = [WebhookEvent::SubscriberCreated, WebhookEvent::SubscriberSubscribed, WebhookEvent::SubscriberUnsubscribed, WebhookEvent::ListMemberAdded];

        for ($index = 0, $count = max(1, intdiv($this->subscriberCount, 10)); $index < $count; $index++) {
            $calledAt = $this->now - mt_rand(0, 60 * self::DAY);
            $event = $events[mt_rand(0, count($events) - 1)];
            $uuid = (string) Str::uuid7();
            $hasFailed = $this->chance(0.03);

            $this->buffer('webhook_deliveries', [
                'uuid' => $uuid,
                'webhook_id' => $webhook->id,
                'event' => $event->value,
                'payload' => json_encode([
                    'id' => $uuid,
                    'event' => $event->value,
                    'created_at' => date(DATE_ATOM, $calledAt),
                    'data' => ['subscriber' => ['id' => (string) Str::uuid7(), 'email' => "subscriber{$index}@example.com", 'status' => SubscriberStatus::Subscribed->value]],
                ]),
                'status' => ($hasFailed ? WebhookDeliveryStatus::Failed : WebhookDeliveryStatus::Succeeded)->value,
                'attempts' => $hasFailed ? 5 : 1,
                'response_status' => $hasFailed ? 500 : 200,
                'error' => $hasFailed ? 'The receiver answered with 500' : null,
                'delivered_at' => $hasFailed ? null : $this->time($calledAt + 1),
                'created_at' => $this->time($calledAt),
                'updated_at' => $this->time($calledAt + 1),
            ]);
        }
    }

    /**
     * @param  list<int>  $listIndexes
     */
    private function createCampaign(string $name, CampaignType $type, CampaignStatus $status, ?int $startedAt, array $listIndexes): Campaign
    {
        $createdAt = ($startedAt ?? $this->now) - self::DAY;

        $campaign = Campaign::query()->forceCreate([
            'name' => $name,
            'type' => $type,
            'status' => $status,
            'tracks_opens' => true,
            'started_at' => $this->time($startedAt),
            'created_at' => $this->time($createdAt),
            'updated_at' => $this->time($startedAt ?? $createdAt),
        ]);

        $campaign->mailingLists()->attach(array_map(fn (int $index): int => $this->lists[$index]->id, $listIndexes));

        return $campaign;
    }

    private function createCampaignEmail(Campaign $campaign, int $position, string $subject, int $delayValue, DelayUnit $delayUnit, ?int $dispatchedAt = null): CampaignEmail
    {
        $links = implode("\n", array_map(fn (string $url): string => "- [{$url}]({$url})", self::URLS));

        return CampaignEmail::query()->forceCreate([
            'campaign_id' => $campaign->id,
            'position' => $position,
            'subject' => $subject,
            'format' => EmailFormat::Markdown,
            'body' => "# {$subject}\n\nHello {{ first_name|there }},\n\nHere is what we have prepared for you.\n\n{$links}",
            'delay_value' => $delayValue,
            'delay_unit' => $delayUnit,
            'dispatched_at' => $this->time($dispatchedAt),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function recipientRow(int $recipientId, Campaign $campaign, int $subscriberId, CampaignRecipientStatus $status, ?CampaignEmail $nextEmail, ?int $nextSendAt, int $enrolledAt, ?int $lastSentAt, ?int $finishedAt): array
    {
        return [
            'id' => $recipientId,
            'campaign_id' => $campaign->id,
            'subscriber_id' => $subscriberId,
            'status' => $status->value,
            'next_campaign_email_id' => $nextEmail?->id,
            'next_send_at' => $this->time($nextSendAt),
            // The worker clears it when it takes the job: a recipient whose email went out waits in no queue.
            'queued_at' => null,
            'awaits_subject_winner' => false,
            'waiting_since' => $this->time($lastSentAt ?? $enrolledAt),
            'last_sent_at' => $this->time($lastSentAt),
            'finished_at' => $this->time($finishedAt),
            'created_at' => $this->time($enrolledAt),
            'updated_at' => $this->time($finishedAt ?? $lastSentAt ?? $enrolledAt),
        ];
    }

    /**
     * One email sent to a recipient, opened and clicked by chance; 0.5% of the emails failed.
     */
    private function createDelivery(Campaign $campaign, CampaignEmail $email, int $recipientId, int $sentAt, float $openRate, float $clickRate): void
    {
        $deliveryId = $this->nextDeliveryId++;
        $hasFailed = $this->chance(0.005);
        $openedAt = ! $hasFailed && $this->chance($openRate) ? min($this->now, $sentAt + 60 + (int) ($this->random() ** 3 * 2 * self::DAY)) : null;
        $clickCount = ! $hasFailed && $this->chance(is_null($openedAt) ? $clickRate / 10 : $clickRate) ? mt_rand(1, 2) : 0;
        $clickedAt = $clickCount > 0 ? min($this->now, ($openedAt ?? $sentAt) + mt_rand(5, 3600)) : null;

        $this->buffer('campaign_deliveries', [
            'id' => $deliveryId,
            'campaign_id' => $campaign->id,
            'campaign_recipient_id' => $recipientId,
            'campaign_email_id' => $email->id,
            'subject' => $email->subject,
            'subject_variant' => null,
            'status' => ($hasFailed ? CampaignDeliveryStatus::Failed : CampaignDeliveryStatus::Sent)->value,
            'error' => $hasFailed ? 'Connection timed out' : null,
            'sent_at' => $this->time($sentAt),
            'opened_at' => $this->time($openedAt),
            'open_count' => is_null($openedAt) ? 0 : 1 + ($this->chance(0.3) ? mt_rand(1, 4) : 0),
            'clicked_at' => $this->time($clickedAt),
            'click_count' => $clickCount,
            'created_at' => $this->time($sentAt),
            'updated_at' => $this->time($clickedAt ?? $openedAt ?? $sentAt),
        ]);

        for ($click = 0; $click < $clickCount; $click++) {
            $this->buffer('campaign_clicks', [
                'campaign_id' => $campaign->id,
                'campaign_delivery_id' => $deliveryId,
                'url' => self::URLS[mt_rand(0, count(self::URLS) - 1)],
                'clicked_at' => $this->time($clickedAt + $click * mt_rand(10, 600)),
            ]);
        }
    }

    /**
     * @param  list<int>  $listIndexes
     */
    private function listMask(array $listIndexes): int
    {
        return array_reduce($listIndexes, fn (int $mask, int $index): int => $mask | (1 << $index), 0);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function buffer(string $table, array $row): void
    {
        $this->buffers[$table][] = $row;

        if (count($this->buffers[$table]) >= self::CHUNK_SIZE) {
            $this->flush();
        }
    }

    /**
     * Insert the rows waiting in the buffers, parents first.
     */
    private function flush(): void
    {
        DB::transaction(function (): void {
            foreach (self::TABLES as $table) {
                if (! empty($this->buffers[$table])) {
                    DB::table($table)->insert($this->buffers[$table]);
                }

                $this->buffers[$table] = [];
            }
        });
    }

    /**
     * PostgreSQL does not move the id sequence on rows inserted with their id: point it after them.
     */
    private function resetSequences(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        foreach (['subscribers', 'campaign_recipients', 'campaign_deliveries'] as $table) {
            DB::statement("SELECT setval(pg_get_serial_sequence('{$table}', 'id'), (SELECT MAX(id) FROM {$table}))");
        }
    }

    /**
     * A timestamp as the database stores it, in the timezone of the application (date() is much faster than Carbon
     * for the millions of rows).
     */
    private function time(?int $timestamp): ?string
    {
        return is_null($timestamp) ? null : date('Y-m-d H:i:s', $timestamp);
    }

    private function random(): float
    {
        return mt_rand() / mt_getrandmax();
    }

    private function chance(float $probability): bool
    {
        return $this->random() < $probability;
    }
}
