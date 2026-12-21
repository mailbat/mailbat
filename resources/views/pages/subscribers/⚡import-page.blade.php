<?php

use App\Enums\ImportColumnTarget;
use App\Enums\ImportDuplicateStrategy;
use App\Enums\Permission;
use App\Jobs\ImportSubscribers;
use App\Models\MailingList;
use App\Models\SubscriberImport;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Head\Facades\Head;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

new class extends Component
{
    use WithFileUploads;

    /**
     * The largest file accepted, in kilobytes; below Livewire's limit for temporary uploads.
     */
    public const int MAX_FILE_SIZE = 10240;

    /**
     * The number of rows shown in the preview of the columns.
     */
    public const int PREVIEW_ROWS = 3;

    /**
     * The number of earlier imports listed.
     */
    public const int HISTORY_SIZE = 10;

    public ?TemporaryUploadedFile $file = null;

    /**
     * The separator of the uploaded file.
     */
    public string $delimiter = ',';

    /**
     * The number of rows of the uploaded file, its header not counted.
     */
    public int $rowCount = 0;

    /**
     * The columns of the uploaded file in order, each with its header and the target its values go to.
     *
     * @var list<array{header: string, target: string}>
     */
    public array $columns = [];

    /**
     * The first rows of the file, to show what the columns hold.
     *
     * @var list<list<string>>
     */
    public array $previewRows = [];

    /**
     * The uuids of the lists the subscribers are put on.
     *
     * @var list<string>
     */
    public array $selectedLists = [];

    public string $duplicateStrategy = ImportDuplicateStrategy::Skip->value;

    /**
     * Whether the new subscribers wait for confirmation, and get the confirmation mail of the double opt-in lists.
     */
    public bool $sendsConfirmation = false;

    /**
     * The id of the import whose failed rows are shown.
     */
    public ?int $failuresOf = null;

    public function mount(): void
    {
        Head::title(__('subscriber_imports.meta.title'));
    }

    #[Computed]
    public function canUpdateSubscribers(): bool
    {
        return (bool) auth()->user()?->can(Permission::SubscribersUpdate->value);
    }

    /**
     * @return Collection<int, MailingList>
     */
    #[Computed]
    public function availableLists(): Collection
    {
        return MailingList::query()->where('is_archived', false)->withCount('subscribers')->orderBy('name')->get();
    }

    /**
     * Whether a chosen list asks for confirmation, so the confirmation choice matters.
     */
    #[Computed]
    public function hasDoubleOptInList(): bool
    {
        return $this->availableLists->whereIn('uuid', $this->selectedLists)->contains('requires_double_opt_in', true);
    }

    /**
     * @return Collection<int, SubscriberImport>
     */
    #[Computed]
    public function recentImports(): Collection
    {
        return SubscriberImport::query()->with('user')->latest()->latest('id')->limit(self::HISTORY_SIZE)->get();
    }

    #[Computed]
    public function importWithFailures(): ?SubscriberImport
    {
        return is_null($this->failuresOf) ? null : SubscriberImport::find($this->failuresOf);
    }

    /**
     * The file arrived: it is checked and read for its columns, each column getting the target its header suggests.
     */
    public function updatedFile(): void
    {
        $this->authorize(Permission::SubscribersCreate->value);

        $this->resetErrorBag();

        try {
            $this->validate(['file' => ['required', 'file', 'mimes:csv,txt', 'max:'.self::MAX_FILE_SIZE]], attributes: [
                'file' => __('subscriber_imports.file.label'),
            ]);
        } catch (ValidationException $exception) {
            $this->clearFile();

            throw $exception;
        }

        $path = $this->file->getRealPath();
        $this->delimiter = SubscriberImport::detectCsvDelimiter($path);

        $header = null;
        $this->rowCount = 0;
        $this->previewRows = [];

        foreach (SubscriberImport::readCsvRows($path, $this->delimiter) as $cells) {
            if (is_null($header)) {
                $header = $cells;

                continue;
            }

            $this->rowCount++;

            if (count($this->previewRows) < self::PREVIEW_ROWS) {
                $this->previewRows[] = $cells;
            }
        }

        if (is_null($header) || $this->rowCount === 0) {
            $this->clearFile();

            throw ValidationException::withMessages(['file' => __('subscriber_imports.file.empty')]);
        }

        $this->columns = array_map(fn (string $cell, int $index): array => [
            'header' => $cell === '' ? __('subscriber_imports.columns.unnamed', ['number' => $index + 1]) : $cell,
            'target' => ImportColumnTarget::guessFor($cell)->value,
        ], $header, array_keys($header));
    }

    /**
     * Drop the uploaded file and its columns, to start over.
     */
    public function clearFile(): void
    {
        $this->file?->delete();
        $this->reset('file', 'columns', 'previewRows', 'rowCount', 'delimiter');
    }

    /**
     * Store the file and hand it to the queue.
     */
    public function startImport(): void
    {
        $this->authorize(Permission::SubscribersCreate->value);

        if ($this->duplicateStrategy === ImportDuplicateStrategy::Update->value) {
            $this->authorize(Permission::SubscribersUpdate->value);
        }

        $this->validate([
            'file' => ['required'],
            'columns' => ['required', 'array'],
            'columns.*.target' => ['required', Rule::enum(ImportColumnTarget::class)],
            'selectedLists' => ['array'],
            'selectedLists.*' => [Rule::in($this->availableLists->pluck('uuid')->all())],
            'duplicateStrategy' => ['required', Rule::enum(ImportDuplicateStrategy::class)],
            'sendsConfirmation' => ['boolean'],
        ], attributes: [
            'file' => __('subscriber_imports.file.label'),
            'selectedLists.*' => __('subscriber_imports.options.lists'),
        ]);

        $this->validateColumnTargets();

        $sendsConfirmation = $this->sendsConfirmation && $this->hasDoubleOptInList;
        $fileName = $this->file->getClientOriginalName();
        $filePath = $this->file->store('subscriber-imports', SubscriberImport::DISK);

        $subscriberImport = SubscriberImport::create([
            'user_id' => auth()->id(),
            'ip_address' => request()->ip(),
            'file_name' => $fileName,
            'file_path' => $filePath,
            'delimiter' => $this->delimiter,
            'columns' => $this->columns,
            'mailing_list_ids' => $this->availableLists->whereIn('uuid', $this->selectedLists)->pluck('id')->values()->all(),
            'duplicate_strategy' => ImportDuplicateStrategy::from($this->duplicateStrategy),
            'sends_confirmation' => $sendsConfirmation,
            'total_rows' => $this->rowCount,
        ]);

        ImportSubscribers::dispatch($subscriberImport);

        $this->reset('file', 'columns', 'previewRows', 'rowCount', 'delimiter', 'selectedLists', 'duplicateStrategy', 'sendsConfirmation');
        unset($this->recentImports);

        Flux::toast(variant: 'success', text: __('subscriber_imports.messages.started'));
    }

    /**
     * Show the failed rows of an import.
     */
    public function showFailures(int $importId): void
    {
        $this->failuresOf = SubscriberImport::findOrFail($importId)->id;

        $this->dispatch('open-modal', name: 'import-failures');
    }

    /**
     * Exactly one column holds the addresses, at most one each of the names, and the attribute columns have a header.
     */
    private function validateColumnTargets(): void
    {
        $targets = array_column($this->columns, 'target');
        $messages = [];

        $emailColumns = count(array_keys($targets, ImportColumnTarget::Email->value, true));

        if ($emailColumns !== 1) {
            $messages['columns'] = __($emailColumns === 0 ? 'subscriber_imports.columns.email_missing' : 'subscriber_imports.columns.email_repeated');
        }

        foreach (ImportColumnTarget::cases() as $target) {
            if ($target !== ImportColumnTarget::Email && $target->isUnique() && count(array_keys($targets, $target->value, true)) > 1) {
                $messages['columns'] ??= __('subscriber_imports.columns.target_repeated', ['target' => $target->label()]);
            }
        }

        if ($messages !== []) {
            throw ValidationException::withMessages($messages);
        }
    }
};
?>

@php
    $hasRunningImport = $this->recentImports->contains(fn ($subscriberImport) => $subscriberImport->status->isRunning());
@endphp

<div class="flex max-w-4xl flex-col gap-6">
    <div>
        <a href="{{ route('subscribers.index') }}" wire:navigate class="inline-flex items-center gap-1.5 text-sm text-neutral-500 transition-colors hover:text-neutral-900 dark:text-neutral-400 dark:hover:text-neutral-100">
            <x-icon.arrow-left class="size-4" />
            {{ __('subscriber_imports.back') }}
        </a>

        <h1 class="mt-4 text-xl font-semibold text-neutral-900 dark:text-neutral-100">{{ __('subscriber_imports.heading') }}</h1>
        <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">{{ __('subscriber_imports.subheading') }}</p>
    </div>

    {{-- 1. The file --}}
    <x-card icon="arrow-up-tray" :heading="__('subscriber_imports.file.heading')" :description="__('subscriber_imports.file.description', ['size' => $this::MAX_FILE_SIZE / 1024])">
        @if ($file && $columns !== [])
            <div class="flex flex-wrap items-center justify-between gap-3" data-test="uploaded-file">
                <div class="flex min-w-0 items-center gap-3">
                    <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-accent/10 text-accent-content">
                        <x-icon.document-text class="size-5" />
                    </span>
                    <div class="min-w-0">
                        <p class="truncate text-sm font-medium text-neutral-900 dark:text-neutral-100">{{ $file->getClientOriginalName() }}</p>
                        <p class="text-xs text-neutral-500 dark:text-neutral-400">
                            {{ __('subscriber_imports.file.summary', ['rows' => number_format($rowCount, 0, ',', ' '), 'columns' => count($columns)]) }}
                        </p>
                    </div>
                </div>

                <x-button size="sm" variant="ghost" icon="x-mark" wire:click="clearFile">{{ __('subscriber_imports.file.change') }}</x-button>
            </div>
        @else
            <label
                x-data="{ uploading: false }"
                x-on:livewire-upload-start="uploading = true"
                x-on:livewire-upload-finish="uploading = false"
                x-on:livewire-upload-error="uploading = false"
                class="flex cursor-pointer flex-col items-center gap-2 rounded-lg border border-dashed border-neutral-300 px-6 py-10 text-center transition-colors hover:border-accent/60 dark:border-neutral-700"
            >
                <x-icon.arrow-up-tray class="size-8 text-neutral-400" />
                <span class="text-sm font-medium text-neutral-900 dark:text-neutral-100" x-show="! uploading">{{ __('subscriber_imports.file.choose') }}</span>
                <span class="text-sm text-neutral-500 dark:text-neutral-400" x-show="uploading" x-cloak>{{ __('subscriber_imports.file.uploading') }}</span>
                <span class="text-xs text-neutral-500 dark:text-neutral-400">{{ __('subscriber_imports.file.hint') }}</span>
                <input type="file" wire:model="file" accept=".csv,text/csv,text/plain" class="sr-only" data-test="import-file-input">
            </label>
        @endif

        @error('file')
            <p class="mt-3 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
        @enderror
    </x-card>

    @if ($file && $columns !== [])
        <form wire:submit="startImport" class="flex flex-col gap-6">
            {{-- 2. The columns --}}
            <x-card icon="queue-list" :heading="__('subscriber_imports.columns.heading')" :description="__('subscriber_imports.columns.description')" flush>
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead class="text-xs text-neutral-500 dark:text-neutral-400">
                            <tr class="border-b border-neutral-200 dark:border-neutral-800">
                                <th class="px-5 py-3 text-start font-medium">{{ __('subscriber_imports.columns.column') }}</th>
                                <th class="px-5 py-3 text-start font-medium">{{ __('subscriber_imports.columns.sample') }}</th>
                                <th class="w-56 px-5 py-3 text-start font-medium">{{ __('subscriber_imports.columns.target') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-neutral-200 dark:divide-neutral-800">
                            @foreach ($columns as $index => $column)
                                <tr wire:key="column-{{ $index }}">
                                    <td class="px-5 py-3 font-medium text-neutral-900 dark:text-neutral-100">{{ $column['header'] }}</td>
                                    <td class="max-w-xs px-5 py-3 text-neutral-500 dark:text-neutral-400">
                                        <span class="line-clamp-2">{{ collect($previewRows)->pluck($index)->filter(fn ($value) => filled($value))->implode(', ') ?: '–' }}</span>
                                    </td>
                                    <td class="px-5 py-2">
                                        <x-select
                                            name="columns.{{ $index }}.target"
                                            wire:model.live="columns.{{ $index }}.target"
                                            :options="\App\Enums\ImportColumnTarget::options()"
                                            :aria-label="__('subscriber_imports.columns.target_of', ['column' => $column['header']])"
                                        />
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                @error('columns')
                    <p class="border-t border-neutral-200 px-5 py-3 text-sm text-red-600 dark:border-neutral-800 dark:text-red-400" data-test="columns-error">{{ $message }}</p>
                @enderror

                @if (in_array(\App\Enums\ImportColumnTarget::Attribute->value, array_column($columns, 'target'), true))
                    <p class="border-t border-neutral-200 px-5 py-3 text-xs text-neutral-500 dark:border-neutral-800 dark:text-neutral-400">{{ __('subscriber_imports.columns.attribute_help') }}</p>
                @endif
            </x-card>

            {{-- 3. The options --}}
            <x-card icon="cog-6-tooth" :heading="__('subscriber_imports.options.heading')">
                <div class="flex flex-col gap-6">
                    <fieldset>
                        <legend class="text-sm font-medium text-neutral-900 dark:text-neutral-100">{{ __('subscriber_imports.options.lists') }}</legend>
                        <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">{{ __('subscriber_imports.options.lists_help') }}</p>

                        <div class="mt-3 grid gap-2 sm:grid-cols-2">
                            @forelse ($this->availableLists as $mailingList)
                                <div wire:key="list-{{ $mailingList->uuid }}" class="flex items-center justify-between gap-3 rounded-lg border border-neutral-200 px-3 py-2 dark:border-neutral-800">
                                    <x-checkbox id="list-{{ $mailingList->uuid }}" wire:model.live="selectedLists" value="{{ $mailingList->uuid }}" :label="$mailingList->name" />
                                    @if ($mailingList->requires_double_opt_in)
                                        <x-badge color="accent" :title="__('mailing_lists.double_opt_in.required')">
                                            <x-icon.shield-check class="size-3" />
                                            {{ __('subscriber_imports.options.double_opt_in') }}
                                        </x-badge>
                                    @endif
                                </div>
                            @empty
                                <p class="text-sm text-neutral-500 dark:text-neutral-400">{{ __('subscriber_imports.options.no_lists') }}</p>
                            @endforelse
                        </div>

                        @error('selectedLists.*')
                            <p class="mt-2 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                        @enderror
                    </fieldset>

                    <fieldset>
                        <legend class="text-sm font-medium text-neutral-900 dark:text-neutral-100">{{ __('subscriber_imports.options.duplicates') }}</legend>

                        <div class="mt-3 grid gap-3 sm:grid-cols-2">
                            @foreach (\App\Enums\ImportDuplicateStrategy::cases() as $strategy)
                                @php
                                    $isAllowed = $strategy !== \App\Enums\ImportDuplicateStrategy::Update || $this->canUpdateSubscribers;
                                @endphp
                                <label
                                    wire:key="duplicates-{{ $strategy->value }}"
                                    @class([
                                        'relative flex gap-3 rounded-lg border p-4 transition-colors',
                                        'cursor-pointer hover:border-accent/60' => $isAllowed,
                                        'cursor-not-allowed opacity-60' => ! $isAllowed,
                                        'border-accent bg-accent/5 ring-1 ring-accent' => $duplicateStrategy === $strategy->value,
                                        'border-neutral-200 dark:border-neutral-700' => $duplicateStrategy !== $strategy->value,
                                    ])
                                >
                                    <input type="radio" name="duplicateStrategy" value="{{ $strategy->value }}" wire:model.live="duplicateStrategy" class="mt-0.5 size-4 shrink-0 accent-accent" @disabled(! $isAllowed) />
                                    <span class="min-w-0">
                                        <span class="block text-sm font-semibold text-neutral-900 dark:text-neutral-100">{{ $strategy->label() }}</span>
                                        <span class="mt-1 block text-xs text-neutral-500 dark:text-neutral-400">{{ $strategy->description() }}</span>
                                    </span>
                                </label>
                            @endforeach
                        </div>
                    </fieldset>

                    @if ($this->hasDoubleOptInList)
                        <div class="space-y-1.5" wire:key="sends-confirmation">
                            <x-checkbox id="sends-confirmation" name="sendsConfirmation" wire:model="sendsConfirmation" :label="__('subscriber_imports.options.sends_confirmation')" />
                            <p class="ps-8 text-sm text-neutral-500 dark:text-neutral-400">{{ __('subscriber_imports.options.sends_confirmation_help') }}</p>
                        </div>
                    @endif
                </div>
            </x-card>

            <div class="flex items-center justify-end gap-3">
                <p class="text-sm text-neutral-500 dark:text-neutral-400">{{ __('subscriber_imports.start_note', ['rows' => number_format($rowCount, 0, ',', ' ')]) }}</p>
                <x-button type="submit" variant="primary" icon="arrow-up-tray" wire:loading.attr="disabled" wire:target="startImport">{{ __('subscriber_imports.start') }}</x-button>
            </div>
        </form>
    @endif

    {{-- The earlier imports --}}
    <section class="flex flex-col gap-3" @if ($hasRunningImport) wire:poll.2s @endif data-test="import-history">
        <h2 class="flex items-center gap-2 text-sm font-semibold text-neutral-900 dark:text-neutral-100">
            <x-icon.clock class="size-4 text-neutral-500 dark:text-neutral-400" />
            {{ __('subscriber_imports.history.heading') }}
        </h2>

        <x-table>
            <x-table.columns>
                <x-table.column>{{ __('subscriber_imports.history.columns.file') }}</x-table.column>
                <x-table.column>{{ __('subscriber_imports.history.columns.status') }}</x-table.column>
                <x-table.column align="end">{{ __('subscriber_imports.history.columns.created') }}</x-table.column>
                <x-table.column align="end">{{ __('subscriber_imports.history.columns.updated') }}</x-table.column>
                <x-table.column align="end">{{ __('subscriber_imports.history.columns.skipped') }}</x-table.column>
                <x-table.column align="end">{{ __('subscriber_imports.history.columns.failed') }}</x-table.column>
                <x-table.column>{{ __('subscriber_imports.history.columns.started') }}</x-table.column>
            </x-table.columns>

            <x-table.rows>
                @forelse ($this->recentImports as $subscriberImport)
                    <x-table.row :key="$subscriberImport->id">
                        <x-table.cell variant="strong" class="max-w-56 truncate" :title="$subscriberImport->file_name">{{ $subscriberImport->file_name }}</x-table.cell>
                        <x-table.cell>
                            <div class="flex items-center gap-2">
                                <x-badge :color="$subscriberImport->status->color()" :title="$subscriberImport->error">{{ $subscriberImport->status->label() }}</x-badge>
                                @if ($subscriberImport->status->isRunning())
                                    <span class="text-xs tabular-nums text-neutral-500 dark:text-neutral-400">{{ $subscriberImport->progress() }}%</span>
                                @endif
                            </div>
                        </x-table.cell>
                        <x-table.cell align="end" class="tabular-nums">{{ number_format($subscriberImport->created_count, 0, ',', ' ') }}</x-table.cell>
                        <x-table.cell align="end" class="tabular-nums">{{ number_format($subscriberImport->updated_count, 0, ',', ' ') }}</x-table.cell>
                        <x-table.cell align="end" class="tabular-nums">{{ number_format($subscriberImport->skipped_count, 0, ',', ' ') }}</x-table.cell>
                        <x-table.cell align="end" class="tabular-nums">
                            @if ($subscriberImport->failed_count > 0)
                                <button type="button" wire:click="showFailures({{ $subscriberImport->id }})" class="cursor-pointer font-medium text-red-600 hover:underline dark:text-red-400">
                                    {{ number_format($subscriberImport->failed_count, 0, ',', ' ') }}
                                </button>
                            @else
                                0
                            @endif
                        </x-table.cell>
                        <x-table.cell>
                            <span title="{{ $subscriberImport->user?->name }}">{{ $subscriberImport->created_at?->translatedFormat('Y. m. d. H:i') }}</span>
                        </x-table.cell>
                    </x-table.row>
                @empty
                    <x-table.empty colspan="7">{{ __('subscriber_imports.history.empty') }}</x-table.empty>
                @endforelse
            </x-table.rows>
        </x-table>
    </section>

    <x-modal name="import-failures" :heading="__('subscriber_imports.failures.heading')" max-width="max-w-2xl">
        @if ($import = $this->importWithFailures)
            <p class="text-sm text-neutral-500 dark:text-neutral-400">
                {{ __('subscriber_imports.failures.description', ['file' => $import->file_name, 'count' => $import->failed_count]) }}
                @if ($import->failed_count > count($import->failures ?? []))
                    {{ __('subscriber_imports.failures.limited', ['count' => count($import->failures ?? [])]) }}
                @endif
            </p>

            <div class="mt-4 max-h-96 overflow-y-auto rounded-lg border border-neutral-200 dark:border-neutral-800">
                <table class="w-full text-sm">
                    <thead class="sticky top-0 bg-neutral-50 text-xs text-neutral-500 dark:bg-neutral-900 dark:text-neutral-400">
                        <tr>
                            <th class="px-4 py-2 text-start font-medium">{{ __('subscriber_imports.failures.line') }}</th>
                            <th class="px-4 py-2 text-start font-medium">{{ __('subscriber_imports.failures.email') }}</th>
                            <th class="px-4 py-2 text-start font-medium">{{ __('subscriber_imports.failures.reason') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-neutral-200 dark:divide-neutral-800">
                        @foreach ($import->failures ?? [] as $failure)
                            <tr wire:key="failure-{{ $import->id }}-{{ $failure['line'] }}">
                                <td class="px-4 py-2 tabular-nums text-neutral-500 dark:text-neutral-400">{{ $failure['line'] }}</td>
                                <td class="max-w-56 truncate px-4 py-2 text-neutral-900 dark:text-neutral-100">{{ $failure['email'] !== '' ? $failure['email'] : '–' }}</td>
                                <td class="px-4 py-2 text-neutral-600 dark:text-neutral-300">{{ __('subscriber_imports.failures.reasons.'.$failure['reason']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-modal>
</div>
