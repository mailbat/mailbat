<?php

namespace App\Http\Controllers;

use App\Enums\SubscriberStatus;
use App\Models\MailingList;
use App\Models\MailingListSubscription;
use App\Models\Subscriber;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Downloads the subscribers as a CSV file: all of them (as filtered on the subscribers page) or the members of a list
 * (as searched on its page). The file is written while it is sent, a few hundred rows at a time, so a large one does
 * not have to fit in memory.
 *
 * The columns follow the headers the import recognises, so an exported file can be imported again. Every custom
 * attribute gets a column of its own. The "excel" format (the default) is separated by semicolons and starts with a
 * byte order mark, which Excel with Hungarian settings opens right away; the "standard" one is comma separated.
 */
class SubscriberExportController extends Controller
{
    /**
     * The number of subscribers read at a time.
     */
    private const int CHUNK_SIZE = 500;

    public function subscribers(Request $request): StreamedResponse
    {
        // Query parameters can be tampered with, so only known values reach the query.
        $status = SubscriberStatus::tryFrom((string) $request->query('status'));

        $query = Subscriber::query()
            ->when($status, fn (Builder $query, SubscriberStatus $status) => $query->where('status', $status))
            ->search((string) $request->query('search'));

        $fileName = __('subscribers.export.file_name').($status ? '-'.Str::slug($status->label()) : '').'-'.now()->format('Y-m-d').'.csv';

        return $this->download($request, $fileName, $query, function (Subscriber $subscriber): array {
            return [$subscriber->mailingLists->pluck('name')->sort()->implode(', ')];
        }, [__('subscribers.export.columns.lists')], fn (Builder $query) => $query->with('mailingLists:id,name'));
    }

    public function mailingList(Request $request, MailingList $mailingList): StreamedResponse
    {
        $members = $mailingList->subscribers();
        $members->getQuery()->search((string) $request->query('search'));

        $fileName = Str::slug($mailingList->name).'-'.now()->format('Y-m-d').'.csv';

        return $this->download($request, $fileName, $members, function (Subscriber $subscriber): array {
            return [$subscriber->pivot->created_at?->format('Y-m-d H:i:s') ?? ''];
        }, [__('subscribers.export.columns.added_to_list')]);
    }

    /**
     * Stream the subscribers of the query as CSV.
     *
     * @param  Builder<Subscriber>|BelongsToMany<Subscriber, MailingList, MailingListSubscription>  $query
     * @param  callable(Subscriber): list<string>  $extraCells  the cells of the extra columns of a subscriber
     * @param  list<string>  $extraHeaders
     * @param  (callable(Builder<Subscriber>): mixed)|null  $prepareRows  e.g. eager loading for the rows
     */
    private function download(Request $request, string $fileName, Builder|BelongsToMany $query, callable $extraCells, array $extraHeaders, ?callable $prepareRows = null): StreamedResponse
    {
        $isExcel = $request->query('format') !== 'standard';
        $delimiter = $isExcel ? ';' : ',';

        return response()->streamDownload(function () use ($query, $extraCells, $extraHeaders, $prepareRows, $isExcel, $delimiter): void {
            $attributeKeys = $this->attributeKeysOf(clone $query);
            $output = fopen('php://output', 'w');

            if ($output === false) {
                throw new RuntimeException('The output stream of the export could not be opened.');
            }

            if ($isExcel) {
                fwrite($output, "\u{FEFF}");
            }

            $this->writeRow($output, [
                __('subscribers.export.columns.email'),
                __('subscribers.export.columns.last_name'),
                __('subscribers.export.columns.first_name'),
                __('subscribers.export.columns.status'),
                ...$extraHeaders,
                __('subscribers.export.columns.created_at'),
                ...$attributeKeys,
            ], $delimiter);

            $rows = clone $query;

            if ($prepareRows && $rows instanceof Builder) {
                $prepareRows($rows);
            }

            foreach ($rows->lazyById(self::CHUNK_SIZE, 'subscribers.id', 'id') as $subscriber) {
                $attributes = $subscriber->attributes ?? [];

                $this->writeRow($output, [
                    $subscriber->email,
                    (string) $subscriber->last_name,
                    (string) $subscriber->first_name,
                    $subscriber->status->label(),
                    ...$extraCells($subscriber),
                    $subscriber->created_at?->format('Y-m-d H:i:s') ?? '',
                    ...array_map(fn (string $key): string => $this->cellOf($attributes[$key] ?? null), $attributeKeys),
                ], $delimiter);
            }

            fclose($output);
        }, $fileName, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * The keys of the custom attributes the subscribers of the query have, sorted.
     *
     * @param  Builder<Subscriber>|BelongsToMany<Subscriber, MailingList, MailingListSubscription>  $query
     * @return list<string>
     */
    private function attributeKeysOf(Builder|BelongsToMany $query): array
    {
        $keys = [];

        foreach ($query->whereNotNull('subscribers.attributes')->lazyById(self::CHUNK_SIZE, 'subscribers.id', 'id') as $subscriber) {
            foreach (array_keys($subscriber->attributes ?? []) as $key) {
                $keys[(string) $key] = true;
            }
        }

        $keys = array_keys($keys);
        sort($keys, SORT_NATURAL | SORT_FLAG_CASE);

        return array_map('strval', $keys);
    }

    /**
     * A custom attribute's value as text: lists and objects as JSON.
     */
    private function cellOf(mixed $value): string
    {
        return match (true) {
            is_null($value) => '',
            is_bool($value) => $value ? '1' : '0',
            is_scalar($value) => (string) $value,
            default => (string) json_encode($value, JSON_UNESCAPED_UNICODE),
        };
    }

    /**
     * Write a row, guarding against formula injection: a cell a spreadsheet would read as a formula (e.g. a name
     * "=HYPERLINK(...)" typed into a public form) gets a leading apostrophe, so it is shown as text.
     *
     * @param  resource  $output
     * @param  list<string>  $cells
     */
    private function writeRow($output, array $cells, string $delimiter): void
    {
        $cells = array_map(fn (string $cell): string => preg_match('/^[=+\-@\t\r]/', $cell) === 1 ? "'".$cell : $cell, $cells);

        fputcsv($output, $cells, $delimiter, '"', '');
    }
}
