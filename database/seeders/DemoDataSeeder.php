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
use App\Enums\SubjectTestMetric;
use App\Enums\SubscriberStatus;
use App\Enums\WebhookDeliveryStatus;
use App\Enums\WebhookEvent;
use App\Models\ApiToken;
use App\Models\Campaign;
use App\Models\CampaignEmail;
use App\Models\CustomField;
use App\Models\EmailLayout;
use App\Models\EmailTemplate;
use App\Models\MailingList;
use App\Models\ReusableBlock;
use App\Models\Segment;
use App\Models\SubscriberImport;
use App\Models\SubscriptionForm;
use App\Models\User;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use Carbon\CarbonImmutable;
use Faker\Generator;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Fills an empty database with realistic demo data: about 10 thousand subscribers on several lists, 50 campaigns in
 * every state with their recipients, deliveries, opens and clicks, plus segments, layouts, templates, forms, imports,
 * bounces, webhooks and API tokens.
 *
 * Run it on a fresh database (php artisan migrate:fresh --seed --seeder=DemoDataSeeder); it is not meant to be
 * repeated on the same data. The rows are inserted in bulk, so no model events fire: no confirmation mails or webhooks
 * are sent to the made-up subscribers.
 */
class DemoDataSeeder extends Seeder
{
    private const int SUBSCRIBER_COUNT = 10_000;

    private const int CAMPAIGN_COUNT = 50;

    private const int CHUNK_SIZE = 500;

    private Generator $faker;

    private CarbonImmutable $now;

    private int $nextRecipientId;

    private int $nextDeliveryId;

    /**
     * The rows waiting to be inserted, by table.
     *
     * @var array<string, list<array<string, mixed>>>
     */
    private array $buffers = [];

    /**
     * Create the demo data.
     */
    public function run(): void
    {
        $this->faker = fake('hu_HU');
        $this->now = CarbonImmutable::now();

        if (! User::query()->where('email', 'admin@admin.com')->exists()) {
            $this->call([PermissionSeeder::class, AdminSeeder::class]);
        }

        $this->call(SettingSeeder::class);

        DB::transaction(function (): void {
            $admin = User::query()->where('email', 'admin@admin.com')->firstOrFail();

            $this->createCustomFields();
            $lists = $this->createMailingLists();
            $subscribers = $this->createSubscribers();
            $listMembers = $this->createMemberships($lists, $subscribers);
            $segments = $this->createSegments($lists);
            $layouts = $this->createLayouts();
            $this->createTemplatesAndBlocks($admin, $layouts);
            $this->createSubscriptionForms($lists);
            $this->createCampaigns($lists, $listMembers, $subscribers, $segments, $layouts);
            $this->createBounceEvents($subscribers);
            $this->createImports($admin, $lists);
            $this->createWebhooks();
            $this->createApiTokens($admin);
        });
    }

    private function createCustomFields(): void
    {
        $fields = [
            ['company', 'Cég', CustomFieldType::Text],
            ['city', 'Város', CustomFieldType::Text],
            ['orders', 'Rendelések száma', CustomFieldType::Number],
            ['birthday', 'Születésnap', CustomFieldType::Date],
        ];

        foreach ($fields as [$key, $label, $type]) {
            CustomField::factory()->ofType($type)->create(['key' => $key, 'label' => $label]);
        }
    }

    /**
     * @return array<string, array{model: MailingList, weight: float}>
     */
    private function createMailingLists(): array
    {
        $definitions = [
            'newsletter' => ['Hírlevél', 'Havi hírlevél az újdonságokról.', true, false, 0.75],
            'customers' => ['Ügyfelek', 'A meglévő ügyfelek listája.', false, false, 0.35],
            'shop' => ['Webshop vásárlók', 'Akik legalább egyszer vásároltak a webshopban.', false, false, 0.3],
            'webinar' => ['Webinár résztvevők', 'A webinárokra regisztrálók.', true, false, 0.12],
            'vip' => ['VIP ügyfelek', 'Törzsvásárlók, korai hozzáféréssel az akciókhoz.', false, false, 0.06],
            'blog' => ['Blog követők', 'Új cikkek értesítője.', true, false, 0.2],
            'christmas' => ['Karácsonyi akció 2025', 'A tavalyi karácsonyi kampány listája.', false, true, 0.04],
            'old' => ['Régi hírlevél (2023)', 'A korábbi rendszerből átvett lista.', false, true, 0.04],
        ];

        $lists = [];

        foreach ($definitions as $key => [$name, $description, $doubleOptIn, $archived, $weight]) {
            $lists[$key] = [
                'model' => MailingList::query()->forceCreate([
                    'name' => $name,
                    'description' => $description,
                    'requires_double_opt_in' => $doubleOptIn,
                    'is_archived' => $archived,
                    'created_at' => $this->now->subDays($this->faker->numberBetween(300, 700)),
                    'updated_at' => $this->now->subDays($this->faker->numberBetween(0, 100)),
                ]),
                'weight' => $weight,
            ];
        }

        return $lists;
    }

    /**
     * @return array<int, array{status: SubscriberStatus, created_at: CarbonImmutable}> By subscriber id.
     */
    private function createSubscribers(): array
    {
        $domains = ['gmail.com', 'gmail.com', 'gmail.com', 'freemail.hu', 'citromail.hu', 'outlook.com', 'yahoo.com', 't-online.hu', 'icloud.com', 'protonmail.com'];
        $usedEmails = [];
        $rows = [];

        for ($index = 0; $index < self::SUBSCRIBER_COUNT; $index++) {
            $firstName = $this->faker->firstName();
            $lastName = $this->faker->lastName();
            $createdAt = $this->now->subSeconds((int) (pow($this->faker->randomFloat(4, 0, 1), 1.6) * 730 * 86400));

            $email = $this->uniqueEmail($firstName, $lastName, $domains, $usedEmails);
            $status = $this->pickSubscriberStatus();
            $hasDetails = $this->faker->boolean(88);

            $rows[] = [
                'uuid' => (string) Str::uuid(),
                'first_name' => $hasDetails ? $firstName : null,
                'last_name' => $hasDetails ? $lastName : null,
                'email' => $email,
                'status' => $status->value,
                'soft_bounce_count' => $status === SubscriberStatus::Subscribed && $this->faker->boolean(6) ? $this->faker->numberBetween(1, 2) : 0,
                'attributes' => $hasDetails ? json_encode($this->subscriberAttributes(), JSON_UNESCAPED_UNICODE) : null,
                'created_at' => $createdAt->format('Y-m-d H:i:s'),
                'updated_at' => $createdAt->format('Y-m-d H:i:s'),
            ];
        }

        foreach (array_chunk($rows, self::CHUNK_SIZE) as $chunk) {
            DB::table('subscribers')->insert($chunk);
        }

        $subscribers = [];

        foreach (DB::table('subscribers')->get(['id', 'status', 'created_at']) as $row) {
            $subscribers[$row->id] = [
                'status' => SubscriberStatus::from($row->status),
                'created_at' => CarbonImmutable::parse($row->created_at),
            ];
        }

        return $subscribers;
    }

    /**
     * @param  list<string>  $domains
     * @param  array<string, true>  $usedEmails
     */
    private function uniqueEmail(string $firstName, string $lastName, array $domains, array &$usedEmails): string
    {
        $first = Str::slug($firstName, '');
        $last = Str::slug($lastName, '');
        $domain = $this->faker->randomElement($domains);

        $local = $this->faker->randomElement([
            "{$first}.{$last}",
            "{$last}.{$first}",
            "{$first}{$last}",
            substr($first, 0, 1).".{$last}",
            "{$last}{$first}".$this->faker->numberBetween(1, 99),
        ]);

        $email = "{$local}@{$domain}";

        while (isset($usedEmails[$email])) {
            $email = $local.$this->faker->numberBetween(1, 9999)."@{$domain}";
        }

        $usedEmails[$email] = true;

        return $email;
    }

    private function pickSubscriberStatus(): SubscriberStatus
    {
        $roll = $this->faker->numberBetween(1, 100);

        return match (true) {
            $roll <= 84 => SubscriberStatus::Subscribed,
            $roll <= 89 => SubscriberStatus::Unconfirmed,
            $roll <= 96 => SubscriberStatus::Unsubscribed,
            default => SubscriberStatus::Bounced,
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function subscriberAttributes(): array
    {
        $attributes = ['city' => $this->faker->city()];

        if ($this->faker->boolean(45)) {
            $attributes['company'] = $this->faker->company();
        }

        if ($this->faker->boolean(55)) {
            $attributes['orders'] = $this->faker->numberBetween(0, 40);
        }

        if ($this->faker->boolean(35)) {
            $attributes['birthday'] = $this->faker->dateTimeBetween('-70 years', '-18 years')->format('Y-m-d');
        }

        return $attributes;
    }

    /**
     * Put the subscribers on the lists with the consent recorded the way the app does it.
     *
     * @param  array<string, array{model: MailingList, weight: float}>  $lists
     * @param  array<int, array{status: SubscriberStatus, created_at: CarbonImmutable}>  $subscribers
     * @return array<int, list<int>> The subscriber ids by list id.
     */
    private function createMemberships(array $lists, array $subscribers): array
    {
        $sources = [
            ConsentSource::Form->value => 55,
            ConsentSource::Import->value => 25,
            ConsentSource::Api->value => 12,
            ConsentSource::Admin->value => 8,
        ];
        $sourceNames = [
            ConsentSource::Form->value => ['Főoldali űrlap', 'Blog feliratkozó', 'Webshop pénztár', 'Landing oldal'],
            ConsentSource::Import->value => ['ugyfelek-2025.csv', 'webinar-regisztraciok.csv', 'regi-hirlevel.csv'],
            ConsentSource::Api->value => ['Webshop integráció'],
            ConsentSource::Admin->value => ['Admin'],
        ];

        $listMembers = [];
        $rows = [];

        foreach ($subscribers as $subscriberId => $subscriber) {
            $joined = [];

            foreach ($lists as $list) {
                if ($this->faker->randomFloat(3, 0, 1) < $list['weight']) {
                    $joined[] = $list['model'];
                }
            }

            if ($joined === []) {
                $joined[] = $lists['newsletter']['model'];
            }

            foreach ($joined as $list) {
                $source = $this->weightedPick($sources);
                $joinedAt = $subscriber['created_at']->addMinutes($this->faker->numberBetween(0, 600));
                $joinedAt = $joinedAt->greaterThan($this->now) ? $this->now : $joinedAt;
                $viaPerson = in_array($source, [ConsentSource::Form->value, ConsentSource::Api->value], true);
                $isConfirmed = $list->requires_double_opt_in && $subscriber['status'] !== SubscriberStatus::Unconfirmed;
                $confirmedAt = $isConfirmed ? $joinedAt->addMinutes($this->faker->numberBetween(1, 1440)) : null;

                $rows[] = [
                    'mailing_list_id' => $list->id,
                    'subscriber_id' => $subscriberId,
                    'source' => $source,
                    'source_name' => $this->faker->randomElement($sourceNames[$source]),
                    'ip_address' => $viaPerson ? $this->faker->ipv4() : null,
                    'confirmed_at' => $confirmedAt?->format('Y-m-d H:i:s'),
                    'confirmed_ip_address' => $confirmedAt && $viaPerson ? $this->faker->ipv4() : null,
                    'created_at' => $joinedAt->format('Y-m-d H:i:s'),
                    'updated_at' => $joinedAt->format('Y-m-d H:i:s'),
                ];

                $listMembers[$list->id][] = $subscriberId;
            }
        }

        foreach (array_chunk($rows, self::CHUNK_SIZE) as $chunk) {
            DB::table('mailing_list_subscriber')->insert($chunk);
        }

        return $listMembers;
    }

    /**
     * @param  array<string, array{model: MailingList, weight: float}>  $lists
     * @return list<Segment>
     */
    private function createSegments(array $lists): array
    {
        $definitions = [
            ['Budapesti feliratkozók', SegmentMatch::All, [
                ['field' => SegmentField::Attribute->value, 'key' => 'city', 'operator' => SegmentOperator::Equals->value, 'value' => 'Budapest'],
            ]],
            ['Céges ügyfelek', SegmentMatch::All, [
                ['field' => SegmentField::Attribute->value, 'key' => 'company', 'operator' => SegmentOperator::IsSet->value, 'value' => null],
            ]],
            ['Törzsvásárlók', SegmentMatch::Any, [
                ['field' => SegmentField::List->value, 'operator' => SegmentOperator::Member->value, 'value' => $lists['vip']['model']->uuid],
                ['field' => SegmentField::Attribute->value, 'key' => 'orders', 'operator' => SegmentOperator::StartsWith->value, 'value' => '2'],
            ]],
            ['Gmail felhasználók', SegmentMatch::All, [
                ['field' => SegmentField::Email->value, 'operator' => SegmentOperator::Contains->value, 'value' => '@gmail.com'],
            ]],
            ['Hírlevél, de nem vásárló', SegmentMatch::All, [
                ['field' => SegmentField::List->value, 'operator' => SegmentOperator::Member->value, 'value' => $lists['newsletter']['model']->uuid],
                ['field' => SegmentField::List->value, 'operator' => SegmentOperator::NotMember->value, 'value' => $lists['shop']['model']->uuid],
            ]],
            ['Az elmúlt fél évben csatlakozók', SegmentMatch::All, [
                ['field' => SegmentField::CreatedAt->value, 'operator' => SegmentOperator::After->value, 'value' => $this->now->subMonths(6)->format('Y-m-d')],
            ]],
        ];

        return array_map(
            fn (array $definition): Segment => Segment::factory()->withConditions($definition[2])->create([
                'name' => $definition[0],
                'match' => $definition[1],
            ]),
            $definitions,
        );
    }

    /**
     * @return list<EmailLayout>
     */
    private function createLayouts(): array
    {
        $frame = fn (string $background, string $accent): string => '<!DOCTYPE html><html><head><meta charset="utf-8"><style>'
            ."body { margin: 0; background-color: {$background}; font-family: Arial, sans-serif; }"
            .".frame { max-width: 600px; margin: 0 auto; padding: 24px; background-color: #ffffff; border-top: 6px solid {$accent}; }"
            .'</style></head><body><div class="frame">'.EmailLayout::CONTENT_TAG.'</div></body></html>';

        return [
            EmailLayout::factory()->default()->create(['name' => 'Alap', 'html' => $frame('#f4f4f5', '#2563eb')]),
            EmailLayout::factory()->create(['name' => 'Akciós', 'html' => $frame('#fff7ed', '#ea580c')]),
            EmailLayout::factory()->create(['name' => 'Minimalista', 'html' => $frame('#ffffff', '#111827')]),
        ];
    }

    /**
     * @param  list<EmailLayout>  $layouts
     */
    private function createTemplatesAndBlocks(User $admin, array $layouts): void
    {
        $templates = [
            ['Havi hírlevél', 'Az újdonságok összefoglalója.', 'Mi történt ebben a hónapban?'],
            ['Üdvözlő levél', 'Az első levél az új feliratkozóknak.', 'Üdvözlünk a hírlevelünkön!'],
            ['Akciós ajánlat', 'Időkorlátos kedvezmény bejelentése.', 'Csak ma: 20% kedvezmény'],
            ['Webinár meghívó', 'Meghívó az újabb webinárra.', 'Csatlakozz hozzánk a következő webináron'],
            ['Elhagyott kosár', 'Emlékeztető a kosárban hagyott termékekről.', 'Valamit a kosaradban felejtettél'],
            ['Köszönjük a vásárlást', 'Visszaigazolás és kapcsolódó ajánlatok.', 'Köszönjük a rendelésedet!'],
        ];

        foreach ($templates as $index => [$name, $description, $subject]) {
            $template = EmailTemplate::factory()->create([
                'user_id' => $admin->id,
                'email_layout_id' => $layouts[$index % count($layouts)]->id,
                'name' => $name,
                'description' => $description,
                'subject' => $subject,
            ]);

            if ($index % 3 === 2) {
                $template->forceFill([
                    'format' => EmailFormat::Markdown,
                    'body' => "# {$subject}\n\n".$this->faker->paragraph(4),
                    'blocks' => null,
                ])->save();
            }
        }

        foreach (['Aláírás', 'Közösségi média gombok', 'Lábléc jogi szöveggel', 'Értékelés kérése', 'Kapcsolat'] as $name) {
            ReusableBlock::factory()->create(['user_id' => $admin->id, 'name' => $name]);
        }
    }

    /**
     * @param  array<string, array{model: MailingList, weight: float}>  $lists
     */
    private function createSubscriptionForms(array $lists): void
    {
        $forms = [
            ['Főoldali feliratkozás', 'newsletter', 'embedded', 1840],
            ['Blog oldalsáv', 'blog', 'embedded', 960],
            ['Webshop pénztár', 'shop', 'embedded', 3120],
            ['Webinár regisztráció', 'webinar', 'hosted', 410],
            ['VIP jelentkezés', 'vip', 'hosted', 87],
        ];

        foreach ($forms as [$name, $listKey, $type, $submissions]) {
            $form = SubscriptionForm::factory()->create([
                'mailing_list_id' => $lists[$listKey]['model']->id,
                'name' => $name,
                'heading' => $name,
                'submissions_count' => $submissions,
                'collects_names' => $listKey !== 'blog',
            ]);

            if ($type === 'embedded') {
                $form->forceFill(['type' => 'embedded'])->save();
            }
        }
    }

    /**
     * @param  array<string, array{model: MailingList, weight: float}>  $lists
     * @param  array<int, list<int>>  $listMembers
     * @param  array<int, array{status: SubscriberStatus, created_at: CarbonImmutable}>  $subscribers
     * @param  list<Segment>  $segments
     * @param  list<EmailLayout>  $layouts
     */
    private function createCampaigns(array $lists, array $listMembers, array $subscribers, array $segments, array $layouts): void
    {
        $this->nextRecipientId = (int) DB::table('campaign_recipients')->max('id') + 1;
        $this->nextDeliveryId = (int) DB::table('campaign_deliveries')->max('id') + 1;

        $activeLists = array_values(array_filter($lists, fn (array $list): bool => ! $list['model']->is_archived));

        $statuses = array_merge(
            array_fill(0, 24, CampaignStatus::Completed),
            array_fill(0, 9, CampaignStatus::Active),
            array_fill(0, 3, CampaignStatus::Paused),
            array_fill(0, 5, CampaignStatus::Stopped),
            array_fill(0, self::CAMPAIGN_COUNT - 41, CampaignStatus::Draft),
        );
        $statuses = $this->faker->shuffleArray($statuses);

        $names = $this->campaignNames();

        foreach ($statuses as $index => $status) {
            $type = $status === CampaignStatus::Completed || $this->faker->boolean(45) ? CampaignType::Broadcast : CampaignType::Drip;
            $this->createCampaign($names[$index], $type, $status, $activeLists, $listMembers, $subscribers, $segments, $layouts);
        }

        $this->flush();
    }

    /**
     * @return list<string>
     */
    private function campaignNames(): array
    {
        $names = [
            'Üdvözlő sorozat', 'Tavaszi akció', 'Nyári leárazás', 'Őszi újdonságok', 'Black Friday', 'Cyber Monday',
            'Karácsonyi ajándékötletek', 'Szilveszteri meglepetés', 'Újévi fogadalmak', 'Valentin-napi ajánlat',
            'Húsvéti kedvezmények', 'Anyák napi akció', 'Apák napi ajánlat', 'Iskolakezdési kuponok', 'Havi hírlevél – január',
            'Havi hírlevél – február', 'Havi hírlevél – március', 'Havi hírlevél – április', 'Havi hírlevél – május',
            'Havi hírlevél – június', 'Havi hírlevél – július', 'Havi hírlevél – augusztus', 'Havi hírlevél – szeptember',
            'Havi hírlevél – október', 'Havi hírlevél – november', 'Havi hírlevél – december', 'Webinár meghívó: kezdőknek',
            'Webinár meghívó: haladóknak', 'Webinár visszanézhető felvétel', 'Elhagyott kosár emlékeztető', 'Vásárlás utáni köszönő sorozat',
            'Értékelés kérése', 'Visszatérő vásárlók jutalma', 'VIP előzetes hozzáférés', 'Születésnapi kupon',
            'Inaktív feliratkozók visszacsábítása', 'Új termékek bemutatása', 'Ügyfélelégedettségi felmérés', 'Kiszállítási hírek',
            'Hűségprogram indulása', 'Blog cikkek összefoglalója', 'Termékoktató sorozat', 'Esettanulmányok', 'Partnerajánlatok',
            'Év végi összegzés', 'Szezonzáró kiárusítás', 'Hétvégi villámakció', 'Ingyenes szállítás hete', 'Tavaszi nagytakarítás', 'Visszajelzést várunk',
        ];

        return array_slice($names, 0, self::CAMPAIGN_COUNT);
    }

    /**
     * Create one campaign with its emails, and, unless it is a draft, its recipients, deliveries, opens and clicks.
     *
     * @param  list<array{model: MailingList, weight: float}>  $activeLists
     * @param  array<int, list<int>>  $listMembers
     * @param  array<int, array{status: SubscriberStatus, created_at: CarbonImmutable}>  $subscribers
     * @param  list<Segment>  $segments
     * @param  list<EmailLayout>  $layouts
     */
    private function createCampaign(string $name, CampaignType $type, CampaignStatus $status, array $activeLists, array $listMembers, array $subscribers, array $segments, array $layouts): void
    {
        $startedAt = match ($status) {
            CampaignStatus::Draft => null,
            CampaignStatus::Active => $this->now->subDays($this->faker->numberBetween(3, 60)),
            CampaignStatus::Paused => $this->now->subDays($this->faker->numberBetween(10, 40)),
            CampaignStatus::Completed => $this->now->subDays($this->faker->numberBetween(35, 330)),
            CampaignStatus::Stopped => $this->now->subDays($this->faker->numberBetween(20, 200)),
        };

        $pausedAt = $status === CampaignStatus::Paused ? $this->now->subDays($this->faker->numberBetween(1, 7)) : null;
        $stoppedAt = $status === CampaignStatus::Stopped ? $startedAt->addDays($this->faker->numberBetween(1, 6)) : null;
        $cutoff = $pausedAt ?? $stoppedAt ?? $this->now;
        $createdAt = ($startedAt ?? $this->now->subDays($this->faker->numberBetween(1, 30)))->subDays($startedAt ? $this->faker->numberBetween(1, 10) : 0);

        $campaign = Campaign::query()->forceCreate([
            'name' => $name,
            'type' => $type,
            'segment_id' => $this->faker->boolean(20) ? $this->faker->randomElement($segments)->id : null,
            'scheduled_at' => $status === CampaignStatus::Draft && $type === CampaignType::Broadcast && $this->faker->boolean(30)
                ? $this->now->addDays($this->faker->numberBetween(1, 14))
                : null,
            'tracks_opens' => $this->faker->boolean(92),
            'status' => $status,
            'started_at' => $startedAt,
            'paused_at' => $pausedAt,
            'paused_seconds' => 0,
            'stopped_at' => $stoppedAt,
            'created_at' => $createdAt,
            'updated_at' => $pausedAt ?? $stoppedAt ?? $startedAt ?? $createdAt,
        ]);

        /** @var list<array{model: MailingList, weight: float}> $campaignLists */
        $campaignLists = $this->faker->randomElements($activeLists, $this->faker->numberBetween(1, 2));
        $campaign->mailingLists()->attach(array_map(fn (array $list): int => $list['model']->id, $campaignLists));

        $emails = $this->createCampaignEmails($campaign, $type, $status, $startedAt, $cutoff, $layouts);

        if ($status === CampaignStatus::Draft) {
            return;
        }

        $lastSentAt = $this->createRecipientsAndDeliveries($campaign, $type, $status, $startedAt, $cutoff, $emails, $campaignLists, $listMembers, $subscribers);

        if ($status === CampaignStatus::Completed) {
            $campaign->forceFill(['completed_at' => $lastSentAt ?? $startedAt, 'updated_at' => $lastSentAt ?? $startedAt])->save();
        }
    }

    /**
     * @param  list<EmailLayout>  $layouts
     * @return list<array{model: CampaignEmail, offset: int}> The emails with the seconds of their wait from the start.
     */
    private function createCampaignEmails(Campaign $campaign, CampaignType $type, CampaignStatus $status, ?CarbonImmutable $startedAt, CarbonImmutable $cutoff, array $layouts): array
    {
        $count = $type === CampaignType::Broadcast ? $this->faker->numberBetween(1, 3) : $this->faker->numberBetween(3, 6);
        $emails = [];
        $offset = 0;

        for ($position = 1; $position <= $count; $position++) {
            if ($position === 1) {
                [$delayValue, $delayUnit] = [0, DelayUnit::Minutes];
            } elseif ($this->faker->boolean(25)) {
                [$delayValue, $delayUnit] = [$this->faker->numberBetween(6, 36), DelayUnit::Hours];
            } else {
                [$delayValue, $delayUnit] = [$this->faker->numberBetween(1, 5), DelayUnit::Days];
            }

            $offset += $delayValue * match ($delayUnit) {
                DelayUnit::Minutes => 60,
                DelayUnit::Hours => 3600,
                DelayUnit::Days => 86400,
            };

            $isBlocks = $this->faker->boolean(40);
            $attributes = [
                'campaign_id' => $campaign->id,
                'position' => $position,
                'subject' => $this->emailSubject(),
                'format' => $isBlocks ? EmailFormat::Blocks : EmailFormat::Markdown,
                'body' => $isBlocks ? '' : '# '.$this->faker->sentence(4)."\n\n".implode("\n\n", array_map(fn (): string => $this->faker->paragraph(), range(1, 3))),
                'blocks' => $isBlocks ? $this->blocks() : null,
                'email_layout_id' => $this->faker->boolean(80) ? $this->faker->randomElement($layouts)->id : null,
                'delay_value' => $delayValue,
                'delay_unit' => $delayUnit,
                'created_at' => $campaign->created_at,
                'updated_at' => $campaign->created_at,
            ];

            if ($position === 1 && $type === CampaignType::Broadcast && $this->faker->boolean(35)) {
                $attributes = [...$attributes, ...$this->subjectTest($attributes['subject'], $startedAt, $cutoff)];
            }

            $emails[] = ['model' => CampaignEmail::query()->forceCreate($attributes), 'offset' => $offset];
        }

        return $emails;
    }

    private function emailSubject(): string
    {
        return $this->faker->randomElement([
            'Ezt látnod kell!', 'Újdonságok a hónapból', 'Csak neked: különleges ajánlat', 'Nem akarjuk, hogy lemaradj',
            'Utolsó nap: ne hagyd ki', 'Köszönjük, hogy velünk vagy', 'Mit tanultunk idén?', 'Három tipp a sikerhez',
            'Meglepetés a postaládádban', 'Hamarosan lejár az ajánlat', 'Így használd ki a legtöbbet', 'Kérdésed van? Válaszolunk',
        ]).' '.$this->faker->randomElement(['🎉', '🚀', '💡', '🔥', '✨', '']);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function blocks(): array
    {
        return [
            ['id' => 'b1', 'type' => 'heading', 'text' => $this->faker->sentence(4), 'level' => 1, 'align' => 'left'],
            ['id' => 'b2', 'type' => 'text', 'text' => $this->faker->paragraph(3), 'align' => 'left'],
            ['id' => 'b3', 'type' => 'button', 'label' => 'Megnézem', 'url' => 'https://example.com/ajanlat', 'align' => 'center'],
        ];
    }

    /**
     * The columns of an A/B test of the subject, with the winner chosen once the test has run its course.
     *
     * @return array<string, mixed>
     */
    private function subjectTest(string $subject, ?CarbonImmutable $startedAt, CarbonImmutable $cutoff): array
    {
        $hours = $this->faker->randomElement([2, 4, 8, 24]);
        $variantCount = $this->faker->numberBetween(1, 2);
        $isDecided = $startedAt !== null && $startedAt->addHours($hours)->lessThanOrEqualTo($cutoff);

        return [
            'alternative_subjects' => array_map(fn (): string => $this->emailSubject(), range(1, $variantCount)),
            'subject_test_percentage' => $this->faker->randomElement([20, 30, 40, 50]),
            'subject_test_hours' => $hours,
            'subject_test_metric' => $this->faker->randomElement(SubjectTestMetric::cases()),
            'winning_subject_variant' => $isDecided ? $this->faker->numberBetween(0, $variantCount) : null,
            'subject_winner_chosen_at' => $isDecided ? $startedAt->addHours($hours) : null,
        ];
    }

    /**
     * Enroll a share of the lists' subscribers and play their way through the sequence up to the cutoff.
     *
     * @param  list<array{model: CampaignEmail, offset: int}>  $emails
     * @param  list<array{model: MailingList, weight: float}>  $campaignLists
     * @param  array<int, list<int>>  $listMembers
     * @param  array<int, array{status: SubscriberStatus, created_at: CarbonImmutable}>  $subscribers
     * @return CarbonImmutable|null When the last email went out.
     */
    private function createRecipientsAndDeliveries(Campaign $campaign, CampaignType $type, CampaignStatus $status, CarbonImmutable $startedAt, CarbonImmutable $cutoff, array $emails, array $campaignLists, array $listMembers, array $subscribers): ?CarbonImmutable
    {
        $pool = [];

        foreach ($campaignLists as $list) {
            foreach ($listMembers[$list['model']->id] ?? [] as $subscriberId) {
                $pool[$subscriberId] = true;
            }
        }

        $candidates = array_values(array_filter(
            array_keys($pool),
            fn (int $subscriberId): bool => $subscribers[$subscriberId]['status'] !== SubscriberStatus::Unconfirmed
                && $subscribers[$subscriberId]['created_at']->lessThan($cutoff),
        ));

        $recipientIds = $this->faker->randomElements($candidates, min(count($candidates), $this->faker->numberBetween(300, 1500)));

        $openRate = $this->faker->randomFloat(3, 0.18, 0.5);
        $clickRate = $this->faker->randomFloat(3, 0.1, 0.3);
        $urls = ['https://example.com/ajanlat', 'https://example.com/termekek', 'https://example.com/blog/'.Str::slug($campaign->name)];
        $firstSentAt = [];
        $lastSentAt = null;

        foreach ($recipientIds as $subscriberId) {
            $subscriber = $subscribers[$subscriberId];
            $enrolledAt = $type === CampaignType::Broadcast || $subscriber['created_at']->lessThan($startedAt)
                ? $startedAt
                : $subscriber['created_at'];
            $dropsOut = $subscriber['status'] !== SubscriberStatus::Subscribed;
            $maxSteps = $dropsOut ? $this->faker->numberBetween(0, count($emails)) : count($emails);

            $sentSteps = [];

            foreach ($emails as $step => $email) {
                $jitter = $this->faker->numberBetween(0, $type === CampaignType::Broadcast ? 1200 : 300);
                $sendAt = $enrolledAt->addSeconds($email['offset'] + $jitter);

                if ($step >= $maxSteps || $sendAt->greaterThan($cutoff)) {
                    break;
                }

                $sentSteps[$step] = $sendAt;
            }

            $progress = count($sentSteps);
            $lastSent = $progress > 0 ? $sentSteps[$progress - 1] : null;
            $recipientStatus = match (true) {
                $progress === count($emails) => CampaignRecipientStatus::Completed,
                $dropsOut => CampaignRecipientStatus::Cancelled,
                $status === CampaignStatus::Stopped => CampaignRecipientStatus::Stopped,
                default => CampaignRecipientStatus::Active,
            };
            $isFinished = $recipientStatus !== CampaignRecipientStatus::Active;
            $nextEmail = $recipientStatus === CampaignRecipientStatus::Active ? $emails[$progress] : null;

            $recipientId = $this->nextRecipientId++;

            $this->buffer('campaign_recipients', [
                'id' => $recipientId,
                'campaign_id' => $campaign->id,
                'subscriber_id' => $subscriberId,
                'status' => $recipientStatus->value,
                'next_campaign_email_id' => $nextEmail['model']->id ?? null,
                'next_send_at' => $nextEmail ? $enrolledAt->addSeconds($nextEmail['offset'])->format('Y-m-d H:i:s') : null,
                'queued_at' => null,
                'awaits_subject_winner' => false,
                'waiting_since' => ($lastSent ?? $enrolledAt)->format('Y-m-d H:i:s'),
                'last_sent_at' => $lastSent?->format('Y-m-d H:i:s'),
                'finished_at' => $isFinished ? ($lastSent ?? $campaign->stopped_at ?? $enrolledAt)->format('Y-m-d H:i:s') : null,
                'created_at' => $enrolledAt->format('Y-m-d H:i:s'),
                'updated_at' => ($lastSent ?? $enrolledAt)->format('Y-m-d H:i:s'),
            ]);

            foreach ($sentSteps as $step => $sentAt) {
                $email = $emails[$step]['model'];
                $firstSentAt[$email->id] = min($firstSentAt[$email->id] ?? $sentAt->getTimestamp(), $sentAt->getTimestamp());
                $lastSentAt = $lastSentAt === null || $sentAt->greaterThan($lastSentAt) ? $sentAt : $lastSentAt;

                $this->createDelivery($campaign, $email, $recipientId, $sentAt, $step, $openRate, $clickRate, $urls);
            }
        }

        $this->flush();

        foreach ($emails as $email) {
            if (isset($firstSentAt[$email['model']->id])) {
                $email['model']->forceFill(['dispatched_at' => CarbonImmutable::createFromTimestamp($firstSentAt[$email['model']->id])])->save();
            }
        }

        return $lastSentAt;
    }

    /**
     * @param  list<string>  $urls
     */
    private function createDelivery(Campaign $campaign, CampaignEmail $email, int $recipientId, CarbonImmutable $sentAt, int $step, float $openRate, float $clickRate, array $urls): void
    {
        $deliveryId = $this->nextDeliveryId++;
        $variants = $email->subjectVariants();
        $variant = null;

        if ($email->subject_test_percentage !== null) {
            $variant = $email->winning_subject_variant !== null && ! $this->faker->boolean($email->subject_test_percentage)
                ? $email->winning_subject_variant
                : $this->faker->numberBetween(0, count($variants) - 1);
        }

        $failed = $this->faker->boolean(1);
        $openedAt = null;
        $openCount = 0;
        $clickedAt = null;
        $clickCount = 0;

        if (! $failed) {
            $opens = $campaign->tracks_opens && $this->faker->randomFloat(3, 0, 1) < $openRate * (0.92 ** $step);
            $clicks = $this->faker->randomFloat(3, 0, 1) < ($opens ? $clickRate : $clickRate / 5);

            if ($opens) {
                $openedAt = $sentAt->addSeconds($this->exponential(1250) + 20);
                $openCount = 1 + $this->exponential(0.7);
            }

            if ($clicks) {
                $clickedAt = ($openedAt ?? $sentAt)->addSeconds($this->faker->numberBetween(5, 3600));
                $clickCount = $this->faker->numberBetween(1, 3);
            }

            $openedAt = $openedAt?->greaterThan($this->now) ? $this->now : $openedAt;
            $clickedAt = $clickedAt?->greaterThan($this->now) ? $this->now : $clickedAt;
        }

        $this->buffer('campaign_deliveries', [
            'id' => $deliveryId,
            'campaign_id' => $campaign->id,
            'campaign_recipient_id' => $recipientId,
            'campaign_email_id' => $email->id,
            'subject' => $variants[$variant ?? 0],
            'subject_variant' => $variant,
            'status' => ($failed ? CampaignDeliveryStatus::Failed : CampaignDeliveryStatus::Sent)->value,
            'error' => $failed ? $this->faker->randomElement(['Connection timed out', 'Mailbox unavailable', 'Too many requests']) : null,
            'sent_at' => $sentAt->format('Y-m-d H:i:s'),
            'opened_at' => $openedAt?->format('Y-m-d H:i:s'),
            'open_count' => $openCount,
            'clicked_at' => $clickedAt?->format('Y-m-d H:i:s'),
            'click_count' => $clickCount,
            'created_at' => $sentAt->format('Y-m-d H:i:s'),
            'updated_at' => ($clickedAt ?? $openedAt ?? $sentAt)->format('Y-m-d H:i:s'),
        ]);

        for ($click = 0; $click < $clickCount; $click++) {
            $this->buffer('campaign_clicks', [
                'campaign_id' => $campaign->id,
                'campaign_delivery_id' => $deliveryId,
                'url' => $this->faker->randomElement($urls),
                'clicked_at' => $clickedAt->addMinutes($click * $this->faker->numberBetween(1, 90))->format('Y-m-d H:i:s'),
            ]);
        }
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
     * Insert the rows waiting in the buffers, parents first: the deliveries point to the recipients, the clicks to the deliveries.
     */
    private function flush(): void
    {
        foreach (['campaign_recipients', 'campaign_deliveries', 'campaign_clicks'] as $table) {
            if (! empty($this->buffers[$table])) {
                DB::table($table)->insert($this->buffers[$table]);
            }

            $this->buffers[$table] = [];
        }
    }

    /**
     * Report the bounces of the bounced subscribers, the complaints of some who unsubscribed and the soft bounces
     * counted on subscribers who are still on.
     *
     * @param  array<int, array{status: SubscriberStatus, created_at: CarbonImmutable}>  $subscribers
     */
    private function createBounceEvents(array $subscribers): void
    {
        $emails = DB::table('subscribers')->pluck('email', 'id');
        $softCounts = DB::table('subscribers')->where('soft_bounce_count', '>', 0)->pluck('soft_bounce_count', 'id');
        $rows = [];

        $addEvent = function (int $subscriberId, BounceType $type, string $reason) use (&$rows, $subscribers, $emails): void {
            $occurredAt = $subscribers[$subscriberId]['created_at']->addSeconds(
                $this->faker->numberBetween(3600, max(3601, (int) $subscribers[$subscriberId]['created_at']->diffInSeconds($this->now))),
            );

            $rows[] = [
                'subscriber_id' => $subscriberId,
                'provider' => BounceProvider::Ses->value,
                'provider_event_id' => (string) Str::uuid(),
                'type' => $type->value,
                'email' => $emails[$subscriberId],
                'reason' => $reason,
                'occurred_at' => $occurredAt->format('Y-m-d H:i:s'),
                'created_at' => $occurredAt->format('Y-m-d H:i:s'),
                'updated_at' => $occurredAt->format('Y-m-d H:i:s'),
            ];
        };

        foreach ($subscribers as $subscriberId => $subscriber) {
            if ($subscriber['status'] === SubscriberStatus::Bounced) {
                if ($this->faker->boolean(75)) {
                    $addEvent($subscriberId, BounceType::Hard, 'smtp; 550 5.1.1 user unknown');
                } else {
                    foreach (range(1, 3) as $ignored) {
                        $addEvent($subscriberId, BounceType::Soft, 'smtp; 452 4.2.2 mailbox full');
                    }
                }
            } elseif ($subscriber['status'] === SubscriberStatus::Unsubscribed && $this->faker->boolean(12)) {
                $addEvent($subscriberId, BounceType::Complaint, 'abuse');
            }
        }

        foreach ($softCounts as $subscriberId => $count) {
            foreach (range(1, (int) $count) as $ignored) {
                $addEvent((int) $subscriberId, BounceType::Soft, 'smtp; 452 4.2.2 mailbox full');
            }
        }

        foreach (array_chunk($rows, self::CHUNK_SIZE) as $chunk) {
            DB::table('bounce_events')->insert($chunk);
        }
    }

    /**
     * @param  array<string, array{model: MailingList, weight: float}>  $lists
     */
    private function createImports(User $admin, array $lists): void
    {
        $imports = [
            ['ugyfelek-2025.csv', 'customers', 4200, 3950, 180, 60, 10],
            ['webinar-regisztraciok.csv', 'webinar', 1300, 1210, 0, 85, 5],
            ['regi-hirlevel.csv', 'old', 2600, 2380, 120, 90, 10],
            ['vip-lista.csv', 'vip', 640, 600, 30, 8, 2],
            ['webshop-vasarlok.csv', 'shop', 3100, 2750, 260, 70, 20],
        ];

        foreach ($imports as $index => [$fileName, $listKey, $total, $created, $updated, $skipped, $failed]) {
            $finishedAt = $this->now->subDays(($index + 1) * 40);

            SubscriberImport::factory()->completed()->create([
                'user_id' => $admin->id,
                'ip_address' => $this->faker->ipv4(),
                'file_name' => $fileName,
                'mailing_list_ids' => [$lists[$listKey]['model']->id],
                'total_rows' => $total,
                'processed_rows' => $total,
                'created_count' => $created,
                'updated_count' => $updated,
                'skipped_count' => $skipped,
                'failed_count' => $failed,
                'started_at' => $finishedAt->subMinutes(3),
                'finished_at' => $finishedAt,
                'created_at' => $finishedAt->subMinutes(5),
                'updated_at' => $finishedAt,
            ]);
        }
    }

    private function createWebhooks(): void
    {
        $webhooks = [
            Webhook::factory()->create(['name' => 'CRM szinkron']),
            Webhook::factory()->forEvents(WebhookEvent::SubscriberCreated, WebhookEvent::SubscriberUnsubscribed)->create(['name' => 'Slack értesítő']),
            Webhook::factory()->inactive()->forEvents(WebhookEvent::CampaignStarted, WebhookEvent::CampaignCompleted)->create(['name' => 'Régi riport (kikapcsolva)']),
        ];

        foreach ($webhooks as $webhook) {
            foreach (range(1, 25) as $ignored) {
                $createdAt = $this->now->subMinutes($this->faker->numberBetween(5, 60 * 24 * 30));
                $status = $this->faker->randomElement([
                    WebhookDeliveryStatus::Succeeded, WebhookDeliveryStatus::Succeeded, WebhookDeliveryStatus::Succeeded,
                    WebhookDeliveryStatus::Failed,
                ]);
                $succeeded = $status === WebhookDeliveryStatus::Succeeded;
                $event = $this->faker->randomElement($webhook->events);

                WebhookDelivery::factory()->create([
                    'webhook_id' => $webhook->id,
                    'event' => $event,
                    'payload' => ['event' => $event, 'data' => ['email' => $this->faker->safeEmail()]],
                    'status' => $status,
                    'attempts' => $succeeded ? 1 : 3,
                    'response_status' => $succeeded ? 200 : 500,
                    'error' => $succeeded ? null : 'Server error',
                    'delivered_at' => $succeeded ? $createdAt->addSeconds(1) : null,
                    'created_at' => $createdAt,
                    'updated_at' => $createdAt,
                ]);
            }
        }
    }

    private function createApiTokens(User $admin): void
    {
        ApiToken::factory()->for($admin)->create([
            'name' => 'Webshop integráció',
            'last_used_at' => $this->now->subMinutes(12),
        ]);

        ApiToken::factory()->for($admin)->create([
            'name' => 'CRM szinkron',
            'last_used_at' => $this->now->subDays(3),
            'expires_at' => $this->now->addMonths(6),
        ]);
    }

    /**
     * A random whole number with an exponential distribution around the mean: many small values, a few large ones.
     */
    private function exponential(float $mean): int
    {
        return (int) (-log(1 - $this->faker->randomFloat(6, 0, 0.999999)) * $mean);
    }

    /**
     * @param  array<string, int>  $weights
     */
    private function weightedPick(array $weights): string
    {
        $roll = $this->faker->numberBetween(1, array_sum($weights));

        foreach ($weights as $key => $weight) {
            $roll -= $weight;

            if ($roll <= 0) {
                return (string) $key;
            }
        }

        return (string) array_key_first($weights);
    }
}
