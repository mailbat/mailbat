<?php

namespace App\Models;

use App\Concerns\ReadsCsvFiles;
use App\Enums\ConsentSource;
use App\Enums\ImportColumnTarget;
use App\Enums\ImportDuplicateStrategy;
use App\Enums\SettingField;
use App\Enums\SubscriberImportStatus;
use App\Enums\SubscriberStatus;
use Database\Factories\SubscriberImportFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * A CSV file of subscribers being imported, and how its rows went. The ImportSubscribers job runs it (see run()).
 *
 * "columns" lists the columns of the file in order, each with its header and the target its values go to. The file is
 * deleted once the import has finished, so the addresses are not kept twice; the import keeps only its counts and the
 * first failed rows.
 *
 * @property int $id
 * @property int|null $user_id
 * @property string|null $ip_address the address of the user who started the import
 * @property SubscriberImportStatus $status
 * @property string $file_name
 * @property string|null $file_path
 * @property string $delimiter
 * @property list<array{header: string, target: string}> $columns
 * @property list<int> $mailing_list_ids
 * @property ImportDuplicateStrategy $duplicate_strategy
 * @property bool $sends_confirmation
 * @property int $total_rows
 * @property int $processed_rows
 * @property int $created_count
 * @property int $updated_count
 * @property int $skipped_count
 * @property int $failed_count
 * @property list<array{line: int, email: string, reason: string}>|null $failures
 * @property string|null $error
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read User|null $user
 */
#[Fillable(['user_id', 'ip_address', 'status', 'file_name', 'file_path', 'delimiter', 'columns', 'mailing_list_ids', 'duplicate_strategy', 'sends_confirmation', 'total_rows'])]
class SubscriberImport extends Model
{
    /** @use HasFactory<SubscriberImportFactory> */
    use HasFactory, MassPrunable, ReadsCsvFiles;

    /**
     * The disk the uploaded files wait on until they are imported.
     */
    public const string DISK = 'local';

    /**
     * The number of rows stored in one transaction.
     */
    public const int CHUNK_SIZE = 500;

    /**
     * The number of failed rows kept for the import's report; the rest are only counted.
     */
    public const int FAILURES_KEPT = 100;

    /**
     * The default values of the attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'queued',
        'sends_confirmation' => false,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => SubscriberImportStatus::class,
            'columns' => 'array',
            'mailing_list_ids' => 'array',
            'duplicate_strategy' => ImportDuplicateStrategy::class,
            'sends_confirmation' => 'boolean',
            'failures' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /**
     * The user who started the import.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The share of the rows handled so far, as a whole-number percentage.
     */
    public function progress(): int
    {
        return $this->total_rows === 0 ? 0 : (int) min(100, round($this->processed_rows / $this->total_rows * 100));
    }

    /**
     * Import the rows of the file that are not imported yet, CHUNK_SIZE rows a transaction, then delete the file.
     * Returns whether the import is finished.
     *
     * With a time budget it stops after the chunk that used it up, and the next call goes on where it stopped: the
     * ImportSubscribers job imports a big file in short runs this way. Each chunk is stored in one transaction with the
     * counts, so a run that breaks off (or a retried job) never imports a row twice.
     *
     * A row whose address is missing, invalid or on the blocklist, or appears in an earlier row of the file, fails. A new address is
     * created waiting for confirmation when the import sends confirmation mails (it gets the mail from the double opt-in
     * lists it is put on, see MailingListSubscriptionObserver), and subscribed otherwise. An existing subscriber is
     * left as it is or updated (see ImportDuplicateStrategy). Either way the subscriber is put on the chosen lists.
     */
    public function run(?float $timeBudgetSeconds = null): bool
    {
        $this->forceFill(['status' => SubscriberImportStatus::Processing, 'started_at' => $this->started_at ?? now()])->save();

        $deadline = is_null($timeBudgetSeconds) ? null : microtime(true) + $timeBudgetSeconds;
        $alreadyProcessed = $this->processed_rows;
        $rowNumber = 0;
        $chunk = [];
        $seenEmails = [];

        foreach (self::readCsvRows(Storage::disk(self::DISK)->path($this->file_path), $this->delimiter) as $line => $cells) {
            // The first line is the header.
            if ($line === 1) {
                continue;
            }

            // A row an earlier run imported: only its address is remembered, to find the repeated ones. The blocklist
            // is not looked at: a repetition of a blocked address fails either way, as blocked or as repeated.
            if (++$rowNumber <= $alreadyProcessed) {
                $row = $this->detailsOf($cells);

                if (is_null($this->failureReasonOf($row, $seenEmails, []))) {
                    $seenEmails[$row['email']] = true;
                }

                continue;
            }

            $chunk[$line] = $cells;

            if (count($chunk) === self::CHUNK_SIZE) {
                $this->importChunk($chunk, $seenEmails);
                $chunk = [];

                if (! is_null($deadline) && microtime(true) >= $deadline) {
                    return false;
                }
            }
        }

        if ($chunk !== []) {
            $this->importChunk($chunk, $seenEmails);
        }

        $this->forceFill(['status' => SubscriberImportStatus::Completed, 'finished_at' => now()])->save();
        $this->deleteFile();

        return true;
    }

    /**
     * Stop the import with the error that broke it. The rows imported before it are kept.
     */
    public function markFailed(string $error): void
    {
        $this->forceFill([
            'status' => SubscriberImportStatus::Failed,
            'error' => $error,
            'finished_at' => now(),
        ])->save();

        $this->deleteFile();
    }

    /**
     * Delete the uploaded file, if it is still there.
     */
    public function deleteFile(): void
    {
        if (is_null($this->file_path)) {
            return;
        }

        Storage::disk(self::DISK)->delete($this->file_path);

        $this->forceFill(['file_path' => null])->save();
    }

    /**
     * Import some rows in one transaction, and add them to the counts.
     *
     * @param  array<int, list<string>>  $rows  keyed by line number
     * @param  array<string, true>  $seenEmails  the addresses of the earlier rows; extended with these rows'
     */
    private function importChunk(array $rows, array &$seenEmails): void
    {
        $counts = ['created_count' => 0, 'updated_count' => 0, 'skipped_count' => 0, 'failed_count' => 0];
        $failures = $this->failures ?? [];

        $details = [];
        $rowDetails = array_map(fn (array $cells): array => $this->detailsOf($cells), $rows);
        $blockedEmails = BlockedAddress::blockedAmong(array_column($rowDetails, 'email'));

        foreach ($rows as $line => $cells) {
            $row = $rowDetails[$line];
            $reason = $this->failureReasonOf($row, $seenEmails, $blockedEmails);

            if (! is_null($reason)) {
                $counts['failed_count']++;

                if (count($failures) < self::FAILURES_KEPT) {
                    $failures[] = ['line' => $line, 'email' => mb_substr($row['email'], 0, 255), 'reason' => $reason];
                }

                continue;
            }

            $seenEmails[$row['email']] = true;
            $details[] = $row;
        }

        DB::transaction(function () use ($rows, $details, $counts, $failures): void {
            $existingSubscribers = Subscriber::query()
                ->whereIn('email', array_column($details, 'email'))
                ->get()
                ->keyBy('email');

            foreach ($details as $row) {
                $subscriber = $existingSubscribers->get($row['email']);

                if (is_null($subscriber)) {
                    $subscriber = Subscriber::create([
                        'email' => $row['email'],
                        'first_name' => $row['first_name'],
                        'last_name' => $row['last_name'],
                        'attributes' => $row['attributes'] === [] ? null : $row['attributes'],
                        'status' => $this->sends_confirmation ? SubscriberStatus::Unconfirmed : SubscriberStatus::Subscribed,
                    ]);
                    $counts['created_count']++;
                } elseif ($this->duplicate_strategy === ImportDuplicateStrategy::Update) {
                    $subscriber->fill(array_filter([
                        'first_name' => $row['first_name'],
                        'last_name' => $row['last_name'],
                    ], fn (?string $value): bool => ! is_null($value)));

                    // Through getAttribute() and setAttribute(): from a model, $subscriber->attributes would reach
                    // Eloquent's own protected $attributes array instead of the column.
                    if ($row['attributes'] !== []) {
                        $subscriber->setAttribute('attributes', [...($subscriber->getAttribute('attributes') ?? []), ...$row['attributes']]);
                    }

                    $subscriber->save();
                    $counts['updated_count']++;
                } else {
                    $counts['skipped_count']++;
                }

                // Through the pivot model, so a subscriber waiting for confirmation gets the double opt-in mail.
                $subscriber->mailingLists()->syncWithoutDetaching(array_fill_keys(
                    $this->mailing_list_ids,
                    ConsentSource::Import->membership($this->file_name, $this->ip_address),
                ));
            }

            // In the same transaction as the rows, so the next run starts right after them.
            $this->failures = $failures === [] ? null : $failures;
            $this->processed_rows += count($rows);

            foreach ($counts as $column => $count) {
                $this->{$column} += $count;
            }

            $this->save();
        });
    }

    /**
     * Why the row fails, or null when it can be imported.
     *
     * @param  array{email: string, first_name: string|null, last_name: string|null, attributes: array<string, string>}  $row
     * @param  array<string, true>  $seenEmails  the addresses of the earlier rows
     * @param  array<string, true>  $blockedEmails  the addresses of these rows that are on the blocklist
     */
    private function failureReasonOf(array $row, array $seenEmails, array $blockedEmails): ?string
    {
        return match (true) {
            $row['email'] === '' => 'missing_email',
            mb_strlen($row['email']) > 255 || filter_var($row['email'], FILTER_VALIDATE_EMAIL) === false => 'invalid_email',
            isset($seenEmails[$row['email']]) => 'duplicate_in_file',
            isset($blockedEmails[$row['email']]) => 'blocked',
            default => null,
        };
    }

    /**
     * The values of a row, by the targets of the columns. Empty cells are left out; the values are cut to the lengths
     * the subscriber form allows.
     *
     * @param  list<string>  $cells
     * @return array{email: string, first_name: string|null, last_name: string|null, attributes: array<string, string>}
     */
    private function detailsOf(array $cells): array
    {
        $details = ['email' => '', 'first_name' => null, 'last_name' => null, 'attributes' => []];

        foreach ($this->columns as $index => $column) {
            $value = $cells[$index] ?? '';

            if ($value === '') {
                continue;
            }

            match (ImportColumnTarget::from($column['target'])) {
                ImportColumnTarget::Email => $details['email'] = mb_strtolower($value),
                ImportColumnTarget::FirstName => $details['first_name'] = mb_substr($value, 0, 255),
                ImportColumnTarget::LastName => $details['last_name'] = mb_substr($value, 0, 255),
                ImportColumnTarget::Attribute => $details['attributes'][mb_substr($column['header'], 0, 100)] = mb_substr($value, 0, 1000),
                ImportColumnTarget::Ignore => null,
            };
        }

        return $details;
    }

    /**
     * The imports that finished (or failed) before the retention setting, deleted every night (see mailbat:prune).
     * Their files are deleted when they finish, and the subscribers they imported stay.
     *
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        $cutoff = Setting::retentionCutoff(SettingField::RetentionSubscriberImports);

        return static::query()
            ->whereIn('status', [SubscriberImportStatus::Completed, SubscriberImportStatus::Failed])
            // Kept forever when the setting is emptied: the query matches nothing.
            ->when(is_null($cutoff), fn (Builder $query) => $query->whereRaw('1 = 0'))
            ->when(! is_null($cutoff), fn (Builder $query) => $query->where('finished_at', '<', $cutoff));
    }
}
