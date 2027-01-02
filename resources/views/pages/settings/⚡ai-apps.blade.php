<?php

use App\Actions\ConnectedAiApps;
use App\Livewire\Toast;
use Illuminate\Support\Collection;
use Laravel\Head\Facades\Head;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component {
    /**
     * The OAuth client of the app the revoke confirmation is open for.
     */
    public ?string $appToRevoke = null;

    public function mount(): void
    {
        Head::title(__('account_settings.ai_apps.meta.title'));
    }

    /**
     * @return Collection<int, array{client_id: string, name: string, connected_at: \Carbon\CarbonImmutable}>
     */
    #[Computed]
    public function apps(): Collection
    {
        return app(ConnectedAiApps::class)->of(auth()->user());
    }

    /**
     * @return array{client_id: string, name: string, connected_at: \Carbon\CarbonImmutable}|null
     */
    #[Computed]
    public function revokeCandidate(): ?array
    {
        return $this->apps->firstWhere('client_id', $this->appToRevoke);
    }

    public function confirmRevoke(string $clientId): void
    {
        $this->appToRevoke = $this->apps->firstWhere('client_id', $clientId)['client_id'] ?? null;
        unset($this->revokeCandidate);

        if ($this->appToRevoke) {
            $this->dispatch('open-modal', name: 'revoke-ai-app');
        }
    }

    /**
     * Only the signed-in user's own connections can be revoked: the apps are looked up among them.
     */
    public function revoke(ConnectedAiApps $connectedAiApps): void
    {
        $app = $this->apps->firstWhere('client_id', $this->appToRevoke);
        $this->appToRevoke = null;

        if (is_null($app)) {
            return;
        }

        $connectedAiApps->revoke(auth()->user(), $app['client_id']);
        unset($this->apps, $this->revokeCandidate);

        Toast::success(__('account_settings.ai_apps.revoked', ['name' => $app['name']]));
    }
}; ?>

<x-pages::settings.layout current="ai-apps">
    <x-card icon="share" :heading="__('account_settings.ai_apps.connect.heading')" :description="__('account_settings.ai_apps.connect.description')">
        <div class="flex flex-col gap-5">
            <div class="flex flex-col gap-2 sm:flex-row sm:items-center" x-data="{ copied: false, url: @js(route('mcp')) }" data-test="mcp-url">
                <div class="min-w-0 flex-1">
                    <x-input name="mcp-url" :value="route('mcp')" readonly x-on:focus="$el.select()" class="font-mono text-xs" :aria-label="__('account_settings.ai_apps.connect.url')" />
                </div>

                <x-button size="sm" icon="document-duplicate" x-on:click="navigator.clipboard.writeText(url).then(() => { copied = true; setTimeout(() => copied = false, 1500) })">
                    <span x-show="! copied">{{ __('account_settings.ai_apps.connect.copy') }}</span>
                    <span x-show="copied" x-cloak>{{ __('account_settings.ai_apps.connect.copied') }}</span>
                </x-button>
            </div>

            <div class="grid gap-4 sm:grid-cols-2">
                @foreach (['claude', 'chatgpt'] as $client)
                    <div wire:key="guide-{{ $client }}" class="rounded-lg border border-neutral-200 p-4 dark:border-neutral-800">
                        <p class="text-sm font-medium text-neutral-900 dark:text-neutral-100">{{ __("account_settings.ai_apps.connect.{$client}.heading") }}</p>
                        <p class="mt-1 text-sm text-neutral-600 dark:text-neutral-400">{{ __("account_settings.ai_apps.connect.{$client}.steps") }}</p>
                    </div>
                @endforeach
            </div>

            <p class="text-sm text-neutral-500 dark:text-neutral-400">{{ __('account_settings.ai_apps.connect.permissions') }}</p>
        </div>
    </x-card>

    <x-card icon="server-stack" :heading="__('account_settings.ai_apps.connected.heading')" :description="__('account_settings.ai_apps.connected.description')" flush>
        <x-table>
            <x-table.columns>
                <x-table.column>{{ __('account_settings.ai_apps.connected.name') }}</x-table.column>
                <x-table.column>{{ __('account_settings.ai_apps.connected.connected_at') }}</x-table.column>
                <x-table.column align="end"><span class="sr-only">{{ __('account_settings.ai_apps.connected.actions') }}</span></x-table.column>
            </x-table.columns>

            <x-table.rows>
                @forelse ($this->apps as $app)
                    <x-table.row :key="$app['client_id']">
                        <x-table.cell variant="strong">{{ $app['name'] }}</x-table.cell>
                        <x-table.cell>{{ $app['connected_at']->isoFormat('LLL') }}</x-table.cell>
                        <x-table.cell align="end">
                            <x-button
                                size="sm"
                                variant="ghost"
                                icon="trash"
                                class="text-red-600! hover:bg-red-50! dark:text-red-400! dark:hover:bg-red-500/10!"
                                wire:click="confirmRevoke('{{ $app['client_id'] }}')"
                                :aria-label="__('account_settings.ai_apps.revoke.button')"
                                :title="__('account_settings.ai_apps.revoke.button')"
                                data-test="revoke-ai-app"
                            />
                        </x-table.cell>
                    </x-table.row>
                @empty
                    <x-table.empty colspan="3">{{ __('account_settings.ai_apps.connected.empty') }}</x-table.empty>
                @endforelse
            </x-table.rows>
        </x-table>
    </x-card>

    <x-modal.confirm
        name="revoke-ai-app"
        action="revoke"
        :heading="__('account_settings.ai_apps.revoke.heading')"
        :confirm-label="__('account_settings.ai_apps.revoke.confirm')"
    >
        @if ($candidate = $this->revokeCandidate)
            {{ __('account_settings.ai_apps.revoke.message', ['name' => $candidate['name']]) }}
        @endif
    </x-modal.confirm>
</x-pages::settings.layout>
