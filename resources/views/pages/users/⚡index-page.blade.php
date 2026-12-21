<?php

use App\Enums\Permission;
use App\Models\User;
use Flux\Flux;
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
     * Send a new invitation to a user who has not accepted theirs yet: the earlier links stop working.
     */
    public function resendInvitation(int $userId): void
    {
        $this->authorize(Permission::UsersCreate->value);

        $user = User::query()->findOrFail($userId);

        if (! $user->hasPendingInvitation()) {
            return;
        }

        $user->sendInvitation((string) auth()->user()?->name);
        unset($this->users);

        Flux::toast(variant: 'success', text: __('invitations.resent', ['email' => $user->email]));
    }

    /**
     * The id of the user the delete confirmation is open for.
     */
    public ?int $userToDelete = null;

    /**
     * The user the delete confirmation is open for.
     */
    #[Computed]
    public function deleteCandidate(): ?User
    {
        return $this->userToDelete ? User::query()->find($this->userToDelete) : null;
    }

    /**
     * Open the delete confirmation for a user of the table.
     */
    public function confirmDelete(int $userId): void
    {
        $this->authorize(Permission::UsersDelete->value);

        $user = User::query()->findOrFail($userId);

        if ($reason = $user->deletionBlockedReasonFor(auth()->user())) {
            Flux::toast(variant: 'danger', text: $reason);

            return;
        }

        $this->userToDelete = $user->id;
        unset($this->deleteCandidate);

        $this->dispatch('open-modal', name: 'delete-user');
    }

    /**
     * Delete the user: they are signed out everywhere, and what they uploaded or imported stays without an owner.
     */
    public function deleteUser(): void
    {
        $this->authorize(Permission::UsersDelete->value);

        $user = User::query()->findOrFail((int) $this->userToDelete);
        $this->userToDelete = null;

        // Checked again: roles may have changed since the confirmation opened.
        if ($reason = $user->deletionBlockedReasonFor(auth()->user())) {
            Flux::toast(variant: 'danger', text: $reason);

            return;
        }

        $user->delete();
        unset($this->users);

        Flux::toast(variant: 'success', text: __('users.delete.deleted', ['name' => $user->name]));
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

        <div class="flex w-full flex-col gap-3 sm:w-auto sm:flex-row sm:items-center">
            @can(\App\Enums\Permission::UsersCreate->value)
                <x-button variant="primary" icon="plus" class="sm:order-last" :href="route('users.invite')" wire:navigate>
                    {{ __('invitations.form.button') }}
                </x-button>
            @endcan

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
                        @if ($user->invitationHasExpired())
                            <span class="rounded-md bg-red-100 px-2 py-0.5 text-xs font-medium text-red-700 dark:bg-red-500/15 dark:text-red-400">{{ __('invitations.status.expired') }}</span>
                        @elseif ($user->hasPendingInvitation())
                            <span class="rounded-md bg-sky-100 px-2 py-0.5 text-xs font-medium text-sky-700 dark:bg-sky-500/15 dark:text-sky-400" title="{{ __('invitations.status.invited_at', ['date' => $user->invited_at->translatedFormat('Y. m. d. H:i')]) }}">{{ __('invitations.status.invited') }}</span>
                        @elseif ($user->hasVerifiedEmail())
                            <span class="rounded-md bg-green-100 px-2 py-0.5 text-xs font-medium text-green-700 dark:bg-green-500/15 dark:text-green-400">{{ __('users.status.verified') }}</span>
                        @else
                            <span class="rounded-md bg-amber-100 px-2 py-0.5 text-xs font-medium text-amber-700 dark:bg-amber-500/15 dark:text-amber-400">{{ __('users.status.unverified') }}</span>
                        @endif
                    </x-table.cell>
                    <x-table.cell>{{ $user->created_at?->translatedFormat('Y. m. d.') }}</x-table.cell>
                    <x-table.cell align="end">
                        @if ($user->hasPendingInvitation())
                            @can(\App\Enums\Permission::UsersCreate->value)
                                <x-button size="sm" variant="ghost" icon="paper-airplane" wire:click="resendInvitation({{ $user->id }})" wire:loading.attr="disabled" wire:target="resendInvitation({{ $user->id }})" data-test="resend-invitation">
                                    {{ __('invitations.resend') }}
                                </x-button>
                            @endcan
                        @endif
                        @can(\App\Enums\Permission::UsersUpdate->value)
                            <x-button size="sm" variant="ghost" icon="shield-check" :href="route('users.roles', $user)" wire:navigate>
                                {{ __('users.actions.roles') }}
                            </x-button>
                        @endcan

                        @can(\App\Enums\Permission::UsersDelete->value)
                            @php($deletionBlockedReason = $user->deletionBlockedReasonFor(auth()->user()))
                            <x-button
                                size="sm"
                                variant="ghost"
                                icon="trash"
                                class="text-red-600! hover:bg-red-50! disabled:text-neutral-400! dark:text-red-400! dark:hover:bg-red-500/10!"
                                wire:click="confirmDelete({{ $user->id }})"
                                :disabled="$deletionBlockedReason !== null"
                                :aria-label="__('users.delete.button')"
                                :title="$deletionBlockedReason ?? __('users.delete.button')"
                                data-test="delete-user"
                            />
                        @endcan
                    </x-table.cell>
                </x-table.row>
            @empty
                <x-table.empty colspan="6">{{ __('users.empty') }}</x-table.empty>
            @endforelse
        </x-table.rows>
    </x-table>

    @can(\App\Enums\Permission::UsersDelete->value)
        <x-modal.confirm
            name="delete-user"
            action="deleteUser"
            :heading="__('users.delete.heading')"
            :confirm-label="__('users.delete.confirm')"
        >
            @if ($candidate = $this->deleteCandidate)
                {{ __('users.delete.message', ['name' => $candidate->name, 'email' => $candidate->email]) }}
            @endif
        </x-modal.confirm>
    @endcan
</div>
