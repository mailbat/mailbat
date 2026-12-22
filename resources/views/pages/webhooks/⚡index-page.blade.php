<?php

use App\Enums\Permission;
use App\Livewire\Toast;
use App\Models\Webhook;
use Illuminate\Support\Collection;
use Laravel\Head\Facades\Head;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    /**
     * The uuid of the webhook the delete confirmation is open for.
     */
    public ?string $webhookToDelete = null;

    public function mount(): void
    {
        Head::title(__('webhooks.meta.title'));
    }

    /**
     * @return Collection<int, Webhook>
     */
    #[Computed]
    public function webhooks(): Collection
    {
        return Webhook::query()->latest('id')->get();
    }

    #[Computed]
    public function deleteCandidate(): ?Webhook
    {
        return $this->webhookToDelete ? Webhook::query()->where('uuid', $this->webhookToDelete)->first() : null;
    }

    public function confirmDelete(string $uuid): void
    {
        $this->authorize(Permission::WebhooksDelete->value);

        $this->webhookToDelete = Webhook::query()->where('uuid', $uuid)->firstOrFail()->uuid;
        unset($this->deleteCandidate);

        $this->dispatch('open-modal', name: 'delete-webhook');
    }

    public function delete(): void
    {
        $this->authorize(Permission::WebhooksDelete->value);

        $webhook = Webhook::query()->where('uuid', $this->webhookToDelete)->firstOrFail();
        $this->webhookToDelete = null;

        $webhook->delete();
        unset($this->webhooks);

        Toast::success(__('webhooks.messages.deleted', ['name' => $webhook->name]));
    }
};
?>

<div class="flex flex-col gap-6">
    <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <h1 class="text-xl font-semibold text-neutral-900 dark:text-neutral-100">{{ __('webhooks.heading') }}</h1>
            <p class="mt-1 max-w-2xl text-sm text-neutral-500 dark:text-neutral-400">{{ __('webhooks.subheading') }}</p>
        </div>

        @can(\App\Enums\Permission::WebhooksCreate->value)
            <x-button variant="primary" icon="plus" :href="route('webhooks.create')" wire:navigate>
                {{ __('webhooks.create') }}
            </x-button>
        @endcan
    </div>

    <x-table>
        <x-table.columns>
            <x-table.column>{{ __('webhooks.columns.name') }}</x-table.column>
            <x-table.column>{{ __('webhooks.columns.url') }}</x-table.column>
            <x-table.column>{{ __('webhooks.columns.events') }}</x-table.column>
            <x-table.column>{{ __('webhooks.columns.status') }}</x-table.column>
            <x-table.column align="end"><span class="sr-only">{{ __('webhooks.columns.actions') }}</span></x-table.column>
        </x-table.columns>

        <x-table.rows>
            @forelse ($this->webhooks as $webhook)
                <x-table.row :key="$webhook->id">
                    <x-table.cell variant="strong">{{ $webhook->name }}</x-table.cell>
                    <x-table.cell><span class="block max-w-xs truncate font-mono text-xs" title="{{ $webhook->url }}">{{ $webhook->url }}</span></x-table.cell>
                    <x-table.cell>{{ trans_choice('webhooks.events_count', count($webhook->events), ['count' => count($webhook->events)]) }}</x-table.cell>
                    <x-table.cell>
                        <x-badge :color="$webhook->is_active ? 'green' : 'neutral'">{{ $webhook->is_active ? __('webhooks.active') : __('webhooks.inactive') }}</x-badge>
                    </x-table.cell>
                    <x-table.cell align="end">
                        @can(\App\Enums\Permission::WebhooksUpdate->value)
                            <x-button size="sm" variant="ghost" icon="pencil-square" :href="route('webhooks.edit', $webhook)" wire:navigate>
                                {{ __('webhooks.actions.edit') }}
                            </x-button>
                        @endcan

                        @can(\App\Enums\Permission::WebhooksDelete->value)
                            <x-button
                                size="sm"
                                variant="ghost"
                                icon="trash"
                                class="text-red-600! hover:bg-red-50! dark:text-red-400! dark:hover:bg-red-500/10!"
                                wire:click="confirmDelete('{{ $webhook->uuid }}')"
                                :aria-label="__('webhooks.actions.delete')"
                                :title="__('webhooks.actions.delete')"
                                data-test="delete-webhook"
                            />
                        @endcan
                    </x-table.cell>
                </x-table.row>
            @empty
                <x-table.empty colspan="5">{{ __('webhooks.empty') }}</x-table.empty>
            @endforelse
        </x-table.rows>
    </x-table>

    @can(\App\Enums\Permission::WebhooksDelete->value)
        <x-modal.confirm
            name="delete-webhook"
            action="delete"
            :heading="__('webhooks.delete.heading')"
            :confirm-label="__('webhooks.delete.confirm')"
        >
            @if ($candidate = $this->deleteCandidate)
                {{ __('webhooks.delete.message', ['name' => $candidate->name]) }}
            @endif
        </x-modal.confirm>
    @endcan
</div>
