<?php

use App\Enums\SystemRole;
use Illuminate\Database\Eloquent\Collection;
use Laravel\Head\Facades\Head;
use Livewire\Attributes\Computed;
use Livewire\Component;
use App\Models\Role;

new class extends Component
{
    public function mount(): void
    {
        Head::title(__('roles.meta.title'));
    }

    /**
     * @return Collection<int, Role>
     */
    #[Computed]
    public function roles(): Collection
    {
        return Role::query()
            ->withCount(['permissions', 'users'])
            ->orderByRaw('name = ? desc', [SystemRole::SuperAdmin->value])
            ->orderBy('name')
            ->get();
    }
};
?>

<div class="flex flex-col gap-6">
    <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <h1 class="text-xl font-semibold text-neutral-900 dark:text-neutral-100">{{ __('roles.heading') }}</h1>
            <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">{{ __('roles.subheading') }}</p>
        </div>

        @can(\App\Enums\Permission::RolesCreate->value)
            <x-button variant="primary" icon="plus" :href="route('roles.create')" wire:navigate>
                {{ __('roles.create') }}
            </x-button>
        @endcan
    </div>

    <x-table>
        <x-table.columns>
            <x-table.column>{{ __('roles.columns.name') }}</x-table.column>
            <x-table.column>{{ __('roles.columns.permissions') }}</x-table.column>
            <x-table.column>{{ __('roles.columns.users') }}</x-table.column>
            <x-table.column align="end"><span class="sr-only">{{ __('roles.edit') }}</span></x-table.column>
        </x-table.columns>

        <x-table.rows>
            @forelse ($this->roles as $role)
                <x-table.row :key="$role->id">
                    <x-table.cell variant="strong">
                        <div class="flex items-center gap-3">
                            <span class="flex size-8 shrink-0 items-center justify-center rounded-full bg-accent/15 text-accent-content">
                                <x-icon.shield-check class="size-4" />
                            </span>
                            <span class="truncate">{{ $role->name }}</span>

                            @if ($role->isSystemRole())
                                <span class="inline-flex items-center gap-1 rounded-md bg-accent/15 px-2 py-0.5 text-xs font-medium text-accent-content">
                                    <x-icon.lock-closed class="size-3" />
                                    {{ __('roles.system') }}
                                </span>
                            @endif
                        </div>
                    </x-table.cell>
                    <x-table.cell>{{ $role->permissions_count }} / {{ count(\App\Enums\Permission::cases()) }}</x-table.cell>
                    <x-table.cell>{{ $role->users_count }}</x-table.cell>
                    <x-table.cell align="end">
                        @can(\App\Enums\Permission::RolesUpdate->value)
                            <x-button size="sm" variant="ghost" icon="pencil-square" :href="route('roles.edit', $role)" wire:navigate>
                                {{ __('roles.edit') }}
                            </x-button>
                        @endcan
                    </x-table.cell>
                </x-table.row>
            @empty
                <x-table.empty colspan="4">{{ __('roles.empty') }}</x-table.empty>
            @endforelse
        </x-table.rows>
    </x-table>
</div>
