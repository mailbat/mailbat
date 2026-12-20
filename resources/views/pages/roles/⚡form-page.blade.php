<?php

use App\Enums\Permission;
use Flux\Flux;
use Illuminate\Validation\Rule;
use Laravel\Head\Facades\Head;
use Livewire\Component;
use Spatie\Permission\Models\Role;

new class extends Component
{
    /**
     * The edited role, or null when creating a new one.
     */
    public ?Role $role = null;

    public string $name = '';

    /**
     * The names of the permissions given to the role.
     *
     * @var list<string>
     */
    public array $selectedPermissions = [];

    public function mount(?Role $role = null): void
    {
        $this->role = $role?->exists ? $role : null;

        if ($this->role) {
            $this->name = $this->role->name;
            $this->selectedPermissions = $this->role->permissions->pluck('name')->values()->all();
        }

        Head::title($this->role ? __('roles.meta.edit_title') : __('roles.meta.create_title'));
    }

    /**
     * Select every permission of the group, or clear them all when they are all selected already.
     */
    public function toggleGroup(string $group): void
    {
        $groupPermissions = array_map(
            fn (Permission $permission): string => $permission->value,
            Permission::grouped()[$group] ?? [],
        );

        $this->selectedPermissions = array_values(
            array_diff($groupPermissions, $this->selectedPermissions) === []
                ? array_diff($this->selectedPermissions, $groupPermissions)
                : array_unique([...$this->selectedPermissions, ...$groupPermissions]),
        );
    }

    public function save(): void
    {
        $this->name = trim($this->name);

        $validated = $this->validate([
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('roles', 'name')->where('guard_name', 'web')->ignore($this->role?->id),
            ],
            'selectedPermissions' => ['array'],
            'selectedPermissions.*' => ['string', Rule::in(Permission::values())],
        ], attributes: [
            'name' => __('roles.form.name'),
            'selectedPermissions.*' => __('roles.form.permissions'),
        ]);

        $isNewRole = is_null($this->role);

        $role = $this->role ?? new Role(['guard_name' => 'web']);
        $role->name = $validated['name'];
        $role->save();
        $role->syncPermissions($validated['selectedPermissions']);

        Flux::toast(variant: 'success', text: $isNewRole ? __('roles.messages.created') : __('roles.messages.updated'));

        $this->redirectRoute('roles.index', navigate: true);
    }

    public function delete(): void
    {
        if (is_null($this->role)) {
            return;
        }

        $this->role->delete();

        Flux::toast(variant: 'success', text: __('roles.messages.deleted'));

        $this->redirectRoute('roles.index', navigate: true);
    }
};
?>

<div class="flex max-w-3xl flex-col gap-6">
    <div>
        <a href="{{ route('roles.index') }}" wire:navigate class="inline-flex items-center gap-1.5 text-sm text-neutral-500 transition-colors hover:text-neutral-900 dark:text-neutral-400 dark:hover:text-neutral-100">
            <x-icon.arrow-left class="size-4" />
            {{ __('roles.back') }}
        </a>

        <h1 class="mt-4 text-xl font-semibold text-neutral-900 dark:text-neutral-100">
            {{ $role ? __('roles.meta.edit_title') : __('roles.meta.create_title') }}
        </h1>
        <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">
            {{ $role ? __('roles.form.edit_subheading') : __('roles.form.create_subheading') }}
        </p>
    </div>

    <form wire:submit="save" class="flex flex-col gap-6">
        <div class="space-y-2">
            <x-input
                name="name"
                wire:model="name"
                :label="__('roles.form.name')"
                :placeholder="__('roles.form.name_placeholder')"
                required
                autofocus
            />

            @error('name')
                <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
            @enderror
        </div>

        <fieldset class="space-y-3">
            <legend class="mb-3 text-sm font-medium text-neutral-900 dark:text-neutral-100">{{ __('roles.form.permissions') }}</legend>

            @foreach (\App\Enums\Permission::grouped() as $group => $permissions)
                <div wire:key="permission-group-{{ $group }}" class="rounded-xl border border-neutral-200 dark:border-neutral-800">
                    <div class="flex items-center justify-between border-b border-neutral-200 bg-neutral-50 px-4 py-2.5 dark:border-neutral-800 dark:bg-white/5">
                        <h2 class="text-sm font-medium text-neutral-900 dark:text-neutral-100">{{ __('permissions.groups.'.$group) }}</h2>

                        <x-button size="sm" variant="ghost" wire:click="toggleGroup('{{ $group }}')">
                            {{ __('roles.form.select_all') }}
                        </x-button>
                    </div>

                    <div class="grid gap-3 p-4 sm:grid-cols-2">
                        @foreach ($permissions as $permission)
                            <x-checkbox
                                wire:key="permission-{{ $permission->value }}"
                                id="permission-{{ str_replace('.', '-', $permission->value) }}"
                                wire:model="selectedPermissions"
                                value="{{ $permission->value }}"
                                :label="$permission->label()"
                            />
                        @endforeach
                    </div>
                </div>
            @endforeach

            @error('selectedPermissions.*')
                <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
            @enderror
        </fieldset>

        <div class="flex flex-col-reverse gap-3 sm:flex-row sm:items-center sm:justify-between">
            @if ($role)
                <x-button
                    variant="ghost"
                    icon="trash"
                    class="text-red-600! hover:bg-red-50! dark:text-red-400! dark:hover:bg-red-500/10!"
                    wire:click="delete"
                    wire:confirm="{{ __('roles.form.delete_confirm') }}"
                >
                    {{ __('roles.form.delete') }}
                </x-button>
            @else
                <span></span>
            @endif

            <x-button type="submit" variant="primary">
                {{ __('roles.form.save') }}
            </x-button>
        </div>
    </form>
</div>
