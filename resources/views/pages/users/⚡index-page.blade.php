<?php

use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Laravel\Head\Facades\Head;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new class extends Component
{
    use WithPagination;

    /**
     * The columns the table may be sorted by.
     *
     * @var list<string>
     */
    private const array SORTABLE_COLUMNS = ['name', 'email', 'created_at'];

    #[Url(except: '')]
    public string $search = '';

    #[Url(except: 'name')]
    public string $sortBy = 'name';

    #[Url(except: 'asc')]
    public string $sortDirection = 'asc';

    public function mount(): void
    {
        Head::title(__('users.meta.title'));
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    /**
     * Sort by the given column, or flip the direction when it is already the sorted one.
     */
    public function sort(string $column): void
    {
        if (! in_array($column, self::SORTABLE_COLUMNS, true)) {
            return;
        }

        if ($this->sortBy === $column) {
            $this->sortDirection = $this->sortDirection === 'asc' ? 'desc' : 'asc';
        } else {
            $this->sortBy = $column;
            $this->sortDirection = 'asc';
        }

        $this->resetPage();
    }

    /**
     * @return LengthAwarePaginator<int, User>
     */
    #[Computed]
    public function users(): LengthAwarePaginator
    {
        // URL parameters can be tampered with, so only whitelisted values reach the query.
        $sortBy = in_array($this->sortBy, self::SORTABLE_COLUMNS, true) ? $this->sortBy : 'name';
        $sortDirection = $this->sortDirection === 'desc' ? 'desc' : 'asc';

        return User::query()
            ->with('roles')
            ->when(trim($this->search) !== '', function ($query): void {
                $search = '%'.trim($this->search).'%';

                $query->where(fn ($query) => $query
                    ->where('name', 'like', $search)
                    ->orWhere('email', 'like', $search));
            })
            ->orderBy($sortBy, $sortDirection)
            ->orderBy('id')
            ->paginate(15);
    }
};
?>

<div class="flex flex-col gap-6">
    <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <h1 class="text-xl font-semibold text-neutral-900 dark:text-neutral-100">{{ __('users.heading') }}</h1>
            <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">{{ __('users.subheading') }}</p>
        </div>

        <div class="w-full sm:w-72">
            <x-input
                type="search"
                name="search"
                icon="magnifying-glass"
                wire:model.live.debounce.300ms="search"
                :placeholder="__('users.search')"
                :aria-label="__('users.search')"
            />
        </div>
    </div>

    <x-table :paginate="$this->users" wire:loading.class="opacity-60" wire:target="search, sort, gotoPage, nextPage, previousPage">
        <x-table.columns>
            <x-table.column sortable :sorted="$sortBy === 'name'" :direction="$sortDirection" wire:click="sort('name')">
                {{ __('users.columns.name') }}
            </x-table.column>
            <x-table.column sortable :sorted="$sortBy === 'email'" :direction="$sortDirection" wire:click="sort('email')">
                {{ __('users.columns.email') }}
            </x-table.column>
            <x-table.column>{{ __('users.columns.roles') }}</x-table.column>
            <x-table.column>{{ __('users.columns.status') }}</x-table.column>
            <x-table.column sortable :sorted="$sortBy === 'created_at'" :direction="$sortDirection" wire:click="sort('created_at')">
                {{ __('users.columns.created_at') }}
            </x-table.column>
            <x-table.column align="end"><span class="sr-only">{{ __('users.actions.roles') }}</span></x-table.column>
        </x-table.columns>

        <x-table.rows>
            @forelse ($this->users as $user)
                <x-table.row :key="$user->id">
                    <x-table.cell variant="strong">
                        <div class="flex items-center gap-3">
                            <span class="flex size-8 shrink-0 items-center justify-center rounded-full bg-accent/15 text-xs font-semibold text-accent-content">
                                {{ $user->initials() }}
                            </span>
                            <span class="truncate">{{ $user->name }}</span>
                        </div>
                    </x-table.cell>
                    <x-table.cell>{{ $user->email }}</x-table.cell>
                    <x-table.cell>
                        <div class="flex flex-wrap gap-1">
                            @forelse ($user->roles as $role)
                                <span class="rounded-md bg-neutral-100 px-2 py-0.5 text-xs font-medium text-neutral-700 dark:bg-white/10 dark:text-neutral-300">{{ $role->name }}</span>
                            @empty
                                <span class="text-neutral-400 dark:text-neutral-500">&ndash;</span>
                            @endforelse
                        </div>
                    </x-table.cell>
                    <x-table.cell>
                        @if ($user->hasVerifiedEmail())
                            <span class="rounded-md bg-green-100 px-2 py-0.5 text-xs font-medium text-green-700 dark:bg-green-500/15 dark:text-green-400">{{ __('users.status.verified') }}</span>
                        @else
                            <span class="rounded-md bg-amber-100 px-2 py-0.5 text-xs font-medium text-amber-700 dark:bg-amber-500/15 dark:text-amber-400">{{ __('users.status.unverified') }}</span>
                        @endif
                    </x-table.cell>
                    <x-table.cell>{{ $user->created_at?->translatedFormat('Y. m. d.') }}</x-table.cell>
                    <x-table.cell align="end">
                        @can(\App\Enums\Permission::UsersUpdate->value)
                            <x-button size="sm" variant="ghost" icon="shield-check" :href="route('users.roles', $user)" wire:navigate>
                                {{ __('users.actions.roles') }}
                            </x-button>
                        @endcan
                    </x-table.cell>
                </x-table.row>
            @empty
                <x-table.empty colspan="6">{{ __('users.empty') }}</x-table.empty>
            @endforelse
        </x-table.rows>
    </x-table>
</div>
