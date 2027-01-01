<?php

use App\Enums\Permission;
use App\Enums\SettingField;
use App\Livewire\Toast;
use App\Models\Sender;
use App\Models\Setting;
use Illuminate\Support\Collection;
use Laravel\Head\Facades\Head;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    /**
     * The uuid of the sender the delete confirmation is open for.
     */
    public ?string $senderToDelete = null;

    public function mount(): void
    {
        Head::title(__('senders.meta.title'));
    }

    /**
     * @return Collection<int, Sender>
     */
    #[Computed]
    public function senders(): Collection
    {
        return Sender::query()->orderBy('name')->get();
    }

    /**
     * The server and the limits of the default sender, from the system settings.
     *
     * @return array{host: string|null, from: string|null, per_minute: int|null, per_hour: int|null}
     */
    #[Computed]
    public function defaultSender(): array
    {
        $perMinute = Setting::getValue(SettingField::SendingPerMinute->value);
        $perHour = Setting::getValue(SettingField::SendingPerHour->value);

        return [
            'host' => Setting::getValue(SettingField::MailHost->value) ?? config('mail.mailers.smtp.host'),
            'from' => Setting::getValue(SettingField::MailFromAddress->value) ?? config('mail.from.address'),
            'per_minute' => is_null($perMinute) ? null : (int) $perMinute,
            'per_hour' => is_null($perHour) ? null : (int) $perHour,
        ];
    }

    #[Computed]
    public function deleteCandidate(): ?Sender
    {
        return $this->senderToDelete ? Sender::query()->where('uuid', $this->senderToDelete)->first() : null;
    }

    public function limitsOf(?int $perMinute, ?int $perHour): string
    {
        if (is_null($perMinute) && is_null($perHour)) {
            return __('senders.no_limit');
        }

        return __('senders.limits', [
            'per_minute' => is_null($perMinute) ? '–' : number_format($perMinute, 0, ',', ' '),
            'per_hour' => is_null($perHour) ? '–' : number_format($perHour, 0, ',', ' '),
        ]);
    }

    public function confirmDelete(string $uuid): void
    {
        $this->authorize(Permission::SettingsUpdate->value);

        $this->senderToDelete = Sender::query()->where('uuid', $uuid)->firstOrFail()->uuid;
        unset($this->deleteCandidate);

        $this->dispatch('open-modal', name: 'delete-sender');
    }

    public function delete(): void
    {
        $this->authorize(Permission::SettingsUpdate->value);

        $sender = Sender::query()->where('uuid', $this->senderToDelete)->firstOrFail();
        $this->senderToDelete = null;

        $sender->delete();
        unset($this->senders);

        Toast::success(__('senders.messages.deleted', ['name' => $sender->name]));
    }
};
?>

<div class="flex flex-col gap-6">
    <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <h1 class="text-xl font-semibold text-neutral-900 dark:text-neutral-100">{{ __('senders.heading') }}</h1>
            <p class="mt-1 max-w-2xl text-sm text-neutral-500 dark:text-neutral-400">{{ __('senders.subheading') }}</p>
        </div>

        @can(\App\Enums\Permission::SettingsUpdate->value)
            <x-button variant="primary" icon="plus" :href="route('senders.create')" wire:navigate>
                {{ __('senders.create') }}
            </x-button>
        @endcan
    </div>

    <x-table>
        <x-table.columns>
            <x-table.column>{{ __('senders.columns.name') }}</x-table.column>
            <x-table.column>{{ __('senders.columns.server') }}</x-table.column>
            <x-table.column>{{ __('senders.columns.from') }}</x-table.column>
            <x-table.column>{{ __('senders.columns.limits') }}</x-table.column>
            <x-table.column>{{ __('senders.columns.status') }}</x-table.column>
            <x-table.column align="end"><span class="sr-only">{{ __('senders.columns.actions') }}</span></x-table.column>
        </x-table.columns>

        <x-table.rows>
            @php($default = $this->defaultSender)
            <x-table.row key="default" data-test="default-sender">
                <x-table.cell variant="strong">
                    {{ __('senders.default') }}
                    <span class="block text-xs font-normal text-neutral-500 dark:text-neutral-400">{{ __('senders.default_description') }}</span>
                </x-table.cell>
                <x-table.cell><span class="font-mono text-xs">{{ $default['host'] ?? '–' }}</span></x-table.cell>
                <x-table.cell>{{ $default['from'] ?? '–' }}</x-table.cell>
                <x-table.cell>{{ $this->limitsOf($default['per_minute'], $default['per_hour']) }}</x-table.cell>
                <x-table.cell><x-badge color="green">{{ __('senders.active') }}</x-badge></x-table.cell>
                <x-table.cell align="end">
                    <x-button size="sm" variant="ghost" icon="cog-6-tooth" :href="route('system-settings.edit', ['group' => 'mail'])" wire:navigate>
                        {{ __('senders.default_edit') }}
                    </x-button>
                </x-table.cell>
            </x-table.row>

            @foreach ($this->senders as $sender)
                <x-table.row :key="$sender->id">
                    <x-table.cell variant="strong">{{ $sender->name }}</x-table.cell>
                    <x-table.cell><span class="font-mono text-xs">{{ $sender->host }}</span></x-table.cell>
                    <x-table.cell>{{ $sender->from_address ?? $default['from'] ?? '–' }}</x-table.cell>
                    <x-table.cell>{{ $this->limitsOf($sender->per_minute, $sender->per_hour) }}</x-table.cell>
                    <x-table.cell>
                        <x-badge :color="$sender->is_active ? 'green' : 'neutral'">{{ $sender->is_active ? __('senders.active') : __('senders.inactive') }}</x-badge>
                    </x-table.cell>
                    <x-table.cell align="end">
                        <x-button size="sm" variant="ghost" icon="pencil-square" :href="route('senders.edit', $sender)" wire:navigate>
                            {{ __('senders.actions.edit') }}
                        </x-button>

                        @can(\App\Enums\Permission::SettingsUpdate->value)
                            <x-button
                                size="sm"
                                variant="ghost"
                                icon="trash"
                                class="text-red-600! hover:bg-red-50! dark:text-red-400! dark:hover:bg-red-500/10!"
                                wire:click="confirmDelete('{{ $sender->uuid }}')"
                                :aria-label="__('senders.actions.delete')"
                                :title="__('senders.actions.delete')"
                                data-test="delete-sender"
                            />
                        @endcan
                    </x-table.cell>
                </x-table.row>
            @endforeach

            @if ($this->senders->isEmpty())
                <x-table.empty colspan="6">{{ __('senders.empty') }}</x-table.empty>
            @endif
        </x-table.rows>
    </x-table>

    @can(\App\Enums\Permission::SettingsUpdate->value)
        <x-modal.confirm
            name="delete-sender"
            action="delete"
            :heading="__('senders.delete.heading')"
            :confirm-label="__('senders.delete.confirm')"
        >
            @if ($candidate = $this->deleteCandidate)
                {{ __('senders.delete.message', ['name' => $candidate->name]) }}
            @endif
        </x-modal.confirm>
    @endcan
</div>
