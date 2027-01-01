<?php

use App\Enums\CampaignType;
use App\Enums\Permission;
use App\Livewire\Toast;
use App\Models\Campaign;
use App\Models\MailingList;
use App\Models\Segment;
use App\Models\Sender;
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
     * The campaign type; it can only be changed until the campaign is started.
     */
    public string $type = CampaignType::Drip->value;

    /**
     * The uuids of the lists the campaign is sent to.
     *
     * @var list<string>
     */
    public array $selectedLists = [];

    /**
     * The uuid of the segment that limits the lists' subscribers; empty for everyone on the lists.
     */
    public string $selectedSegment = '';

    /**
     * Whether the opening of the emails is tracked.
     */
    public bool $tracksOpens = true;

    /**
     * Whether the clicked links get UTM parameters, and their values (empty for the defaults).
     */
    public bool $addsUtmParameters = false;

    public string $utmSource = '';

    public string $utmMedium = '';

    public string $utmCampaign = '';

    /**
     * Whether the sent emails are shown in the public archive.
     */
    public bool $inPublicArchive = false;

    /**
     * The sender the emails go out through: '' for the default one, 'rotate' for all active senders in turn, or the
     * uuid of a sender.
     */
    public string $selectedSender = '';

    public function mount(?Campaign $campaign = null): void
    {
        $this->campaign = $campaign?->exists ? $campaign : null;

        if ($this->campaign) {
            $this->name = $this->campaign->name;
            $this->type = $this->campaign->type->value;
            $this->selectedLists = $this->campaign->mailingLists()->pluck('uuid')->all();
            $this->selectedSegment = (string) $this->campaign->segment?->uuid;
            $this->tracksOpens = $this->campaign->tracks_opens;
            $this->addsUtmParameters = $this->campaign->adds_utm_parameters;
            $this->utmSource = (string) $this->campaign->utm_source;
            $this->utmMedium = (string) $this->campaign->utm_medium;
            $this->utmCampaign = (string) $this->campaign->utm_campaign;
            $this->inPublicArchive = $this->campaign->in_public_archive;
            $this->selectedSender = $this->campaign->rotates_senders ? 'rotate' : (string) $this->campaign->sender?->uuid;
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

    /**
     * The segments that can be chosen, keyed by uuid.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function availableSegments(): array
    {
        return Segment::query()->orderBy('name')->pluck('name', 'uuid')->all();
    }

    /**
     * The senders that can be chosen, keyed by their value in $selectedSender. A switched off sender is offered too,
     * marked as such, as its campaigns fall back on the default one.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function availableSenders(): array
    {
        $senders = ['' => __('senders.campaign.default')];

        foreach (Sender::query()->orderBy('name')->get() as $sender) {
            $senders[$sender->uuid] = $sender->is_active ? $sender->name : __('senders.campaign.inactive', ['name' => $sender->name]);
        }

        if (count($senders) > 1) {
            $senders['rotate'] = __('senders.campaign.rotate');
        }

        return $senders;
    }

    /**
     * Whether the segment can still be changed: until the campaign has ended.
     */
    public function canChangeSegment(): bool
    {
        return is_null($this->campaign) || ! $this->campaign->status->hasEnded();
    }

    /**
     * Whether the type can still be chosen: for a new campaign, or one that has not been started.
     */
    public function canChangeType(): bool
    {
        return is_null($this->campaign) || $this->campaign->status === \App\Enums\CampaignStatus::Draft;
    }

    public function save(): void
    {
        $this->authorize($this->campaign ? Permission::CampaignsUpdate->value : Permission::CampaignsCreate->value);

        $this->name = trim($this->name);
        $this->utmSource = trim($this->utmSource);
        $this->utmMedium = trim($this->utmMedium);
        $this->utmCampaign = trim($this->utmCampaign);

        $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', Rule::enum(CampaignType::class)],
            'selectedLists' => ['array'],
            'selectedLists.*' => ['string', Rule::in($this->availableLists->pluck('uuid'))],
            'selectedSegment' => ['nullable', 'string', Rule::in(array_keys($this->availableSegments))],
            'tracksOpens' => ['boolean'],
            'addsUtmParameters' => ['boolean'],
            'utmSource' => ['nullable', 'string', 'max:100'],
            'utmMedium' => ['nullable', 'string', 'max:100'],
            'utmCampaign' => ['nullable', 'string', 'max:100'],
            'inPublicArchive' => ['boolean'],
            'selectedSender' => ['nullable', 'string', Rule::in(array_keys($this->availableSenders))],
        ], attributes: [
            'name' => __('campaigns.form.name'),
            'type' => __('campaigns.form.type'),
            'selectedLists' => __('campaigns.form.lists'),
            'selectedLists.*' => __('campaigns.form.lists'),
            'selectedSegment' => __('segments.campaign.heading'),
            'selectedSender' => __('senders.campaign.heading'),
            'utmSource' => 'utm_source',
            'utmMedium' => 'utm_medium',
            'utmCampaign' => 'utm_campaign',
        ]);

        $isNewCampaign = is_null($this->campaign);

        $campaign = $this->campaign ?? new Campaign;
        $campaign->fill([
            'name' => $this->name,
            'tracks_opens' => $this->tracksOpens,
            'adds_utm_parameters' => $this->addsUtmParameters,
            'utm_source' => $this->utmSource === '' ? null : $this->utmSource,
            'utm_medium' => $this->utmMedium === '' ? null : $this->utmMedium,
            'utm_campaign' => $this->utmCampaign === '' ? null : $this->utmCampaign,
            'in_public_archive' => $this->inPublicArchive,
            'rotates_senders' => $this->selectedSender === 'rotate',
            'sender_id' => in_array($this->selectedSender, ['', 'rotate'], true) ? null : Sender::query()->where('uuid', $this->selectedSender)->value('id'),
        ]);

        if ($this->canChangeType()) {
            $campaign->type = CampaignType::from($this->type);
        }

        if ($this->canChangeSegment()) {
            $campaign->segment_id = $this->selectedSegment === '' ? null : Segment::query()->where('uuid', $this->selectedSegment)->value('id');
        }
        $campaign->save();

        $campaign->mailingLists()->sync(MailingList::query()->whereIn('uuid', $this->selectedLists)->pluck('id'));

        Toast::success($isNewCampaign ? __('campaigns.messages.created') : __('campaigns.messages.updated'));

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

        <x-card icon="paper-airplane" :heading="__('campaigns.form.type')" :description="$this->canChangeType() ? __('campaigns.form.type_description') : __('campaigns.form.type_locked')">
            <div class="grid gap-3 sm:grid-cols-2" role="radiogroup" aria-label="{{ __('campaigns.form.type') }}">
                @foreach (\App\Enums\CampaignType::cases() as $campaignType)
                    <label
                        wire:key="type-{{ $campaignType->value }}"
                        @class([
                            'relative flex gap-3 rounded-lg border p-4 transition-colors',
                            'cursor-pointer hover:border-accent/60' => $this->canChangeType(),
                            'cursor-not-allowed opacity-60' => ! $this->canChangeType() && $type !== $campaignType->value,
                            'border-accent bg-accent/5 ring-1 ring-accent' => $type === $campaignType->value,
                            'border-neutral-200 dark:border-neutral-700' => $type !== $campaignType->value,
                        ])
                    >
                        <input
                            type="radio"
                            name="type"
                            value="{{ $campaignType->value }}"
                            wire:model.live="type"
                            class="mt-0.5 size-4 shrink-0 accent-accent"
                            @disabled(! $this->canChangeType())
                        />
                        <span class="min-w-0">
                            <span class="block text-sm font-semibold text-neutral-900 dark:text-neutral-100">{{ $campaignType->label() }}</span>
                            <span class="mt-1 block text-xs text-neutral-500 dark:text-neutral-400">{{ $campaignType->description() }}</span>
                        </span>
                    </label>
                @endforeach
            </div>

            @error('type')
                <p class="mt-3 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
            @enderror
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

        <x-card icon="funnel" :heading="__('segments.campaign.heading')" :description="__('segments.campaign.description')">
            @if ($this->availableSegments === [])
                <p class="text-sm text-neutral-500 dark:text-neutral-400">{{ __('segments.campaign.create_first') }}</p>
            @else
                <x-select
                    name="selectedSegment"
                    wire:model="selectedSegment"
                    :aria-label="__('segments.campaign.heading')"
                    :placeholder="__('segments.campaign.none')"
                    :options="$this->availableSegments"
                    :disabled="! $this->canChangeSegment()"
                />
            @endif

            @error('selectedSegment')
                <p class="mt-3 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
            @enderror
        </x-card>

        @if (count($this->availableSenders) > 1)
            <x-card icon="server-stack" :heading="__('senders.campaign.heading')" :description="__('senders.campaign.description')" data-test="campaign-sender">
                <x-select
                    name="selectedSender"
                    wire:model="selectedSender"
                    :aria-label="__('senders.campaign.heading')"
                    :options="$this->availableSenders"
                />

                @error('selectedSender')
                    <p class="mt-3 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                @enderror
            </x-card>
        @endif

        <x-card icon="eye" :heading="__('campaigns.form.tracking')" :description="__('campaigns.form.tracking_description')">
            <div class="space-y-1.5">
                <x-checkbox id="tracks-opens" name="tracksOpens" wire:model="tracksOpens" :label="__('campaigns.form.tracks_opens')" :disabled="! \App\Models\Setting::tracksOpens()" />
                <p class="ps-8 text-sm text-neutral-500 dark:text-neutral-400">{{ __('campaigns.form.tracks_opens_help') }}</p>

                @unless (\App\Models\Setting::tracksOpens())
                    <p class="ps-8 text-sm font-medium text-amber-700 dark:text-amber-400" data-test="tracking-off-globally">{{ __('campaigns.form.tracking_off_globally') }}</p>
                @endunless
            </div>

            <div class="mt-5 space-y-1.5">
                <x-checkbox id="adds-utm-parameters" name="addsUtmParameters" wire:model="addsUtmParameters" :label="__('campaigns.form.utm.label')" />
                <p class="ps-8 text-sm text-neutral-500 dark:text-neutral-400">{{ __('campaigns.form.utm.help') }}</p>

                <div class="grid gap-4 ps-8 pt-2 sm:grid-cols-3" x-show="$wire.addsUtmParameters" @unless ($addsUtmParameters) x-cloak @endunless data-test="utm-fields">
                    <x-input name="utmSource" wire:model="utmSource" label="utm_source" :placeholder="\App\Models\Campaign::DEFAULT_UTM_SOURCE" maxlength="100" />
                    <x-input name="utmMedium" wire:model="utmMedium" label="utm_medium" :placeholder="\App\Models\Campaign::DEFAULT_UTM_MEDIUM" maxlength="100" />
                    <x-input name="utmCampaign" wire:model="utmCampaign" label="utm_campaign" :placeholder="\Illuminate\Support\Str::slug($name) ?: __('campaigns.form.utm.campaign_placeholder')" maxlength="100" />
                </div>
            </div>
        </x-card>

        <x-card icon="document-text" :heading="__('campaigns.form.archive')" :description="__('campaigns.form.archive_description')">
            <div class="space-y-1.5">
                <x-checkbox id="in-public-archive" name="inPublicArchive" wire:model="inPublicArchive" :label="__('campaigns.form.in_public_archive')" />
                <p class="ps-8 text-sm text-neutral-500 dark:text-neutral-400">{{ __('campaigns.form.in_public_archive_help') }}</p>
                <p class="ps-8 text-sm">
                    <a href="{{ route('archive.index') }}" target="_blank" rel="noopener" class="text-accent underline" data-test="archive-link">{{ __('campaigns.form.archive_link') }}</a>
                </p>
            </div>
        </x-card>

        <div class="flex justify-end">
            <x-button type="submit" variant="primary" :icon-trailing="$campaign ? null : 'arrow-right'">
                {{ $campaign ? __('campaigns.form.save') : __('campaigns.form.save_and_continue') }}
            </x-button>
        </div>
    </form>
</div>
