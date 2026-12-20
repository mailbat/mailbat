<?php

use App\Enums\Permission;
use App\Models\Campaign;
use App\Models\MailingList;
use Flux\Flux;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\Rule;
use Laravel\Head\Facades\Head;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    /**
     * The edited campaign, or null when creating a new one.
     */
    public ?Campaign $campaign = null;

    public string $name = '';

    /**
     * The uuids of the lists the campaign is sent to.
     *
     * @var list<string>
     */
    public array $selectedLists = [];

    public function mount(?Campaign $campaign = null): void
    {
        $this->campaign = $campaign?->exists ? $campaign : null;

        if ($this->campaign) {
            $this->name = $this->campaign->name;
            $this->selectedLists = $this->campaign->mailingLists()->pluck('uuid')->all();
        }

        Head::title($this->campaign ? __('campaigns.form.edit_title') : __('campaigns.form.create_title'));
    }

    /**
     * The lists that can be chosen: the active ones, and the archived ones the campaign is already sent to.
     *
     * @return Collection<int, MailingList>
     */
    #[Computed]
    public function availableLists(): Collection
    {
        return MailingList::query()
            ->withCount('subscribers')
            ->where(fn (Builder $query) => $query
                ->where('is_archived', false)
                ->when($this->campaign, fn (Builder $query) => $query->orWhereHas(
                    'campaigns',
                    fn (Builder $query) => $query->whereKey($this->campaign->getKey()),
                )))
            ->orderBy('name')
            ->get();
    }

    public function save(): void
    {
        $this->authorize($this->campaign ? Permission::CampaignsUpdate->value : Permission::CampaignsCreate->value);

        $this->name = trim($this->name);

        $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'selectedLists' => ['array'],
            'selectedLists.*' => ['string', Rule::in($this->availableLists->pluck('uuid'))],
        ], attributes: [
            'name' => __('campaigns.form.name'),
            'selectedLists' => __('campaigns.form.lists'),
            'selectedLists.*' => __('campaigns.form.lists'),
        ]);

        $isNewCampaign = is_null($this->campaign);

        $campaign = $this->campaign ?? new Campaign;
        $campaign->fill(['name' => $this->name]);
        $campaign->save();

        $campaign->mailingLists()->sync(MailingList::query()->whereIn('uuid', $this->selectedLists)->pluck('id'));

        Flux::toast(variant: 'success', text: $isNewCampaign ? __('campaigns.messages.created') : __('campaigns.messages.updated'));

        $this->redirectRoute($isNewCampaign ? 'campaigns.show' : 'campaigns.index', $isNewCampaign ? $campaign : [], navigate: true);
    }
};
?>

<div class="flex max-w-3xl flex-col gap-6">
    <div>
        <a href="{{ route('campaigns.index') }}" wire:navigate class="inline-flex items-center gap-1.5 text-sm text-neutral-500 transition-colors hover:text-neutral-900 dark:text-neutral-400 dark:hover:text-neutral-100">
            <x-icon.arrow-left class="size-4" />
            {{ __('campaigns.back') }}
        </a>

        <h1 class="mt-4 text-xl font-semibold text-neutral-900 dark:text-neutral-100">
            {{ $campaign ? __('campaigns.form.edit_title') : __('campaigns.form.create_title') }}
        </h1>
        <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">
            {{ $campaign ? __('campaigns.form.edit_subheading') : __('campaigns.form.create_subheading') }}
        </p>
    </div>

    <form wire:submit="save" class="flex flex-col gap-6">
        <x-card :heading="__('campaigns.form.details')">
            <div class="space-y-2">
                <x-input
                    name="name"
                    wire:model="name"
                    :label="__('campaigns.form.name')"
                    :placeholder="__('campaigns.form.name_placeholder')"
                    required
                    autofocus
                />

                @error('name')
                    <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                @enderror
            </div>
        </x-card>

        <x-card icon="queue-list" :heading="__('campaigns.form.lists')" :description="__('campaigns.form.lists_description')" flush>
            <div class="divide-y divide-neutral-200 dark:divide-neutral-800" role="group" aria-label="{{ __('campaigns.form.lists') }}">
                @forelse ($this->availableLists as $mailingList)
                    <div wire:key="list-{{ $mailingList->uuid }}" class="flex items-center justify-between gap-4 px-5 py-3">
                        <x-checkbox
                            id="list-{{ $mailingList->uuid }}"
                            wire:model="selectedLists"
                            value="{{ $mailingList->uuid }}"
                            :label="$mailingList->name"
                        />

                        <div class="flex shrink-0 items-center gap-2 text-xs text-neutral-500 dark:text-neutral-400">
                            @if ($mailingList->is_archived)
                                <x-badge>{{ __('campaigns.form.archived') }}</x-badge>
                            @endif
                            {{ __('campaigns.form.subscribers_count', ['count' => number_format($mailingList->subscribers_count, 0, ',', ' ')]) }}
                        </div>
                    </div>
                @empty
                    <p class="px-5 py-6 text-center text-sm text-neutral-500 dark:text-neutral-400">{{ __('campaigns.form.lists_empty') }}</p>
                @endforelse
            </div>

            @error('selectedLists.*')
                <p class="px-5 pb-4 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
            @enderror
        </x-card>

        <div class="flex justify-end">
            <x-button type="submit" variant="primary" :icon-trailing="$campaign ? null : 'arrow-right'">
                {{ $campaign ? __('campaigns.form.save') : __('campaigns.form.save_and_continue') }}
            </x-button>
        </div>
    </form>
</div>
