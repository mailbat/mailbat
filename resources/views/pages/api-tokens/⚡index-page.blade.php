<?php

use App\Enums\ApiAbility;
use App\Enums\Permission;
use App\Livewire\Toast;
use App\Models\ApiToken;
use Illuminate\Support\Collection;
use Laravel\Head\Facades\Head;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    public string $name = '';

    /**
     * The ApiAbility values the new token gets.
     *
     * @var list<string>
     */
    public array $abilities = [];

    /**
     * How many days the new token is valid for; empty: it does not expire.
     */
    public string $expiresInDays = '';

    /**
     * The plain text of the token that was just created: it is shown once, and cannot be read again.
     */
    public ?string $newToken = null;

    /**
     * The uuid of the token the revoke confirmation is open for.
     */
    public ?string $tokenToRevoke = null;

    public function mount(): void
    {
        Head::title(__('api_tokens.meta.title'));

        $this->abilities = [ApiAbility::SubscribersRead->value, ApiAbility::SubscribersWrite->value, ApiAbility::ListsRead->value];
    }

    /**
     * @return Collection<int, ApiToken>
     */
    #[Computed]
    public function tokens(): Collection
    {
        return ApiToken::query()->with('user')->latest('id')->get();
    }

    #[Computed]
    public function revokeCandidate(): ?ApiToken
    {
        return $this->tokenToRevoke ? ApiToken::query()->where('uuid', $this->tokenToRevoke)->first() : null;
    }

    /**
     * The endpoints of the API: the method, the path after /api/v1, the ability it needs and the key of its description.
     *
     * @return list<array{method: string, path: string, ability: ApiAbility, key: string}>
     */
    #[Computed]
    public function endpoints(): array
    {
        return [
            ['method' => 'GET', 'path' => '/lists', 'ability' => ApiAbility::ListsRead, 'key' => 'lists_index'],
            ['method' => 'GET', 'path' => '/subscribers', 'ability' => ApiAbility::SubscribersRead, 'key' => 'subscribers_index'],
            ['method' => 'GET', 'path' => '/subscribers/{id}', 'ability' => ApiAbility::SubscribersRead, 'key' => 'subscribers_show'],
            ['method' => 'POST', 'path' => '/subscribers', 'ability' => ApiAbility::SubscribersWrite, 'key' => 'subscribers_store'],
            ['method' => 'PATCH', 'path' => '/subscribers/{id}', 'ability' => ApiAbility::SubscribersWrite, 'key' => 'subscribers_update'],
            ['method' => 'PUT', 'path' => '/subscribers/{id}/lists/{list}', 'ability' => ApiAbility::SubscribersWrite, 'key' => 'subscribers_lists_add'],
            ['method' => 'DELETE', 'path' => '/subscribers/{id}/lists/{list}', 'ability' => ApiAbility::SubscribersWrite, 'key' => 'subscribers_lists_remove'],
            ['method' => 'DELETE', 'path' => '/subscribers/{id}', 'ability' => ApiAbility::SubscribersDelete, 'key' => 'subscribers_destroy'],
            ['method' => 'GET', 'path' => '/campaigns', 'ability' => ApiAbility::CampaignsRead, 'key' => 'campaigns_index'],
            ['method' => 'GET', 'path' => '/campaigns/{id}', 'ability' => ApiAbility::CampaignsRead, 'key' => 'campaigns_show'],
            ['method' => 'POST', 'path' => '/campaigns', 'ability' => ApiAbility::CampaignsWrite, 'key' => 'campaigns_store'],
            ['method' => 'POST', 'path' => '/campaigns/{id}/start', 'ability' => ApiAbility::CampaignsSend, 'key' => 'campaigns_start'],
            ['method' => 'POST', 'path' => '/campaigns/{id}/pause', 'ability' => ApiAbility::CampaignsSend, 'key' => 'campaigns_pause'],
            ['method' => 'POST', 'path' => '/campaigns/{id}/resume', 'ability' => ApiAbility::CampaignsSend, 'key' => 'campaigns_resume'],
            ['method' => 'POST', 'path' => '/campaigns/{id}/stop', 'ability' => ApiAbility::CampaignsSend, 'key' => 'campaigns_stop'],
            ['method' => 'GET', 'path' => '/campaigns/{id}/stats', 'ability' => ApiAbility::StatsRead, 'key' => 'campaigns_stats'],
            ['method' => 'GET', 'path' => '/segments', 'ability' => ApiAbility::CampaignsRead, 'key' => 'segments_index'],
            ['method' => 'POST', 'path' => '/tx', 'ability' => ApiAbility::TransactionalSend, 'key' => 'tx_store'],
            ['method' => 'GET', 'path' => '/tx/{id}', 'ability' => ApiAbility::TransactionalSend, 'key' => 'tx_show'],
        ];
    }

    public function create(): void
    {
        $this->authorize(Permission::ApiTokensCreate->value);

        $this->name = trim($this->name);

        $validated = $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'abilities' => ['required', 'array', 'min:1'],
            'abilities.*' => ['string', 'in:'.implode(',', ApiAbility::values())],
            'expiresInDays' => ['nullable', 'in:30,90,365'],
        ], attributes: [
            'name' => __('api_tokens.form.name'),
            'abilities' => __('api_tokens.form.abilities'),
            'expiresInDays' => __('api_tokens.form.expires'),
        ]);

        [, $this->newToken] = ApiToken::issue(
            auth()->user(),
            $validated['name'],
            $validated['abilities'],
            $validated['expiresInDays'] ? now()->addDays((int) $validated['expiresInDays']) : null,
        );

        $this->reset('name', 'expiresInDays');
        unset($this->tokens);

        $this->dispatch('close-modal', name: 'create-api-token');
        Toast::success(__('api_tokens.messages.created'));
    }

    public function dismissNewToken(): void
    {
        $this->newToken = null;
    }

    public function confirmRevoke(string $uuid): void
    {
        $this->authorize(Permission::ApiTokensDelete->value);

        $this->tokenToRevoke = ApiToken::query()->where('uuid', $uuid)->firstOrFail()->uuid;
        unset($this->revokeCandidate);

        $this->dispatch('open-modal', name: 'revoke-api-token');
    }

    public function revoke(): void
    {
        $this->authorize(Permission::ApiTokensDelete->value);

        $token = ApiToken::query()->where('uuid', $this->tokenToRevoke)->firstOrFail();
        $this->tokenToRevoke = null;

        $token->delete();
        unset($this->tokens);

        Toast::success(__('api_tokens.messages.revoked', ['name' => $token->name]));
    }
};
?>

<div class="flex flex-col gap-6">
    <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <h1 class="text-xl font-semibold text-neutral-900 dark:text-neutral-100">{{ __('api_tokens.heading') }}</h1>
            <p class="mt-1 max-w-2xl text-sm text-neutral-500 dark:text-neutral-400">{{ __('api_tokens.subheading') }}</p>
        </div>

        @can(\App\Enums\Permission::ApiTokensCreate->value)
            <x-button variant="primary" icon="plus" x-on:click="$dispatch('open-modal', { name: 'create-api-token' })" data-test="create-api-token">
                {{ __('api_tokens.create') }}
            </x-button>
        @endcan
    </div>

    @if ($newToken)
        <div class="flex flex-col gap-3 rounded-xl border border-green-200 bg-green-50 p-4 dark:border-green-500/30 dark:bg-green-500/10" x-data="{ copied: false, token: @js($newToken) }" data-test="new-api-token">
            <div>
                <p class="text-sm font-medium text-green-900 dark:text-green-200">{{ __('api_tokens.new_token.heading') }}</p>
                <p class="mt-0.5 text-sm text-green-800 dark:text-green-300">{{ __('api_tokens.new_token.description') }}</p>
            </div>

            <div class="flex flex-col gap-2 sm:flex-row sm:items-center">
                <div class="min-w-0 flex-1">
                    <x-input name="new-token" :value="$newToken" readonly x-on:focus="$el.select()" class="font-mono text-xs" :aria-label="__('api_tokens.new_token.heading')" />
                </div>

                <x-button size="sm" icon="document-duplicate" x-on:click="navigator.clipboard.writeText(token).then(() => { copied = true; setTimeout(() => copied = false, 1500) })">
                    <span x-show="! copied">{{ __('api_tokens.new_token.copy') }}</span>
                    <span x-show="copied" x-cloak>{{ __('api_tokens.new_token.copied') }}</span>
                </x-button>

                <x-button size="sm" variant="ghost" wire:click="dismissNewToken">{{ __('api_tokens.new_token.dismiss') }}</x-button>
            </div>
        </div>
    @endif

    <x-table>
        <x-table.columns>
            <x-table.column>{{ __('api_tokens.columns.name') }}</x-table.column>
            <x-table.column>{{ __('api_tokens.columns.token') }}</x-table.column>
            <x-table.column>{{ __('api_tokens.columns.abilities') }}</x-table.column>
            <x-table.column>{{ __('api_tokens.columns.last_used') }}</x-table.column>
            <x-table.column>{{ __('api_tokens.columns.expires') }}</x-table.column>
            <x-table.column align="end"><span class="sr-only">{{ __('api_tokens.columns.actions') }}</span></x-table.column>
        </x-table.columns>

        <x-table.rows>
            @forelse ($this->tokens as $token)
                <x-table.row :key="$token->id">
                    <x-table.cell variant="strong">
                        {{ $token->name }}
                        <span class="block text-xs font-normal text-neutral-500 dark:text-neutral-400">{{ $token->user->name }}</span>
                    </x-table.cell>
                    <x-table.cell><code class="font-mono text-xs">{{ \App\Models\ApiToken::PREFIX }}…{{ $token->token_hint }}</code></x-table.cell>
                    <x-table.cell>
                        <div class="flex flex-wrap gap-1">
                            @foreach ($token->abilities as $ability)
                                <x-badge>{{ $ability }}</x-badge>
                            @endforeach
                        </div>
                    </x-table.cell>
                    <x-table.cell>{{ $token->last_used_at?->diffForHumans() ?? __('api_tokens.never_used') }}</x-table.cell>
                    <x-table.cell>
                        @if ($token->isExpired())
                            <x-badge color="red">{{ __('api_tokens.expired') }}</x-badge>
                        @else
                            {{ $token->expires_at?->isoFormat('LL') ?? __('api_tokens.no_expiry') }}
                        @endif
                    </x-table.cell>
                    <x-table.cell align="end">
                        @can(\App\Enums\Permission::ApiTokensDelete->value)
                            <x-button
                                size="sm"
                                variant="ghost"
                                icon="trash"
                                class="text-red-600! hover:bg-red-50! dark:text-red-400! dark:hover:bg-red-500/10!"
                                wire:click="confirmRevoke('{{ $token->uuid }}')"
                                :aria-label="__('api_tokens.actions.revoke')"
                                :title="__('api_tokens.actions.revoke')"
                                data-test="revoke-api-token"
                            />
                        @endcan
                    </x-table.cell>
                </x-table.row>
            @empty
                <x-table.empty colspan="6">{{ __('api_tokens.empty') }}</x-table.empty>
            @endforelse
        </x-table.rows>
    </x-table>

    <x-card :heading="__('api_tokens.reference.heading')" :description="__('api_tokens.reference.description', ['url' => url('/api/v1')])" data-test="api-reference">
        <div class="flex flex-col gap-6">
            <p class="flex items-start gap-2 text-sm text-neutral-600 dark:text-neutral-300" data-test="openapi-link">
                <x-icon.code-bracket class="mt-0.5 size-4 shrink-0 text-neutral-500 dark:text-neutral-400" />
                <span>
                    {{ __('api_tokens.reference.openapi') }}
                    <a href="{{ route('api.v1.openapi') }}" target="_blank" rel="noopener" class="font-mono text-xs text-accent-content underline">{{ route('api.v1.openapi') }}</a>
                </span>
            </p>

            <x-table>
                <x-table.columns>
                    <x-table.column>{{ __('api_tokens.reference.method') }}</x-table.column>
                    <x-table.column>{{ __('api_tokens.reference.endpoint') }}</x-table.column>
                    <x-table.column>{{ __('api_tokens.reference.what') }}</x-table.column>
                    <x-table.column>{{ __('api_tokens.reference.ability') }}</x-table.column>
                </x-table.columns>

                <x-table.rows>
                    @foreach ($this->endpoints as $endpoint)
                        <x-table.row :key="$endpoint['method'].$endpoint['path']">
                            <x-table.cell>
                                <x-badge :color="match ($endpoint['method']) { 'GET' => 'green', 'DELETE' => 'red', 'POST' => 'accent', default => 'amber' }" class="font-mono">{{ $endpoint['method'] }}</x-badge>
                            </x-table.cell>
                            <x-table.cell><code class="font-mono text-xs whitespace-nowrap">/api/v1{{ $endpoint['path'] }}</code></x-table.cell>
                            <x-table.cell>{{ __('api_tokens.reference.endpoints.'.$endpoint['key']) }}</x-table.cell>
                            <x-table.cell><x-badge>{{ $endpoint['ability']->value }}</x-badge></x-table.cell>
                        </x-table.row>
                    @endforeach
                </x-table.rows>
            </x-table>

            <div class="space-y-2">
                <p class="text-sm font-medium text-neutral-900 dark:text-neutral-100">{{ __('api_tokens.reference.example') }}</p>
                <pre class="overflow-x-auto rounded-lg bg-neutral-100 p-4 font-mono text-xs text-neutral-800 dark:bg-white/5 dark:text-neutral-200">curl -X POST {{ url('/api/v1/subscribers') }} \
  -H "Authorization: Bearer mb_..." \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -d '{"email": "anna@example.com", "first_name": "Anna", "attributes": {"city": "Pécs"}, "lists": ["&lt;{{ __('api_tokens.reference.list_id') }}&gt;"]}'</pre>
                <ul class="list-disc space-y-1 ps-5 text-sm text-neutral-600 dark:text-neutral-400">
                    <li>{{ __('api_tokens.reference.note_ids') }}</li>
                    <li>{{ __('api_tokens.reference.note_status') }}</li>
                    <li>{{ __('api_tokens.reference.note_limits') }}</li>
                </ul>
            </div>
        </div>
    </x-card>

    @can(\App\Enums\Permission::ApiTokensCreate->value)
        <x-modal name="create-api-token" :heading="__('api_tokens.create')">
            <form wire:submit="create" class="flex flex-col gap-5">
                <div class="space-y-2">
                    <x-input name="name" wire:model="name" :label="__('api_tokens.form.name')" :placeholder="__('api_tokens.form.name_placeholder')" required />

                    @error('name')
                        <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </div>

                <fieldset class="space-y-2">
                    <legend class="text-sm font-medium text-neutral-900 dark:text-neutral-100">{{ __('api_tokens.form.abilities') }}</legend>

                    @foreach (\App\Enums\ApiAbility::cases() as $ability)
                        <div wire:key="ability-{{ $ability->name }}">
                            <x-checkbox
                                id="ability-{{ $ability->name }}"
                                name="abilities[]"
                                value="{{ $ability->value }}"
                                wire:model="abilities"
                                :label="$ability->label()"
                            />
                        </div>
                    @endforeach

                    @error('abilities')
                        <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </fieldset>

                <div class="space-y-2">
                    <x-select
                        name="expiresInDays"
                        wire:model="expiresInDays"
                        :label="__('api_tokens.form.expires')"
                        :options="['' => __('api_tokens.no_expiry'), '30' => __('api_tokens.form.days', ['days' => 30]), '90' => __('api_tokens.form.days', ['days' => 90]), '365' => __('api_tokens.form.days', ['days' => 365])]"
                    />

                    @error('expiresInDays')
                        <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </div>

                <div class="flex justify-end">
                    <x-button type="submit" variant="primary">{{ __('api_tokens.form.create') }}</x-button>
                </div>
            </form>
        </x-modal>
    @endcan

    @can(\App\Enums\Permission::ApiTokensDelete->value)
        <x-modal.confirm
            name="revoke-api-token"
            action="revoke"
            :heading="__('api_tokens.revoke.heading')"
            :confirm-label="__('api_tokens.revoke.confirm')"
        >
            @if ($candidate = $this->revokeCandidate)
                {{ __('api_tokens.revoke.message', ['name' => $candidate->name]) }}
            @endif
        </x-modal.confirm>
    @endcan
</div>
