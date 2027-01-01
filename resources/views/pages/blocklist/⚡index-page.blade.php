<?php

use App\Enums\Permission;
use App\Livewire\Toast;
use App\Models\BlockedAddress;
use App\Models\Subscriber;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;
use Laravel\Head\Facades\Head;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component
{
    use WithPagination;

    /**
     * The most entries one submission adds, e.g. a pasted list of disposable email providers.
     */
    public const int MAX_ENTRIES = 10_000;

    #[Url(except: '')]
    public string $search = '';

    /**
     * The addresses and domains to add, one per line.
     */
    public string $entries = '';

    public string $reason = '';

    public function mount(): void
    {
        Head::title(__('blocklist.meta.title'));
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    /**
     * @return LengthAwarePaginator<int, BlockedAddress>
     */
    #[Computed]
    public function blockedAddresses(): LengthAwarePaginator
    {
        return BlockedAddress::query()->search($this->search)->latest('id')->paginate(25);
    }

    /**
     * How many stored subscribers the entry blocks.
     */
    public function matchingSubscribersCount(BlockedAddress $blockedAddress): int
    {
        $value = $blockedAddress->value;

        return Subscriber::query()
            ->when(
                str_contains($value, '@'),
                fn ($query) => $query->where('email', $value),
                fn ($query) => $query->where(fn ($query) => $query->where('email', 'like', '%@'.$value)->orWhere('email', 'like', '%.'.$value)),
            )
            ->count();
    }

    public function add(): void
    {
        $this->authorize(Permission::SubscribersUpdate->value);

        $this->validate([
            'entries' => ['required', 'string', 'max:1000000'],
            'reason' => ['nullable', 'string', 'max:255'],
        ], attributes: [
            'entries' => __('blocklist.add.entries'),
            'reason' => __('blocklist.add.reason'),
        ]);

        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', $this->entries) ?: []), fn (string $line): bool => $line !== ''));

        if (count($lines) > self::MAX_ENTRIES) {
            $this->addError('entries', __('blocklist.add.too_many', ['max' => number_format(self::MAX_ENTRIES, 0, ',', ' ')]));

            return;
        }

        $values = [];
        $invalid = [];

        foreach ($lines as $line) {
            $value = BlockedAddress::normalize($line);

            if (is_null($value)) {
                $invalid[] = $line;
            } else {
                $values[$value] = true;
            }
        }

        if ($invalid !== []) {
            $this->addError('entries', __('blocklist.add.invalid', ['lines' => implode(', ', array_map(fn (string $line): string => Str::limit($line, 60), array_slice($invalid, 0, 10))).(count($invalid) > 10 ? ', …' : '')]));

            return;
        }

        $reason = trim($this->reason) === '' ? null : trim($this->reason);
        $added = 0;

        foreach (array_chunk(array_keys($values), 500) as $chunk) {
            $added += BlockedAddress::query()->insertOrIgnore(array_map(fn (string $value): array => [
                'value' => $value,
                'reason' => $reason,
                'created_at' => now(),
                'updated_at' => now(),
            ], $chunk));
        }

        $this->reset('entries', 'reason');
        $this->resetPage();
        unset($this->blockedAddresses);

        Toast::success(trans_choice('blocklist.messages.added', $added, ['count' => $added]));
    }

    public function delete(int $id): void
    {
        $this->authorize(Permission::SubscribersUpdate->value);

        $blockedAddress = BlockedAddress::query()->findOrFail($id);
        $blockedAddress->delete();
        unset($this->blockedAddresses);

        Toast::success(__('blocklist.messages.deleted', ['value' => $blockedAddress->value]));
    }
};
?>

<div class="flex flex-col gap-6">
    <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <h1 class="text-xl font-semibold text-neutral-900 dark:text-neutral-100">{{ __('blocklist.heading') }}</h1>
            <p class="mt-1 max-w-2xl text-sm text-neutral-500 dark:text-neutral-400">{{ __('blocklist.subheading') }}</p>
        </div>

        <div class="w-full sm:w-72">
            <x-input
                type="search"
                name="search"
                icon="magnifying-glass"
                wire:model.live.debounce.300ms="search"
                :placeholder="__('blocklist.search')"
                :aria-label="__('blocklist.search')"
            />
        </div>
    </div>

    @can(\App\Enums\Permission::SubscribersUpdate->value)
        <x-card icon="plus" :heading="__('blocklist.add.heading')" :description="__('blocklist.add.description')">
            <form wire:submit="add" class="flex flex-col gap-4">
                <div class="space-y-2">
                    <label for="entries" class="mb-2 block text-sm font-medium text-neutral-900 dark:text-neutral-100">{{ __('blocklist.add.entries') }}</label>
                    <textarea id="entries" name="entries" rows="4" wire:model="entries" placeholder="spam@example.com&#10;mailinator.com" class="block w-full rounded-lg border border-neutral-200 bg-transparent px-4 py-3 font-mono text-sm text-neutral-900 placeholder:text-neutral-400 focus:border-accent focus:ring-1 focus:ring-accent focus:outline-hidden dark:border-neutral-700 dark:text-neutral-100 dark:placeholder:text-neutral-600"></textarea>
                    @error('entries')
                        <p class="text-sm break-words text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </div>

                <div class="flex flex-col gap-3 sm:flex-row sm:items-end">
                    <div class="min-w-0 flex-1">
                        <x-input name="reason" wire:model="reason" :label="__('blocklist.add.reason')" :placeholder="__('blocklist.add.reason_placeholder')" />
                    </div>
                    <x-button type="submit" variant="primary" icon="plus" data-test="add-to-blocklist">{{ __('blocklist.add.submit') }}</x-button>
                </div>
                @error('reason')
                    <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                @enderror
            </form>
        </x-card>
    @endcan

    <x-table :paginate="$this->blockedAddresses" wire:loading.class="opacity-60" wire:target="search, gotoPage, nextPage, previousPage">
        <x-table.columns>
            <x-table.column>{{ __('blocklist.columns.value') }}</x-table.column>
            <x-table.column>{{ __('blocklist.columns.kind') }}</x-table.column>
            <x-table.column>{{ __('blocklist.columns.reason') }}</x-table.column>
            <x-table.column>{{ __('blocklist.columns.added_at') }}</x-table.column>
            <x-table.column align="end"><span class="sr-only">{{ __('blocklist.columns.actions') }}</span></x-table.column>
        </x-table.columns>

        <x-table.rows>
            @forelse ($this->blockedAddresses as $blockedAddress)
                <x-table.row :key="$blockedAddress->id">
                    <x-table.cell variant="strong">
                        <span class="font-mono text-xs">{{ $blockedAddress->value }}</span>
                        <span class="block text-xs font-normal text-neutral-500 dark:text-neutral-400">{{ trans_choice('blocklist.matching_subscribers', $count = $this->matchingSubscribersCount($blockedAddress), ['count' => number_format($count, 0, ',', ' ')]) }}</span>
                    </x-table.cell>
                    <x-table.cell><x-badge>{{ __('blocklist.kinds.'.(str_contains($blockedAddress->value, '@') ? 'address' : 'domain')) }}</x-badge></x-table.cell>
                    <x-table.cell>{{ $blockedAddress->reason ?? '–' }}</x-table.cell>
                    <x-table.cell>{{ $blockedAddress->created_at?->translatedFormat(__('formats.datetime')) }}</x-table.cell>
                    <x-table.cell align="end">
                        @can(\App\Enums\Permission::SubscribersUpdate->value)
                            <x-button
                                size="sm"
                                variant="ghost"
                                icon="trash"
                                class="text-red-600! hover:bg-red-50! dark:text-red-400! dark:hover:bg-red-500/10!"
                                wire:click="delete({{ $blockedAddress->id }})"
                                :aria-label="__('blocklist.actions.delete')"
                                :title="__('blocklist.actions.delete')"
                                data-test="delete-blocked-address"
                            />
                        @endcan
                    </x-table.cell>
                </x-table.row>
            @empty
                <x-table.empty colspan="5">{{ $search === '' ? __('blocklist.empty') : __('blocklist.no_results') }}</x-table.empty>
            @endforelse
        </x-table.rows>
    </x-table>
</div>
