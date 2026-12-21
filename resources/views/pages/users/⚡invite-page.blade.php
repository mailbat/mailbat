<?php

use App\Enums\Permission;
use App\Enums\SystemRole;
use App\Models\Role;
use App\Models\User;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Laravel\Head\Facades\Head;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    public string $name = '';

    public string $email = '';

    /**
     * The names of the roles the invited user gets.
     *
     * @var list<string>
     */
    public array $selectedRoles = [];

    public function mount(): void
    {
        Head::title(__('invitations.form.meta.title'));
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

    /**
     * Whether the signed-in user may give the super admin role: only super admins may.
     */
    #[Computed]
    public function canManageSuperAdmins(): bool
    {
        return (bool) auth()->user()?->hasRole(SystemRole::SuperAdmin->value);
    }

    /**
     * Create the user with the roles and send the invitation. The user has an unknown random password until they
     * set their own through the link.
     */
    public function invite(): void
    {
        $this->authorize(Permission::UsersCreate->value);

        $this->name = trim($this->name);
        $this->email = mb_strtolower(trim($this->email));

        $validated = $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique(User::class, 'email')],
            'selectedRoles' => ['array'],
            'selectedRoles.*' => ['string', Rule::exists('roles', 'name')->where('guard_name', 'web')],
        ], attributes: [
            'name' => __('invitations.form.name'),
            'email' => __('invitations.form.email'),
            'selectedRoles.*' => __('invitations.form.roles'),
        ]);

        if (in_array(SystemRole::SuperAdmin->value, $validated['selectedRoles'], true) && ! $this->canManageSuperAdmins) {
            $this->addError('selectedRoles', __('users.roles.super_admin_only'));

            return;
        }

        $user = DB::transaction(function () use ($validated): User {
            $user = User::query()->create([
                'name' => $validated['name'],
                'email' => $validated['email'],
                'password' => Str::random(64),
            ]);

            $user->syncRoles($validated['selectedRoles']);
            $user->sendInvitation((string) auth()->user()?->name);

            return $user;
        });

        Flux::toast(variant: 'success', text: __('invitations.form.sent', ['email' => $user->email]));

        $this->redirectRoute('users.index', navigate: true);
    }
};
?>

<div class="flex max-w-3xl flex-col gap-6">
    <div>
        <a href="{{ route('users.index') }}" wire:navigate class="inline-flex items-center gap-1.5 text-sm text-neutral-500 transition-colors hover:text-neutral-900 dark:text-neutral-400 dark:hover:text-neutral-100">
            <x-icon.arrow-left class="size-4" />
            {{ __('users.roles.back') }}
        </a>

        <h1 class="mt-4 text-xl font-semibold text-neutral-900 dark:text-neutral-100">{{ __('invitations.form.heading') }}</h1>
        <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">{{ __('invitations.form.subheading', ['days' => \App\Mail\UserInvitationMail::LINK_LIFETIME_IN_DAYS]) }}</p>
    </div>

    <form wire:submit="invite" class="flex flex-col gap-6">
        <x-card :heading="__('invitations.form.details')">
            <div class="grid gap-5 sm:grid-cols-2">
                <div class="space-y-2">
                    <x-input id="invite-name" name="name" wire:model="name" :label="__('invitations.form.name')" autocomplete="off" required />
                    @error('name')
                        <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </div>

                <div class="space-y-2">
                    <x-input id="invite-email" name="email" type="email" wire:model="email" :label="__('invitations.form.email')" autocomplete="off" required />
                    @error('email')
                        <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </div>
            </div>
        </x-card>

        <x-card :heading="__('invitations.form.roles')" :description="__('invitations.form.roles_description')" :flush="$this->roles->isNotEmpty()">
            @if ($this->roles->isEmpty())
                <p class="text-center text-sm text-neutral-500 dark:text-neutral-400">{{ __('users.roles.empty') }}</p>
            @else
                <div class="divide-y divide-neutral-200 dark:divide-neutral-800" role="group" aria-label="{{ __('invitations.form.roles') }}">
                    @foreach ($this->roles as $role)
                        <div wire:key="role-{{ $role->id }}" class="flex items-center justify-between gap-4 px-5 py-3">
                            <x-checkbox
                                id="role-{{ $role->id }}"
                                wire:model="selectedRoles"
                                value="{{ $role->name }}"
                                :label="$role->name"
                                :disabled="$role->isSuperAdmin() && ! $this->canManageSuperAdmins"
                            />

                            <span class="shrink-0 text-xs text-neutral-500 dark:text-neutral-400">{{ __('users.roles.permission_count', ['count' => $role->isSuperAdmin() ? count(\App\Enums\Permission::cases()) : $role->permissions_count]) }}</span>
                        </div>
                    @endforeach
                </div>
            @endif

            @if ($errors->has('selectedRoles') || $errors->has('selectedRoles.*'))
                <div class="space-y-1 px-5 pb-4">
                    @error('selectedRoles')
                        <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                    @error('selectedRoles.*')
                        <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </div>
            @endif
        </x-card>

        <div class="flex justify-end">
            <x-button type="submit" variant="primary" icon="paper-airplane" wire:loading.attr="disabled" wire:target="invite">
                {{ __('invitations.form.submit') }}
            </x-button>
        </div>
    </form>
</div>
