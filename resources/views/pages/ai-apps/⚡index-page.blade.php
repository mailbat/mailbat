<?php

use App\Actions\ConnectedAiApps;
use App\Enums\Permission;
use App\Livewire\Toast;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Laravel\Head\Facades\Head;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * Integrations → AI apps: the AI apps every user connected to the MCP server, and revoking them, e.g. for a user who
 * left or an app nobody recognizes. A user sees and revokes their own under Profile settings → AI apps.
 */
new class extends Component
{
    /**
     * The connection the revoke confirmation is open for: the id of the user and of the app.
     *
     * @var array{user_id: int, client_id: string}|null
     */
    public ?array $connectionToRevoke = null;

    public function mount(): void
    {
        Head::title(__('ai_apps.meta.title'));
    }

    /**
     * @return Collection<int, array{user_id: int, user_name: string, user_email: string, client_id: string, name: string, verified_host: string|null, connected_at: CarbonImmutable}>
     */
    #[Computed]
    public function connections(): Collection
    {
        return app(ConnectedAiApps::class)->everyone();
    }

    /**
     * @return array{user_id: int, user_name: string, user_email: string, client_id: string, name: string, verified_host: string|null, connected_at: CarbonImmutable}|null
     */
    #[Computed]
    public function revokeCandidate(): ?array
    {
        return is_null($this->connectionToRevoke) ? null : $this->find($this->connectionToRevoke['user_id'], $this->connectionToRevoke['client_id']);
    }

    public function confirmRevoke(int $userId, string $clientId): void
    {
        $this->authorize(Permission::AiAppsRevoke->value);

        $connection = $this->find($userId, $clientId);
        $this->connectionToRevoke = $connection ? ['user_id' => $connection['user_id'], 'client_id' => $connection['client_id']] : null;
        unset($this->revokeCandidate);

        if ($this->connectionToRevoke) {
            $this->dispatch('open-modal', name: 'revoke-ai-app');
        }
    }

    public function revoke(ConnectedAiApps $connectedAiApps): void
    {
        $this->authorize(Permission::AiAppsRevoke->value);

        $connection = $this->revokeCandidate;
        $this->connectionToRevoke = null;

        if (is_null($connection)) {
            return;
        }

        $connectedAiApps->revoke(User::query()->findOrFail($connection['user_id']), $connection['client_id']);
        unset($this->connections, $this->revokeCandidate);

        Toast::success(__('ai_apps.revoked', ['name' => $connection['name'], 'user' => $connection['user_name']]));
    }

    /**
     * The connection of the user and the app among the connected ones, so only a listed one can be revoked.
     *
     * @return array{user_id: int, user_name: string, user_email: string, client_id: string, name: string, verified_host: string|null, connected_at: CarbonImmutable}|null
     */
    private function find(int $userId, string $clientId): ?array
    {
        return $this->connections->first(fn (array $connection): bool => $connection['user_id'] === $userId && $connection['client_id'] === $clientId);
    }
};
?>

<div class="flex flex-col gap-6">
    <div>
        <h1 class="text-xl font-semibold text-neutral-900 dark:text-neutral-100">{{ __('ai_apps.heading') }}</h1>
        <p class="mt-1 max-w-2xl text-sm text-neutral-500 dark:text-neutral-400">{{ __('ai_apps.subheading') }}</p>
        <p class="mt-2 text-sm text-neutral-500 dark:text-neutral-400">
            {{ __('ai_apps.server', ['url' => route('mcp')]) }}
            @can(\App\Enums\Permission::SettingsView->value)
                <a href="{{ route('system-settings.edit', ['group' => 'mcp']) }}" class="text-accent-content underline" wire:navigate>{{ __('ai_apps.restriction') }}</a>
            @endcan
        </p>
    </div>

    <x-table>
        <x-table.columns>
            <x-table.column>{{ __('ai_apps.columns.app') }}</x-table.column>
            <x-table.column>{{ __('ai_apps.columns.user') }}</x-table.column>
            <x-table.column>{{ __('ai_apps.columns.connected_at') }}</x-table.column>
            <x-table.column align="end"><span class="sr-only">{{ __('ai_apps.columns.actions') }}</span></x-table.column>
        </x-table.columns>

        <x-table.rows>
            @forelse ($this->connections as $connection)
                <x-table.row :key="$connection['user_id'].'-'.$connection['client_id']">
                    <x-table.cell variant="strong">
                        {{ $connection['name'] }}
                        <span class="block text-xs font-normal text-neutral-500 dark:text-neutral-400">
                            {{ $connection['verified_host'] ? __('ai_apps.verified', ['host' => $connection['verified_host']]) : __('ai_apps.unverified') }}
                        </span>
                    </x-table.cell>
                    <x-table.cell>
                        {{ $connection['user_name'] }}
                        <span class="block text-xs text-neutral-500 dark:text-neutral-400">{{ $connection['user_email'] }}</span>
                    </x-table.cell>
                    <x-table.cell>{{ $connection['connected_at']->isoFormat('LLL') }}</x-table.cell>
                    <x-table.cell align="end">
                        @can(\App\Enums\Permission::AiAppsRevoke->value)
                            <x-button
                                size="sm"
                                variant="ghost"
                                icon="trash"
                                class="text-red-600! hover:bg-red-50! dark:text-red-400! dark:hover:bg-red-500/10!"
                                wire:click="confirmRevoke({{ $connection['user_id'] }}, '{{ $connection['client_id'] }}')"
                                :aria-label="__('ai_apps.revoke.button')"
                                :title="__('ai_apps.revoke.button')"
                                data-test="revoke-ai-app"
                            />
                        @endcan
                    </x-table.cell>
                </x-table.row>
            @empty
                <x-table.empty colspan="4">{{ __('ai_apps.empty') }}</x-table.empty>
            @endforelse
        </x-table.rows>
    </x-table>

    @can(\App\Enums\Permission::AiAppsRevoke->value)
        <x-modal.confirm
            name="revoke-ai-app"
            action="revoke"
            :heading="__('ai_apps.revoke.heading')"
            :confirm-label="__('ai_apps.revoke.confirm')"
        >
            @if ($candidate = $this->revokeCandidate)
                {{ __('ai_apps.revoke.message', ['name' => $candidate['name'], 'user' => $candidate['user_name']]) }}
            @endif
        </x-modal.confirm>
    @endcan
</div>
