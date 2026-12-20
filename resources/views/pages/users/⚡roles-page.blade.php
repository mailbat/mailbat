<?php

use App\Enums\Permission;
use App\Enums\SystemRole;
use App\Models\Role;
use App\Models\User;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Head\Facades\Head;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    public User $user;

    /**
     * The names of the roles given to the user.
     *
     * @var list<string>
     */
    public array $selectedRoles = [];

    public function mount(User $user): void
    {
        $this->user = $user;
        $this->selectedRoles = $user->getRoleNames()->values()->all();

        Head::title(__('users.roles.meta.title'));
    }

    /**
     * Every role that can be given, the system roles first.
     *
     * @return Collection<int, Role>
     */
    #[Computed]
    public function roles(): Collection
    {
        return Role::query()
            ->where('guard_name', 'web')
            ->withCount('permissions')
            ->orderByRaw('name = ? desc', [SystemRole::SuperAdmin->value])
            ->orderBy('name')
            ->get();
    }

    public function save(): void
    {
        $this->authorize(Permission::UsersUpdate->value);

        $validated = $this->validate([
            'selectedRoles' => ['array'],
            'selectedRoles.*' => ['string', Rule::exists('roles', 'name')->where('guard_name', 'web')],
        ], attributes: [
            'selectedRoles.*' => __('users.roles.label'),
        ]);

        $this->ensureOnlySuperAdminsChangeTheSuperAdminRole($validated['selectedRoles']);
        $this->ensureASuperAdminRemains($validated['selectedRoles']);

        $this->user->syncRoles($validated['selectedRoles']);

        Flux::toast(variant: 'success', text: __('users.roles.saved'));

        $this->redirectRoute('users.index', navigate: true);
    }

    /**
     * Whether the signed-in user may give or take the super admin role: only super admins may, so nobody can
     * raise themselves (or anyone else) above their own permissions.
     */
    public function canManageSuperAdmins(): bool
    {
        return (bool) auth()->user()?->hasRole(SystemRole::SuperAdmin->value);
    }

    /**
     * @param  list<string>  $selectedRoles
     *
     * @throws ValidationException
     */
    private function ensureOnlySuperAdminsChangeTheSuperAdminRole(array $selectedRoles): void
    {
        $superAdmin = SystemRole::SuperAdmin->value;
        $isChangingSuperAdmin = in_array($superAdmin, $selectedRoles, true) !== $this->user->hasRole($superAdmin);

        if ($isChangingSuperAdmin && ! $this->canManageSuperAdmins()) {
            throw ValidationException::withMessages([
                'selectedRoles' => __('users.roles.super_admin_only'),
            ]);
        }
    }

    /**
     * Refuse to take the super admin role from its last holder, or nobody could manage the application any more.
     *
     * @param  list<string>  $selectedRoles
     *
     * @throws ValidationException
     */
    private function ensureASuperAdminRemains(array $selectedRoles): void
    {
        $superAdmin = SystemRole::SuperAdmin->value;

        if (in_array($superAdmin, $selectedRoles, true) || ! $this->user->hasRole($superAdmin)) {
            return;
        }

        if (User::role($superAdmin)->whereKeyNot($this->user->getKey())->doesntExist()) {
            throw ValidationException::withMessages([
                'selectedRoles' => __('users.roles.last_super_admin'),
            ]);
        }
    }
};
?>

<div class="flex max-w-3xl flex-col gap-6">
    <div>
        <a href="{{ route('users.index') }}" wire:navigate class="inline-flex items-center gap-1.5 text-sm text-neutral-500 transition-colors hover:text-neutral-900 dark:text-neutral-400 dark:hover:text-neutral-100">
            <x-icon.arrow-left class="size-4" />
            {{ __('users.roles.back') }}
        </a>

        <h1 class="mt-4 text-xl font-semibold text-neutral-900 dark:text-neutral-100">{{ __('users.roles.heading') }}</h1>
        <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">{{ __('users.roles.subheading') }}</p>
    </div>

    <x-card>
        <div class="flex items-center gap-3">
            <span class="flex size-10 shrink-0 items-center justify-center rounded-full bg-accent/15 text-sm font-semibold text-accent-content">
                {{ $user->initials() }}
            </span>
            <div class="min-w-0 text-sm leading-tight">
                <div class="truncate font-medium text-neutral-900 dark:text-neutral-100">{{ $user->name }}</div>
                <div class="truncate text-neutral-500 dark:text-neutral-400">{{ $user->email }}</div>
            </div>
        </div>
    </x-card>

    <form wire:submit="save">
        <x-card :heading="__('users.roles.label')" :flush="$this->roles->isNotEmpty()">
            @if ($this->roles->isEmpty())
                <div class="text-center text-sm text-neutral-500 dark:text-neutral-400">
                    <p>{{ __('users.roles.empty') }}</p>
                    <x-button size="sm" variant="primary" icon="plus" class="mt-3" :href="route('roles.create')" wire:navigate>
                        {{ __('users.roles.create_role') }}
                    </x-button>
                </div>
            @else
                <div class="divide-y divide-neutral-200 dark:divide-neutral-800" role="group" aria-label="{{ __('users.roles.label') }}">
                    @foreach ($this->roles as $role)
                        <div wire:key="role-{{ $role->id }}" class="flex items-center justify-between gap-4 px-5 py-3">
                            <x-checkbox
                                id="role-{{ $role->id }}"
                                wire:model="selectedRoles"
                                value="{{ $role->name }}"
                                :label="$role->name"
                                :disabled="$role->isSuperAdmin() && ! $this->canManageSuperAdmins()"
                            />

                            <div class="flex shrink-0 items-center gap-2 text-xs text-neutral-500 dark:text-neutral-400">
                                @if ($role->isSystemRole())
                                    <span class="inline-flex items-center gap-1 rounded-md bg-accent/15 px-2 py-0.5 font-medium text-accent-content">
                                        <x-icon.lock-closed class="size-3" />
                                        {{ __('roles.system') }}
                                    </span>
                                @endif

                                <span>{{ __('users.roles.permission_count', ['count' => $role->isSuperAdmin() ? count(\App\Enums\Permission::cases()) : $role->permissions_count]) }}</span>
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif

            @if ($errors->has('selectedRoles') || $errors->has('selectedRoles.*'))
                <div @class(['space-y-1', 'px-5 pb-4' => $this->roles->isNotEmpty(), 'mt-3' => $this->roles->isEmpty()])>
                    @error('selectedRoles')
                        <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                    @error('selectedRoles.*')
                        <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </div>
            @endif

            @if ($this->roles->isNotEmpty())
                <x-slot:footer>
                    <x-button type="submit" variant="primary">
                        {{ __('users.roles.save') }}
                    </x-button>
                </x-slot:footer>
            @endif
        </x-card>
    </form>
</div>
