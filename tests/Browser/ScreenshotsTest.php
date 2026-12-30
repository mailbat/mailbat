<?php

use App\Enums\CampaignDeliveryStatus;
use App\Enums\CampaignRecipientStatus;
use App\Enums\CampaignStatus;
use App\Enums\CampaignType;
use App\Enums\DelayUnit;
use App\Enums\EmailFormat;
use App\Enums\SubjectTestMetric;
use App\Enums\SubscriberStatus;
use App\Models\Campaign;
use App\Models\CampaignEmail;
use App\Models\EmailTemplate;
use App\Models\MailingList;
use App\Models\Subscriber;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;

/*
|--------------------------------------------------------------------------
| Screenshots for the presentation website
|--------------------------------------------------------------------------
|
| Run with: vendor/bin/pest tests/Browser
| The README images only: vendor/bin/pest tests/Browser --filter="readme screenshot"
|
| The pages are opened in an English interface with English demo content, and the screenshots are saved to
| tests/Browser/Screenshots. The data is made up here (not by the factories' faker, which follows APP_FAKER_LOCALE).
|
*/

/**
 * Fill the database with the English demo data the screenshots show.
 */
function seedScreenshotData(): void
{
    mt_srand(2026);

    $lists = collect([
        ['Newsletter', 'Our monthly product news and tips.', 0.8],
        ['Customers', 'Everyone who has bought from us at least once.', 0.45],
        ['Webinar attendees', 'People who registered for our webinars.', 0.25],
        ['Blog followers', 'Get notified about every new article.', 0.3],
    ])->map(fn (array $row): array => [MailingList::factory()->create(['name' => $row[0], 'description' => $row[1]]), $row[2]]);

    $firstNames = ['Olivia', 'Liam', 'Emma', 'Noah', 'Ava', 'Ethan', 'Sophia', 'Mason', 'Isabella', 'Lucas', 'Mia', 'Henry', 'Charlotte', 'Jack', 'Amelia', 'Oliver', 'Harper', 'James', 'Evelyn', 'Daniel', 'Grace', 'Samuel', 'Chloe', 'Owen'];
    $lastNames = ['Anderson', 'Bennett', 'Carter', 'Davies', 'Edwards', 'Fletcher', 'Grant', 'Hughes', 'Irving', 'Jenkins', 'Keller', 'Lawson', 'Morgan', 'Nolan', 'Owens', 'Parker', 'Quinn', 'Reynolds', 'Spencer', 'Turner'];
    $cities = ['London', 'Manchester', 'Dublin', 'New York', 'Austin', 'Toronto', 'Sydney', 'Seattle', 'Chicago', 'Boston'];
    $companies = ['Northwind Studio', 'Bright Labs', 'Harbor & Co.', 'Pinecone Digital', 'Lumen Works', 'Bluebird Media', 'Redwood Analytics', 'Summit Goods'];
    $domains = ['gmail.com', 'outlook.com', 'icloud.com', 'yahoo.com', 'proton.me'];

    $subscribers = collect();

    for ($index = 0; $index < 72; $index++) {
        $first = $firstNames[$index % count($firstNames)];
        $last = $lastNames[intdiv($index, 3) % count($lastNames)];

        $status = match (true) {
            $index % 17 === 5 => SubscriberStatus::Unconfirmed,
            $index % 23 === 7 => SubscriberStatus::Unsubscribed,
            $index % 29 === 11 => SubscriberStatus::Bounced,
            default => SubscriberStatus::Subscribed,
        };

        $subscriber = Subscriber::factory()->create([
            'first_name' => $first,
            'last_name' => $last,
            'email' => strtolower("{$first}.{$last}").($index > 40 ? $index : '').'@'.$domains[$index % count($domains)],
            'status' => $status,
            'attributes' => ['city' => $cities[$index % count($cities)], 'company' => $companies[$index % count($companies)]],
            'created_at' => now()->subDays(mt_rand(0, 75))->subMinutes(mt_rand(0, 1400)),
        ]);

        $subscribers->push($subscriber);

        foreach ($lists as [$list, $weight]) {
            if (mt_rand(0, 100) / 100 < $weight || $index % 4 === 0 && $list->name === 'Newsletter') {
                $subscriber->mailingLists()->attach($list->id, [
                    'source' => 'form',
                    'source_name' => 'Homepage form',
                    'confirmed_at' => $subscriber->created_at,
                ]);
            }
        }
    }

    $recipients = $subscribers->where('status', SubscriberStatus::Subscribed)->values();
    $clickedUrls = ['https://acme.example/pricing', 'https://acme.example/blog/weekly-reports', 'https://acme.example/getting-started', 'https://acme.example/webinars', 'https://acme.example/shop/gift-cards'];

    $welcome = campaignWithEmailsForScreenshots('Welcome series', CampaignType::Drip, CampaignStatus::Active, now()->subDays(12), $lists->first()[0], [
        ['Welcome to Acme Studio: here is what to expect', 0, DelayUnit::Minutes, 'Thanks for joining us! Over the next week we will show you around and share a few tips to get started.'],
        ['Getting started: your first three steps', 2, DelayUnit::Days, 'Create your first project, invite a teammate and connect your tools. It takes less than ten minutes.'],
        ['How our customers save five hours a week', 3, DelayUnit::Days, 'Teams like Northwind Studio automated their weekly reports. Here is how they did it.'],
        ['A quick question for you', 4, DelayUnit::Days, 'What is the one thing you would like to get done with Acme Studio? Just hit reply and tell us.'],
        ['Your 10% welcome offer ends soon', 3, DelayUnit::Days, 'Your welcome discount is waiting. Use it before the end of the week on any plan.'],
    ]);

    $welcome->emails()->where('position', 4)->update([
        'alternative_subjects' => json_encode(['Can we ask you something?']),
        'subject_test_percentage' => 20,
        'subject_test_hours' => 24,
        'subject_test_metric' => SubjectTestMetric::Opens->value,
    ]);

    $campaigns = [
        [$welcome, now()->subDays(12), 5],
        [campaignWithEmailsForScreenshots('Holiday gift guide', CampaignType::Broadcast, CampaignStatus::Active, now()->subDays(5), $lists->get(1)[0], [
            ['Our 2026 holiday gift guide is here', 0, DelayUnit::Minutes, 'Find the perfect present for everyone on your list, with free delivery until December 20.'],
        ]), now()->subDays(5), 1],
        [campaignWithEmailsForScreenshots('Black Friday early access', CampaignType::Broadcast, CampaignStatus::Completed, now()->subDays(26), $lists->first()[0], [
            ['Early access: Black Friday starts tonight', 0, DelayUnit::Minutes, 'Newsletter subscribers shop first. Our biggest sale of the year opens tonight at 8 pm.'],
        ], completed: true), now()->subDays(26), 1],
        [campaignWithEmailsForScreenshots('Product tips', CampaignType::Drip, CampaignStatus::Paused, now()->subDays(20), $lists->get(2)[0], [
            ['Three shortcuts you will use every day', 0, DelayUnit::Minutes, 'Work faster with these three keyboard shortcuts our power users love.'],
            ['Automations explained in five minutes', 4, DelayUnit::Days, 'Set it up once and let it run: a short guide to your first automation.'],
        ]), now()->subDays(20), 2],
    ];

    campaignWithEmailsForScreenshots('New Year resolutions', CampaignType::Broadcast, CampaignStatus::Draft, null, $lists->first()[0], [
        ['Make 2027 your best year yet', 0, DelayUnit::Minutes, 'Start the year with a plan. Here are five ideas to grow your list in 2027.'],
    ]);

    foreach ($campaigns as [$campaign, $startedAt, $emailCount]) {
        $emails = $campaign->emails()->orderBy('position')->get();

        foreach ($recipients->take(min($recipients->count(), 38 + mt_rand(0, 8))) as $subscriber) {
            $recipientId = DB::table('campaign_recipients')->insertGetId([
                'campaign_id' => $campaign->id,
                'subscriber_id' => $subscriber->id,
                'status' => CampaignRecipientStatus::Active->value,
                'waiting_since' => $startedAt,
                'created_at' => $startedAt,
                'updated_at' => $startedAt,
            ]);

            foreach ($emails->take($emailCount) as $email) {
                $sentAt = Carbon::parse($startedAt)->addDays($email->position * 1.5 + mt_rand(0, 10) / 10);

                if ($sentAt->isFuture()) {
                    continue;
                }

                $failed = mt_rand(1, 100) <= 3;
                $opened = ! $failed && mt_rand(1, 100) <= 46;
                $clicked = $opened && mt_rand(1, 100) <= 28;
                $clickCount = $clicked ? mt_rand(1, 2) : 0;

                // The A/B tested subject: the recipients get the variants in turns.
                $subjects = [$email->subject, ...($email->alternative_subjects ?? [])];
                $subjectVariant = count($subjects) > 1 ? $recipientId % count($subjects) : null;

                $deliveryId = DB::table('campaign_deliveries')->insertGetId([
                    'campaign_id' => $campaign->id,
                    'campaign_recipient_id' => $recipientId,
                    'campaign_email_id' => $email->id,
                    'subject' => $subjects[$subjectVariant ?? 0],
                    'subject_variant' => $subjectVariant,
                    'status' => ($failed ? CampaignDeliveryStatus::Failed : CampaignDeliveryStatus::Sent)->value,
                    'error' => $failed ? 'Mailbox unavailable' : null,
                    'sent_at' => $sentAt,
                    'opened_at' => $opened ? $sentAt->copy()->addMinutes(mt_rand(3, 2000)) : null,
                    'open_count' => $opened ? mt_rand(1, 3) : 0,
                    'clicked_at' => $clicked ? $sentAt->copy()->addMinutes(mt_rand(5, 2400)) : null,
                    'click_count' => $clickCount,
                    'created_at' => $sentAt,
                    'updated_at' => $sentAt,
                ]);

                for ($click = 0; $click < $clickCount; $click++) {
                    DB::table('campaign_clicks')->insert([
                        'campaign_id' => $campaign->id,
                        'campaign_delivery_id' => $deliveryId,
                        'url' => $clickedUrls[min(mt_rand(0, count($clickedUrls) - 1), mt_rand(0, count($clickedUrls) - 1))],
                        'clicked_at' => $sentAt->copy()->addMinutes(mt_rand(5, 2400)),
                    ]);
                }
            }
        }
    }

    foreach ([
        ['Monthly newsletter', 'A tidy digest of news, tips and one featured story.', 'Your monthly update from Acme Studio'],
        ['Product launch', 'Announce a new product with a hero section and a call to action.', 'Introducing something new'],
        ['Abandoned cart reminder', 'A friendly nudge for customers who left items behind.', 'You left something in your cart'],
        ['Event invitation', 'Invite your audience to a webinar or an in-person event.', 'You are invited: join us live'],
    ] as [$name, $description, $subject]) {
        EmailTemplate::factory()->create([
            'name' => $name,
            'description' => $description,
            'subject' => $subject,
            'blocks' => [
                ['id' => 'b1', 'type' => 'heading', 'text' => $subject, 'level' => 1, 'align' => 'left'],
                ['id' => 'b2', 'type' => 'text', 'text' => 'Write your message here.', 'align' => 'left'],
                ['id' => 'b3', 'type' => 'button', 'label' => 'Learn more', 'url' => 'https://example.com', 'align' => 'center'],
            ],
        ]);
    }
}

/**
 * Create a campaign with the emails (subject, wait, unit) and the lists to send them to.
 *
 * @param  list<array{0: string, 1: int, 2: DelayUnit, 3: string}>  $emails
 */
function campaignWithEmailsForScreenshots(string $name, CampaignType $type, CampaignStatus $status, ?CarbonInterface $startedAt, MailingList $list, array $emails, bool $completed = false): Campaign
{
    $campaign = Campaign::factory()->create([
        'name' => $name,
        'type' => $type,
        'status' => $status,
        'started_at' => $startedAt,
        'completed_at' => $completed ? $startedAt?->copy()->addDay() : null,
        'paused_at' => $status === CampaignStatus::Paused ? now()->subDays(2) : null,
    ]);

    $campaign->mailingLists()->attach($list->id);

    foreach ($emails as $index => [$subject, $value, $unit, $text]) {
        CampaignEmail::factory()->blocks([
            ['id' => 'b1', 'type' => 'text', 'text' => $text, 'align' => 'left'],
            ['id' => 'b2', 'type' => 'button', 'label' => 'Read more', 'url' => 'https://example.com', 'align' => 'center'],
        ])->create([
            'campaign_id' => $campaign->id,
            'position' => $index + 1,
            'subject' => $subject,
            'format' => EmailFormat::Blocks,
            'delay_value' => $value,
            'delay_unit' => $unit,
            'dispatched_at' => $type === CampaignType::Broadcast && $startedAt ? $startedAt : null,
        ]);
    }

    return $campaign;
}

beforeEach(function () {
    Mail::fake();

    seedScreenshotData();

    $this->actingAs(superAdmin(['name' => 'Alex Morgan', 'email' => 'alex@acme.example', 'locale' => 'en']));
});

/**
 * Open the page in the light or the dark color scheme.
 */
function visitInColorScheme(string $url, string $colorScheme): mixed
{
    $page = visit($url);

    return $colorScheme === 'dark' ? $page->inDarkMode() : $page->inLightMode();
}

foreach (['light', 'dark'] as $colorScheme) {
    test("readme screenshot: dashboard ({$colorScheme})", function () use ($colorScheme) {
        visitInColorScheme(route('dashboard'), $colorScheme)
            ->resize(1440, 1000)
            ->assertSee('Dashboard')
            ->wait(1)
            ->screenshot(fullPage: false, filename: "readme-dashboard-{$colorScheme}");

        $readmeImage = base_path("docs/images/dashboard-{$colorScheme}.png");

        File::ensureDirectoryExists(dirname($readmeImage));
        File::copy(base_path("tests/Browser/Screenshots/readme-dashboard-{$colorScheme}.png"), $readmeImage);

        expect($readmeImage)->toBeFile();
    });

    test("screenshot: dashboard ({$colorScheme})", function () use ($colorScheme) {
        visitInColorScheme(route('dashboard'), $colorScheme)
            ->resize(1440, 1000)
            ->assertSee('Dashboard')
            ->wait(1)
            ->screenshot(fullPage: false, filename: "dashboard-{$colorScheme}");
    });

    test("screenshot: subscribers ({$colorScheme})", function () use ($colorScheme) {
        visitInColorScheme(route('subscribers.index'), $colorScheme)
            ->resize(1440, 900)
            ->assertSee('Subscribers')
            ->wait(1)
            ->screenshot(fullPage: false, filename: "subscribers-{$colorScheme}");
    });

    test("screenshot: campaign email sequence ({$colorScheme})", function () use ($colorScheme) {
        $campaign = Campaign::where('name', 'Welcome series')->firstOrFail();

        visitInColorScheme(route('campaigns.show', $campaign), $colorScheme)
            ->resize(1440, 1520)
            ->assertSee('Welcome series')
            ->wait(1)
            ->screenshot(fullPage: false, filename: "campaign-email-sequence-{$colorScheme}");
    });

    test("screenshot: campaign statistics ({$colorScheme})", function () use ($colorScheme) {
        $campaign = Campaign::where('name', 'Welcome series')->firstOrFail();

        visitInColorScheme(route('campaigns.stats', $campaign), $colorScheme)
            ->resize(1440, 1870)
            ->assertSee(__('campaigns.stats.funnel'))
            ->wait(1)
            ->screenshot(fullPage: false, filename: "campaign-statistics-{$colorScheme}");
    });

    test("screenshot: template library ({$colorScheme})", function () use ($colorScheme) {
        visitInColorScheme(route('email-templates.index'), $colorScheme)
            ->resize(1440, 1440)
            ->assertSee('Monthly newsletter')
            ->wait(2)
            ->screenshot(fullPage: false, filename: "template-library-{$colorScheme}");
    });
}
