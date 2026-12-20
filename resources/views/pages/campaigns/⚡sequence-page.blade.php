<?php

use App\Enums\DelayUnit;
use App\Enums\Permission;
use App\Models\Campaign;
use App\Models\CampaignEmail;
use Flux\Flux;
use Illuminate\Validation\Rule;
use Laravel\Head\Facades\Head;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    /**
     * The largest delay amount an email may wait, in any unit.
     */
    public const int MAX_DELAY_VALUE = 9999;

    public Campaign $campaign;

    /**
     * The id of the email the dialog edits, or null when it adds a new one.
     */
    public ?int $editedEmailId = null;

    public string $subject = '';

    public string $body = '';

    /**
     * The amount of the wait, kept as a string: an emptied number field sends "" which an int property cannot hold.
     */
    public string $delayValue = '1';

    public string $delayUnit = DelayUnit::Days->value;

    /**
     * The id of the email the delete confirmation is open for.
     */
    public ?int $emailToDelete = null;

    public function mount(Campaign $campaign): void
    {
        $this->campaign = $campaign;

        Head::title($campaign->name);
    }

    #[Computed]
    public function canUpdate(): bool
    {
        return (bool) auth()->user()?->can(Permission::CampaignsUpdate->value);
    }

    /**
     * The emails in sending order, each with the minutes passed since the start of the campaign when it goes out.
     *
     * @return list<array{email: CampaignEmail, offset: int}>
     */
    #[Computed]
    public function timeline(): array
    {
        $offset = 0;
        $timeline = [];

        foreach ($this->campaign->emails()->get() as $email) {
            $offset += $email->delayInMinutes();
            $timeline[] = ['email' => $email, 'offset' => $offset];
        }

        return $timeline;
    }

    /**
     * The minutes from the start of the campaign until its last email.
     */
    #[Computed]
    public function totalDuration(): int
    {
        return array_last($this->timeline)['offset'] ?? 0;
    }

    /**
     * Whether the email the dialog is open for is (or will be) the first of the sequence.
     */
    #[Computed]
    public function editsFirstEmail(): bool
    {
        if ($this->editedEmailId === null) {
            return $this->timeline === [];
        }

        return ($this->timeline[0]['email']->id ?? null) === $this->editedEmailId;
    }

    /**
     * Open the email dialog, empty for a new email or filled with an existing one.
     */
    public function openEmailDialog(?int $emailId = null): void
    {
        $this->authorize(Permission::CampaignsUpdate->value);

        $this->resetValidation();

        if ($emailId === null) {
            $this->reset('editedEmailId', 'subject', 'body', 'delayValue', 'delayUnit');

            // The first email usually welcomes the subscriber right away.
            if ($this->timeline === []) {
                $this->delayValue = '0';
                $this->delayUnit = DelayUnit::Minutes->value;
            }
        } else {
            $email = $this->findEmail($emailId);

            $this->editedEmailId = $email->id;
            $this->subject = $email->subject;
            $this->body = $email->body;
            $this->delayValue = (string) $email->delay_value;
            $this->delayUnit = $email->delay_unit->value;
        }

        unset($this->editsFirstEmail);

        $this->dispatch('open-modal', name: 'campaign-email');
    }

    public function saveEmail(): void
    {
        $this->authorize(Permission::CampaignsUpdate->value);

        $this->subject = trim($this->subject);
        $this->body = trim($this->body);

        $this->validate([
            'subject' => ['required', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:100000'],
            'delayValue' => ['required', 'integer', 'min:0', 'max:'.self::MAX_DELAY_VALUE],
            'delayUnit' => ['required', Rule::enum(DelayUnit::class)],
        ], attributes: [
            'subject' => __('campaigns.email.subject'),
            'body' => __('campaigns.email.body'),
            'delayValue' => __('campaigns.email.delay_value'),
            'delayUnit' => __('campaigns.email.delay_unit'),
        ]);

        $attributes = [
            'subject' => $this->subject,
            'body' => $this->body,
            'delay_value' => (int) $this->delayValue,
            'delay_unit' => $this->delayUnit,
        ];

        if ($this->editedEmailId === null) {
            $this->campaign->emails()->create([
                ...$attributes,
                'position' => (int) $this->campaign->emails()->max('position') + 1,
            ]);
        } else {
            $this->findEmail($this->editedEmailId)->update($attributes);
        }

        Flux::toast(variant: 'success', text: $this->editedEmailId === null ? __('campaigns.messages.email_added') : __('campaigns.messages.email_updated'));

        $this->reset('editedEmailId', 'subject', 'body', 'delayValue', 'delayUnit');
        unset($this->timeline, $this->totalDuration);

        $this->dispatch('close-modal', name: 'campaign-email');
    }

    /**
     * Move an email to a new zero-based place of the sequence (wire:sort calls it after a drag and drop).
     */
    public function sortEmail(int $emailId, int $position): void
    {
        $this->authorize(Permission::CampaignsUpdate->value);

        $this->campaign->moveEmail($this->findEmail($emailId), $position);

        unset($this->timeline, $this->totalDuration);
    }

    /**
     * Swap an email with its neighbour: one place earlier (-1) or later (1).
     */
    public function moveEmail(int $emailId, int $direction): void
    {
        $this->authorize(Permission::CampaignsUpdate->value);

        $emailIds = array_map(fn (array $step): int => $step['email']->id, $this->timeline);
        $currentPosition = array_search($emailId, $emailIds, true);

        if ($currentPosition === false) {
            abort(404);
        }

        $this->sortEmail($emailId, $currentPosition + ($direction < 0 ? -1 : 1));
    }

    /**
     * Open the delete confirmation for an email of the campaign.
     */
    public function confirmDelete(int $emailId): void
    {
        $this->authorize(Permission::CampaignsUpdate->value);

        $this->emailToDelete = $this->findEmail($emailId)->id;

        $this->dispatch('open-modal', name: 'delete-campaign-email');
    }

    public function deleteEmail(): void
    {
        $this->authorize(Permission::CampaignsUpdate->value);

        $this->findEmail((int) $this->emailToDelete)->delete();
        $this->campaign->renumberEmails();

        $this->emailToDelete = null;
        unset($this->timeline, $this->totalDuration);

        Flux::toast(variant: 'success', text: __('campaigns.messages.email_deleted'));
    }

    /**
     * The subject of the email the delete confirmation is open for.
     */
    #[Computed]
    public function emailToDeleteSubject(): ?string
    {
        return $this->emailToDelete
            ? $this->campaign->emails()->whereKey($this->emailToDelete)->value('subject')
            : null;
    }

    /**
     * An email of this campaign; ids of other campaigns' emails are not found.
     */
    private function findEmail(int $emailId): CampaignEmail
    {
        return $this->campaign->emails()->findOrFail($emailId);
    }
};
?>

<div class="flex flex-col gap-8">
    <div>
        <a href="{{ route('campaigns.index') }}" wire:navigate class="inline-flex items-center gap-1.5 text-sm text-neutral-500 transition-colors hover:text-neutral-900 dark:text-neutral-400 dark:hover:text-neutral-100">
            <x-icon.arrow-left class="size-4" />
            {{ __('campaigns.back') }}
        </a>

        <div class="mt-4 flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
            <div class="min-w-0">
                <h1 class="text-xl font-semibold text-neutral-900 dark:text-neutral-100">{{ $campaign->name }}</h1>
                <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">
                    {{ __('campaigns.timeline.summary', ['count' => count($this->timeline), 'duration' => \App\Enums\DelayUnit::describeMinutes($this->totalDuration)]) }}
                </p>
            </div>

            @if ($this->canUpdate)
                <div class="flex flex-col gap-3 sm:flex-row sm:items-center">
                    <x-button icon="pencil-square" :href="route('campaigns.edit', $campaign)" wire:navigate>
                        {{ __('campaigns.edit') }}
                    </x-button>
                    <x-button variant="primary" icon="plus" wire:click="openEmailDialog">
                        {{ __('campaigns.email.add') }}
                    </x-button>
                </div>
            @endif
        </div>
    </div>

    <div class="relative max-w-3xl" wire:loading.class="opacity-60" wire:target="sortEmail, moveEmail, deleteEmail">
        {{-- The rail that connects the steps; every marker sits centered on it. --}}
        <div class="absolute start-5 top-5 bottom-5 w-0.5 -translate-x-1/2 rounded-full bg-neutral-200 rtl:translate-x-1/2 dark:bg-neutral-800" aria-hidden="true"></div>

        {{-- Start --}}
        <div class="relative flex gap-4">
            <span class="relative z-10 flex size-10 shrink-0 items-center justify-center rounded-full bg-accent text-accent-foreground shadow-xs">
                <x-icon.play class="size-5" />
            </span>

            <div class="min-w-0 pt-1">
                <p class="text-sm font-semibold text-neutral-900 dark:text-neutral-100">{{ __('campaigns.timeline.start') }}</p>
                <p class="mt-0.5 text-xs text-neutral-500 dark:text-neutral-400">{{ __('campaigns.timeline.start_help') }}</p>

                <div class="mt-2 flex flex-wrap gap-1">
                    @forelse ($campaign->mailingLists()->orderBy('name')->get() as $mailingList)
                        <x-badge wire:key="list-{{ $mailingList->id }}">
                            <x-icon.queue-list class="size-3" />
                            {{ $mailingList->name }}
                        </x-badge>
                    @empty
                        <x-badge color="amber">{{ __('campaigns.no_lists') }}</x-badge>
                    @endforelse
                </div>
            </div>
        </div>

        {{-- Emails --}}
        <ol @if ($this->canUpdate) wire:sort="sortEmail" @endif class="relative" aria-label="{{ __('campaigns.columns.emails') }}">
            @foreach ($this->timeline as $index => ['email' => $email, 'offset' => $offset])
                <li wire:key="email-{{ $email->id }}" wire:sort:item="{{ $email->id }}" class="group/step">
                    {{-- The wait before the email --}}
                    <div class="relative flex items-center gap-4 py-4">
                        <span class="relative z-10 ms-3.5 size-3 shrink-0 rounded-full border-2 border-neutral-300 bg-white dark:border-neutral-600 dark:bg-neutral-900" aria-hidden="true"></span>

                        <span @class([
                            'ms-1.5 inline-flex items-center gap-1.5 rounded-full border px-3 py-1 text-xs font-medium',
                            'border-neutral-200 bg-neutral-50 text-neutral-600 dark:border-neutral-800 dark:bg-white/5 dark:text-neutral-300' => ! $email->isImmediate(),
                            'border-green-200 bg-green-50 text-green-700 dark:border-green-500/20 dark:bg-green-500/10 dark:text-green-400' => $email->isImmediate(),
                        ])>
                            <x-icon.clock class="size-3.5" />
                            @if ($email->isImmediate())
                                {{ $index === 0 ? __('campaigns.timeline.immediately') : __('campaigns.timeline.immediately_after_previous') }}
                            @else
                                {{ __('campaigns.timeline.wait', ['delay' => $email->delay_unit->describe($email->delay_value)]) }}
                            @endif
                        </span>
                    </div>

                    {{-- The email --}}
                    <div class="relative flex gap-4">
                        <span class="relative z-10 flex size-10 shrink-0 items-center justify-center rounded-full border border-accent/30 bg-white text-sm font-semibold text-accent-content shadow-xs dark:bg-neutral-900">
                            {{ $index + 1 }}
                        </span>

                        <article class="min-w-0 flex-1 rounded-xl border border-neutral-200 bg-white shadow-xs transition-shadow group-hover/step:shadow-sm dark:border-neutral-800 dark:bg-neutral-950/40">
                            <div class="flex items-start gap-3 p-4">
                                @if ($this->canUpdate)
                                    <button
                                        type="button"
                                        wire:sort:handle
                                        class="mt-0.5 hidden cursor-grab rounded-md p-1 text-neutral-400 hover:bg-neutral-100 hover:text-neutral-600 active:cursor-grabbing sm:block dark:text-neutral-500 dark:hover:bg-white/5 dark:hover:text-neutral-300"
                                        title="{{ __('campaigns.timeline.drag') }}"
                                        aria-label="{{ __('campaigns.timeline.drag') }}"
                                    >
                                        <x-icon.bars-2 class="size-4" />
                                    </button>
                                @endif

                                <div class="min-w-0 flex-1">
                                    <div class="flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-neutral-500 dark:text-neutral-400">
                                        <span class="font-medium uppercase tracking-wide">{{ __('campaigns.timeline.step', ['number' => $index + 1]) }}</span>
                                        <span aria-hidden="true">·</span>
                                        <span>{{ $offset === 0 ? __('campaigns.timeline.sent_at_start') : __('campaigns.timeline.sent_at', ['offset' => \App\Enums\DelayUnit::describeMinutes($offset)]) }}</span>
                                    </div>

                                    <h3 class="mt-1 flex items-center gap-2 text-sm font-semibold text-neutral-900 dark:text-neutral-100">
                                        <x-icon.envelope class="size-4 shrink-0 text-neutral-400 dark:text-neutral-500" />
                                        <span class="truncate">{{ $email->subject }}</span>
                                    </h3>

                                    <p class="mt-1.5 line-clamp-2 text-sm text-neutral-500 dark:text-neutral-400">{{ \Illuminate\Support\Str::limit(strip_tags($email->body), 240) }}</p>
                                </div>

                                @if ($this->canUpdate)
                                    <div class="flex shrink-0 items-center gap-0.5" wire:sort:ignore>
                                        <x-button
                                            size="sm"
                                            variant="ghost"
                                            icon="chevron-up"
                                            wire:click="moveEmail({{ $email->id }}, -1)"
                                            :disabled="$index === 0"
                                            :aria-label="__('campaigns.timeline.move_up')"
                                            :title="__('campaigns.timeline.move_up')"
                                        />
                                        <x-button
                                            size="sm"
                                            variant="ghost"
                                            icon="chevron-down"
                                            wire:click="moveEmail({{ $email->id }}, 1)"
                                            :disabled="$loop->last"
                                            :aria-label="__('campaigns.timeline.move_down')"
                                            :title="__('campaigns.timeline.move_down')"
                                        />
                                        <x-button
                                            size="sm"
                                            variant="ghost"
                                            icon="pencil-square"
                                            wire:click="openEmailDialog({{ $email->id }})"
                                            :aria-label="__('campaigns.email.edit')"
                                            :title="__('campaigns.email.edit')"
                                        />
                                        <x-button
                                            size="sm"
                                            variant="ghost"
                                            icon="trash"
                                            class="text-red-600! hover:bg-red-50! dark:text-red-400! dark:hover:bg-red-500/10!"
                                            wire:click="confirmDelete({{ $email->id }})"
                                            :aria-label="__('campaigns.email.delete')"
                                            :title="__('campaigns.email.delete')"
                                        />
                                    </div>
                                @endif
                            </div>
                        </article>
                    </div>
                </li>
            @endforeach
        </ol>

        {{-- End --}}
        <div class="relative flex items-center gap-4 py-4" aria-hidden="true">
            <span class="relative z-10 ms-3.5 size-3 shrink-0 rounded-full border-2 border-neutral-300 bg-white dark:border-neutral-600 dark:bg-neutral-900"></span>
        </div>

        <div class="relative flex gap-4">
            <span class="relative z-10 flex size-10 shrink-0 items-center justify-center rounded-full bg-neutral-100 text-neutral-500 dark:bg-neutral-800 dark:text-neutral-400">
                <x-icon.flag class="size-5" />
            </span>

            <div class="min-w-0 flex-1 pt-1">
                @if ($this->timeline === [])
                    <div class="rounded-xl border border-dashed border-neutral-300 px-5 py-8 text-center dark:border-neutral-700">
                        <p class="text-sm text-neutral-500 dark:text-neutral-400">{{ __('campaigns.timeline.empty') }}</p>

                        @if ($this->canUpdate)
                            <x-button variant="primary" icon="plus" class="mt-4" wire:click="openEmailDialog">
                                {{ __('campaigns.email.add') }}
                            </x-button>
                        @endif
                    </div>
                @else
                    <p class="text-sm font-semibold text-neutral-900 dark:text-neutral-100">{{ __('campaigns.timeline.end') }}</p>
                    <p class="mt-0.5 text-xs text-neutral-500 dark:text-neutral-400">
                        {{ __('campaigns.timeline.end_help', ['duration' => \App\Enums\DelayUnit::describeMinutes($this->totalDuration)]) }}
                    </p>

                    @if ($this->canUpdate)
                        <button
                            type="button"
                            wire:click="openEmailDialog"
                            class="mt-3 inline-flex cursor-pointer items-center gap-2 rounded-lg border border-dashed border-neutral-300 px-4 py-2.5 text-sm font-medium text-neutral-600 transition-colors hover:border-accent hover:text-accent-content dark:border-neutral-700 dark:text-neutral-300"
                        >
                            <x-icon.plus class="size-4" />
                            {{ __('campaigns.email.add') }}
                        </button>
                    @endif
                @endif
            </div>
        </div>
    </div>

    @if ($this->canUpdate)
        <x-modal name="campaign-email" :heading="$editedEmailId ? __('campaigns.email.edit_heading') : __('campaigns.email.add_heading')" max-width="max-w-2xl">
            <form id="campaign-email-form" wire:submit="saveEmail" class="flex flex-col gap-5 pt-2">
                <div class="space-y-2">
                    <x-input
                        name="subject"
                        wire:model="subject"
                        :label="__('campaigns.email.subject')"
                        :placeholder="__('campaigns.email.subject_placeholder')"
                        required
                    />

                    @error('subject')
                        <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </div>

                <div class="space-y-2">
                    <label for="body" class="mb-2 block text-sm font-medium text-neutral-900 dark:text-neutral-100">
                        {{ __('campaigns.email.body') }}
                    </label>
                    <textarea
                        id="body"
                        name="body"
                        rows="8"
                        wire:model="body"
                        placeholder="{{ __('campaigns.email.body_placeholder') }}"
                        class="block w-full rounded-lg border border-neutral-200 bg-transparent px-4 py-3 text-sm text-neutral-900 placeholder:text-neutral-400 focus:border-accent focus:ring-1 focus:ring-accent focus:outline-hidden dark:border-neutral-700 dark:text-neutral-100 dark:placeholder:text-neutral-600"
                    ></textarea>

                    @error('body')
                        <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </div>

                <fieldset class="space-y-2">
                    <legend class="mb-2 block text-sm font-medium text-neutral-900 dark:text-neutral-100">{{ __('campaigns.email.delay') }}</legend>

                    <div class="grid grid-cols-2 gap-3">
                        <x-input
                            type="number"
                            name="delayValue"
                            min="0"
                            max="{{ $this::MAX_DELAY_VALUE }}"
                            wire:model="delayValue"
                            :aria-label="__('campaigns.email.delay_value')"
                            required
                        />
                        <x-select
                            name="delayUnit"
                            wire:model="delayUnit"
                            :options="\App\Enums\DelayUnit::options()"
                            :aria-label="__('campaigns.email.delay_unit')"
                        />
                    </div>

                    <p class="text-xs text-neutral-500 dark:text-neutral-400">
                        {{ $this->editsFirstEmail ? __('campaigns.email.delay_help_first') : __('campaigns.email.delay_help') }}
                    </p>

                    @error('delayValue')
                        <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                    @error('delayUnit')
                        <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </fieldset>
            </form>

            <x-slot:footer>
                <x-button x-on:click="close()">{{ __('Cancel') }}</x-button>
                <x-button type="submit" form="campaign-email-form" variant="primary" wire:loading.attr="disabled" wire:target="saveEmail">
                    {{ __('campaigns.email.save') }}
                </x-button>
            </x-slot:footer>
        </x-modal>

        <x-modal.confirm
            name="delete-campaign-email"
            action="deleteEmail"
            :heading="__('campaigns.email.delete_heading')"
            :confirm-label="__('campaigns.email.delete_confirm')"
        >
            {{ __('campaigns.email.delete_message', ['subject' => $this->emailToDeleteSubject]) }}
        </x-modal.confirm>
    @endif
</div>
