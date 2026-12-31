<?php

namespace App\Models;

use App\Enums\CampaignDeliveryStatus;
use App\Enums\CampaignRecipientStatus;
use App\Enums\CampaignType;
use App\Enums\DelayUnit;
use App\Enums\EmailFormat;
use App\Enums\SubjectTestMetric;
use App\Mail\EmailContent;
use Carbon\CarbonInterface;
use Database\Factories\CampaignEmailFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * One email of a campaign. It is sent after its delay: the first one counted from the start of the campaign,
 * every other one from the email before it.
 *
 * Its subject can be A/B tested: the alternative subjects are the variants B, C… besides the subject (A). Without a
 * test percentage every recipient gets one of the variants, chosen by their id, so the variants can be compared in the
 * statistics. With one (only in a broadcast) the variants first go out to that share of the recipients; the others
 * wait until the test hours are over, then get the variant that did best by the test metric.
 *
 * @property int $id
 * @property int $campaign_id
 * @property int $position
 * @property string $subject
 * @property list<string>|null $alternative_subjects The subjects tested against the subject (variants B, C…).
 * @property int|null $subject_test_percentage The share of a broadcast's recipients who get the test; null: everyone.
 * @property int|null $subject_test_hours How long the test runs before the winner is chosen.
 * @property SubjectTestMetric|null $subject_test_metric
 * @property int|null $winning_subject_variant The index of the winning variant (0 = the subject), once chosen.
 * @property Carbon|null $subject_winner_chosen_at
 * @property string $body The written content (Markdown, HTML or plain text, see the format).
 * @property EmailFormat $format
 * @property list<array<string, mixed>>|null $blocks The content put together in the drag and drop editor.
 * @property int|null $email_layout_id The layout it is sent in; null: the default layout (or the mail theme).
 * @property int $delay_value
 * @property DelayUnit $delay_unit
 * @property Carbon|null $dispatched_at When it went out to the recipients of a broadcast.
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Campaign $campaign
 * @property-read EmailLayout|null $layout
 */
#[Fillable(['position', 'subject', 'alternative_subjects', 'subject_test_percentage', 'subject_test_hours', 'subject_test_metric', 'winning_subject_variant', 'subject_winner_chosen_at', 'body', 'format', 'blocks', 'email_layout_id', 'delay_value', 'delay_unit', 'dispatched_at'])]
class CampaignEmail extends Model
{
    /**
     * The most subjects one email tests against each other (A, B, C, D).
     */
    public const int MAX_SUBJECT_VARIANTS = 4;

    /**
     * The bounds of the share of a broadcast's recipients who get the subject test.
     */
    public const int MIN_SUBJECT_TEST_PERCENTAGE = 5;

    public const int MAX_SUBJECT_TEST_PERCENTAGE = 50;

    /**
     * The longest a subject test may run before the winner is chosen.
     */
    public const int MAX_SUBJECT_TEST_HOURS = 72;

    /** @use HasFactory<CampaignEmailFactory> */
    use HasFactory;

    /**
     * The default values of the attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'body' => '',
        'format' => 'markdown',
        'delay_value' => 0,
        'delay_unit' => 'days',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'delay_value' => 'integer',
            'delay_unit' => DelayUnit::class,
            'format' => EmailFormat::class,
            'blocks' => 'array',
            'dispatched_at' => 'datetime',
            'alternative_subjects' => 'array',
            'subject_test_percentage' => 'integer',
            'subject_test_hours' => 'integer',
            'subject_test_metric' => SubjectTestMetric::class,
            'winning_subject_variant' => 'integer',
            'subject_winner_chosen_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Campaign, $this>
     */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }

    /**
     * The layout the email chose.
     *
     * @return BelongsTo<EmailLayout, $this>
     */
    public function layout(): BelongsTo
    {
        return $this->belongsTo(EmailLayout::class, 'email_layout_id');
    }

    /**
     * The layout the email is sent in: the one it chose, or the default one. None for a plain text email, or an HTML
     * email written as a whole document of its own; null also means the built-in mail theme.
     */
    public function layoutToSendIn(): ?EmailLayout
    {
        if ($this->format === EmailFormat::Text || (new EmailContent($this))->isHtmlDocument()) {
            return null;
        }

        return $this->layout ?? EmailLayout::default();
    }

    /**
     * Whether the email has something to send in its format.
     */
    public function hasContent(): bool
    {
        return $this->format->isWritten() ? trim($this->body) !== '' : ($this->blocks ?? []) !== [];
    }

    /**
     * The beginning of the content as plain text, for lists.
     */
    public function excerpt(int $length = 240): string
    {
        return Str::limit(EmailContent::plainTextOf((new EmailContent($this))->html()), $length);
    }

    /**
     * The wait before the email in minutes.
     */
    public function delayInMinutes(): int
    {
        return $this->delay_value * $this->delay_unit->minutes();
    }

    /**
     * Whether the email goes out right away, without a wait.
     */
    public function isImmediate(): bool
    {
        return $this->delay_value === 0;
    }

    /**
     * The emails shown in the public archive: the ones a broadcast put in the archive has sent out.
     *
     * @param  Builder<CampaignEmail>  $query
     */
    public function scopeInPublicArchive(Builder $query): void
    {
        $query->whereNotNull('dispatched_at')
            ->whereHas('campaign', fn (Builder $campaigns) => $campaigns
                ->where('type', CampaignType::Broadcast)
                ->where('in_public_archive', true));
    }

    /**
     * The subject the email is shown with in the public archive: the winner of a subject test, or the subject.
     */
    public function archiveSubject(): string
    {
        return $this->subjectVariants()[$this->winning_subject_variant ?? 0] ?? $this->subject;
    }

    /**
     * The subjects the email is sent with: the subject (A) first, then the alternative ones.
     *
     * @return list<string>
     */
    public function subjectVariants(): array
    {
        return [$this->subject, ...($this->alternative_subjects ?? [])];
    }

    /**
     * The letter a variant is shown with: A for the subject, then B, C…
     */
    public static function variantLetter(int $variant): string
    {
        return (string) mb_chr(ord('A') + $variant);
    }

    /**
     * Whether the email's subject is A/B tested: it has an alternative subject.
     */
    public function hasSubjectTest(): bool
    {
        return count($this->subjectVariants()) > 1;
    }

    /**
     * Whether the test goes out to a share of the recipients first, and the rest get the winner: only in a broadcast,
     * which sends the email to everyone at the same time.
     */
    public function picksSubjectWinner(): bool
    {
        return $this->hasSubjectTest()
            && ! is_null($this->subject_test_percentage)
            && $this->campaign->type === CampaignType::Broadcast;
    }

    /**
     * Whether the test of a sent broadcast email is still running: its winner has not been chosen yet.
     */
    public function awaitsSubjectWinner(): bool
    {
        return $this->picksSubjectWinner() && ! is_null($this->dispatched_at) && is_null($this->winning_subject_variant);
    }

    /**
     * When the winner of the test is chosen: the test hours after the email went out.
     */
    public function subjectWinnerDueAt(): ?CarbonInterface
    {
        if (! $this->picksSubjectWinner() || is_null($this->dispatched_at)) {
            return null;
        }

        return $this->dispatched_at->copy()->addHours($this->subject_test_hours ?? 1);
    }

    /**
     * The variant a recipient gets: the winner once it is chosen, otherwise the one their id picks, so a recipient
     * gets the same one every time (e.g. when the job is retried). 0 without a test.
     */
    public function subjectVariantFor(?CampaignRecipient $recipient): int
    {
        if (! $this->hasSubjectTest()) {
            return 0;
        }

        $variantCount = count($this->subjectVariants());

        if (! is_null($this->winning_subject_variant) && $this->winning_subject_variant < $variantCount) {
            return $this->winning_subject_variant;
        }

        return is_null($recipient) ? 0 : $recipient->id % $variantCount;
    }

    /**
     * The variant a delivery to the recipient is counted for in the test; null when it is not part of one: the email
     * has no test, or its winner has already been chosen.
     */
    public function testedSubjectVariantFor(CampaignRecipient $recipient): ?int
    {
        return $this->hasSubjectTest() && is_null($this->winning_subject_variant) ? $this->subjectVariantFor($recipient) : null;
    }

    /**
     * The subject a recipient gets, with its merge tags not yet replaced.
     */
    public function subjectFor(?CampaignRecipient $recipient): string
    {
        return $this->subjectVariants()[$this->subjectVariantFor($recipient)] ?? $this->subject;
    }

    /**
     * Send the broadcast email with a winner test: an even share of each variant to the test percentage of the active
     * recipients (at least one each), picked at random. The others wait for the winner.
     *
     * @return int The number of recipients in the test.
     */
    public function startSubjectTest(): int
    {
        $variantCount = count($this->subjectVariants());
        $recipients = $this->campaign->recipients()->where('status', CampaignRecipientStatus::Active);
        $activeCount = (clone $recipients)->count();
        $testCount = min($activeCount, max($variantCount, (int) ceil($activeCount * ($this->subject_test_percentage ?? 100) / 100)));
        $perVariant = (int) ceil($testCount / $variantCount);

        $testRecipientIds = [];

        // Each variant picks from the recipients whose id would give it to them (see subjectVariantFor()).
        for ($variant = 0; $variant < $variantCount; $variant++) {
            array_push($testRecipientIds, ...(clone $recipients)
                ->whereRaw('id % ? = ?', [$variantCount, $variant])
                ->inRandomOrder()
                ->limit($perVariant)
                ->pluck('id')
                ->all());
        }

        DB::transaction(function () use ($recipients, $testRecipientIds): void {
            (clone $recipients)->update([
                'next_campaign_email_id' => $this->id,
                'next_send_at' => null,
                'awaits_subject_winner' => true,
            ]);

            foreach (array_chunk($testRecipientIds, 1000) as $chunk) {
                CampaignRecipient::query()->whereKey($chunk)->update(['next_send_at' => now(), 'awaits_subject_winner' => false]);
            }
        });

        return count($testRecipientIds);
    }

    /**
     * How each variant did in the test: the emails sent with it, and how many of them were opened and clicked. The
     * winner sent to the rest after the test is not part of it (see testedSubjectVariantFor()).
     *
     * @return list<array{variant: int, letter: string, subject: string, sent: int, opened: int, clicked: int}>
     */
    public function subjectTestResults(): array
    {
        $counts = CampaignDelivery::query()
            ->where('campaign_email_id', $this->id)
            ->where('status', CampaignDeliveryStatus::Sent)
            ->whereNotNull('subject_variant')
            ->groupBy('subject_variant')
            ->selectRaw('subject_variant, count(*) as sent, sum(case when opened_at is null then 0 else 1 end) as opened, sum(case when clicked_at is null then 0 else 1 end) as clicked')
            ->toBase()
            ->get()
            ->keyBy(fn (object $row): int => (int) $row->subject_variant);

        $results = [];

        foreach ($this->subjectVariants() as $variant => $subject) {
            $row = $counts->get($variant);

            $results[] = [
                'variant' => $variant,
                'letter' => self::variantLetter($variant),
                'subject' => $subject,
                'sent' => (int) ($row->sent ?? 0),
                'opened' => (int) ($row->opened ?? 0),
                'clicked' => (int) ($row->clicked ?? 0),
            ];
        }

        return $results;
    }

    /**
     * Choose the variant with the best rate of the test metric (on a tie the earlier one), and send it to the
     * recipients who waited for it.
     *
     * @return int The winning variant.
     */
    public function chooseSubjectWinner(): int
    {
        $metricKey = ($this->subject_test_metric ?? SubjectTestMetric::Opens) === SubjectTestMetric::Clicks ? 'clicked' : 'opened';
        $winner = 0;
        $bestRate = -1.0;

        foreach ($this->subjectTestResults() as $result) {
            $rate = $result['sent'] === 0 ? 0.0 : $result[$metricKey] / $result['sent'];

            if ($rate > $bestRate) {
                $winner = $result['variant'];
                $bestRate = $rate;
            }
        }

        DB::transaction(function () use ($winner): void {
            $this->update(['winning_subject_variant' => $winner, 'subject_winner_chosen_at' => now()]);

            $this->campaign->recipients()
                ->where('status', CampaignRecipientStatus::Active)
                ->where('next_campaign_email_id', $this->id)
                ->where('awaits_subject_winner', true)
                ->update(['next_send_at' => now(), 'awaits_subject_winner' => false]);
        });

        return $winner;
    }
}
