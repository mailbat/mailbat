<?php

use App\Concerns\SchedulesCampaigns;
use App\Enums\CampaignDeliveryStatus;
use App\Enums\CampaignRecipientStatus;
use App\Enums\CampaignStatus;
use App\Enums\CampaignType;
use App\Enums\DelayUnit;
use App\Enums\EmailFormat;
use App\Enums\Permission;
use App\Livewire\Toast;
use App\Models\Campaign;
use App\Models\CampaignEmail;
use App\Models\EmailTemplate;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\Rule;
use Laravel\Head\Facades\Head;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    use SchedulesCampaigns;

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

    /**
     * The format a new email is written in; its content is written in the editor after it is added.
     */
    public string $newEmailFormat = EmailFormat::Markdown->value;

    /**
     * The template of the library a new email starts from; null: it starts empty, in the chosen format.
     */
    public ?int $newEmailTemplateId = null;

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
     * Whether the user may add emails: only to a campaign that has not been started.
     */
    #[Computed]
    public function canAddEmails(): bool
    {
        return $this->canUpdate && $this->campaign->acceptsNewEmails();
    }

    /**
     * Whether the user may edit, move or delete the emails: until the campaign is completed.
     */
    #[Computed]
    public function canEditSequence(): bool
    {
        return $this->canUpdate && $this->campaign->hasEditableSequence();
    }

    #[Computed]
    public function canSend(): bool
    {
        return (bool) auth()->user()?->can(Permission::CampaignsSend->value);
    }

    /**
     * How the recipients stand at each email: waiting for it, sent it, or failed to get it.
     *
     * @return array<int, array{waiting: int, sent: int, failed: int}>
     */
    #[Computed]
    public function progress(): array
    {
        $progress = [];

        $waitingCounts = $this->campaign->recipients()
            ->where('status', CampaignRecipientStatus::Active)
            ->whereNotNull('next_campaign_email_id')
            ->groupBy('next_campaign_email_id')
            ->selectRaw('next_campaign_email_id, count(*) as aggregate')
            ->pluck('aggregate', 'next_campaign_email_id');

        $deliveryCounts = $this->campaign->deliveries()
            ->whereNotNull('campaign_email_id')
            ->groupBy('campaign_email_id', 'status')
            ->selectRaw('campaign_email_id, status, count(*) as aggregate')
            ->toBase()
            ->get();

        foreach ($this->timeline as ['email' => $email]) {
            $deliveries = $deliveryCounts->where('campaign_email_id', $email->id);

            $progress[$email->id] = [
                'waiting' => (int) ($waitingCounts[$email->id] ?? 0),
                'sent' => (int) $deliveries->where('status', CampaignDeliveryStatus::Sent->value)->sum('aggregate'),
                'failed' => (int) $deliveries->where('status', CampaignDeliveryStatus::Failed->value)->sum('aggregate'),
            ];
        }

        return $progress;
    }

    /**
     * The emails of the campaign in the queue: handed to the queue, not yet taken by a worker.
     */
    #[Computed]
    public function queuedEmailCount(): int
    {
        return $this->campaign->recipients()->whereNotNull('queued_at')->count();
    }

    /**
     * The subscribers the campaign would be sent to if it started now.
     */
    #[Computed]
    public function eligibleSubscriberCount(): int
    {
        return $this->campaign->eligibleSubscribers()->count();
    }

    /**
     * Open the start confirmation, which tells how many subscribers will be enrolled.
     */
    public function confirmStart(): void
    {
        $this->authorize(Permission::CampaignsSend->value);

        unset($this->eligibleSubscriberCount);

        $this->dispatch('open-modal', name: 'start-campaign');
    }

    /**
     * Open the schedule dialog, with the current start time (if any) in it.
     */
    public function openScheduleDialog(): void
    {
        $this->authorize(Permission::CampaignsSend->value);

        if (! $this->campaign->canBeScheduled()) {
            Toast::danger(__('campaigns.schedule.requirements'));

            return;
        }

        $this->fillScheduledAt($this->campaign);

        $this->dispatch('open-modal', name: 'schedule-campaign');
    }

    /**
     * Start the campaign by itself at the entered time.
     */
    public function scheduleCampaign(): void
    {
        $this->authorize(Permission::CampaignsSend->value);

        if (! $this->campaign->canBeScheduled()) {
            Toast::danger(__('campaigns.schedule.requirements'));

            return;
        }

        if (! $this->scheduleAtEnteredTime($this->campaign)) {
            return;
        }

        $this->dispatch('close-modal', name: 'schedule-campaign');

        Toast::success(__('campaigns.schedule.scheduled', ['date' => $this->campaign->scheduledAtLabel()]));
    }

    public function cancelSchedule(): void
    {
        $this->authorize(Permission::CampaignsSend->value);

        $this->campaign->cancelSchedule();

        Toast::success(__('campaigns.schedule.cancelled'));
    }

    public function startCampaign(): void
    {
        $this->authorize(Permission::CampaignsSend->value);

        if (! $this->campaign->canBeStarted()) {
            Toast::danger(__('campaigns.lifecycle.start_requirements'));

            return;
        }

        $enrolledCount = $this->campaign->start();
        $this->forgetProgress();

        Toast::success(__('campaigns.lifecycle.started', ['count' => $enrolledCount]));
    }

    public function pauseCampaign(): void
    {
        $this->authorize(Permission::CampaignsSend->value);

        if ($this->campaign->status === CampaignStatus::Active) {
            $this->campaign->pause();

            Toast::success(__('campaigns.lifecycle.paused'));
        }
    }

    public function resumeCampaign(): void
    {
        $this->authorize(Permission::CampaignsSend->value);

        if ($this->campaign->status === CampaignStatus::Paused) {
            $this->campaign->resume();
            $this->forgetProgress();

            Toast::success(__('campaigns.lifecycle.resumed'));
        }
    }

    /**
     * The recipients still on their way, who would get no more emails if the campaign were stopped now.
     */
    #[Computed]
    public function recipientsOnTheirWay(): int
    {
        return $this->campaign->recipients()->where('status', CampaignRecipientStatus::Active)->count();
    }

    /**
     * Open the stop confirmation, which tells how many recipients are still on their way.
     */
    public function confirmStop(): void
    {
        $this->authorize(Permission::CampaignsSend->value);

        unset($this->recipientsOnTheirWay);

        $this->dispatch('open-modal', name: 'stop-campaign');
    }

    public function stopCampaign(): void
    {
        $this->authorize(Permission::CampaignsSend->value);

        $this->campaign->refresh();

        if ($this->campaign->status->canBeStopped()) {
            $this->campaign->stop();
            $this->forgetProgress();
            unset($this->canAddEmails, $this->canEditSequence);

            Toast::success(__('campaigns.lifecycle.stopped'));
        }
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

        if (! $this->sequenceAllows($emailId === null, $emailId)) {
            return;
        }

        $this->resetValidation();

        if ($emailId === null) {
            $this->reset('editedEmailId', 'subject', 'newEmailFormat', 'newEmailTemplateId', 'delayValue', 'delayUnit');

            // The first email usually welcomes the subscriber right away.
            if ($this->timeline === []) {
                $this->delayValue = '0';
                $this->delayUnit = DelayUnit::Minutes->value;
            }
        } else {
            $email = $this->findEmail($emailId);

            $this->editedEmailId = $email->id;
            $this->subject = $email->subject;
            $this->delayValue = (string) $email->delay_value;
            $this->delayUnit = $email->delay_unit->value;
        }

        unset($this->editsFirstEmail);

        $this->dispatch('open-modal', name: 'campaign-email');
    }

    public function saveEmail(): void
    {
        $this->authorize(Permission::CampaignsUpdate->value);

        if (! $this->sequenceAllows($this->editedEmailId === null, $this->editedEmailId)) {
            $this->dispatch('close-modal', name: 'campaign-email');

            return;
        }

        $this->subject = trim($this->subject);

        $this->validate([
            'subject' => ['required', 'string', 'max:255'],
            'newEmailFormat' => ['required', Rule::enum(EmailFormat::class)],
            'newEmailTemplateId' => ['nullable', 'integer', Rule::exists('email_templates', 'id')],
            'delayValue' => ['required', 'integer', 'min:0', 'max:'.self::MAX_DELAY_VALUE],
            'delayUnit' => ['required', Rule::enum(DelayUnit::class)],
        ], attributes: [
            'subject' => __('campaigns.email.subject'),
            'newEmailFormat' => __('campaigns.email.format'),
            'newEmailTemplateId' => __('content.templates.template'),
            'delayValue' => __('campaigns.email.delay_value'),
            'delayUnit' => __('campaigns.email.delay_unit'),
        ]);

        $attributes = [
            'subject' => $this->subject,
            'delay_value' => (int) $this->delayValue,
            'delay_unit' => $this->delayUnit,
        ];

        if ($this->editedEmailId === null) {
            $template = is_null($this->newEmailTemplateId) ? null : EmailTemplate::query()->find($this->newEmailTemplateId);

            $email = $this->campaign->emails()->create([
                'format' => $this->newEmailFormat,
                ...($template?->contentForEmail() ?? []),
                ...$attributes,
                'position' => (int) $this->campaign->emails()->max('position') + 1,
            ]);

            Toast::success(__('campaigns.messages.email_added'));

            $this->sequenceChanged();
            $this->redirectRoute('campaigns.emails.edit', ['campaign' => $this->campaign, 'email' => $email], navigate: true);

            return;
        }

        $this->findEmail($this->editedEmailId)->update($attributes);

        Toast::success(__('campaigns.messages.email_updated'));

        $this->reset('editedEmailId', 'subject', 'newEmailFormat', 'newEmailTemplateId', 'delayValue', 'delayUnit');
        $this->sequenceChanged();

        $this->dispatch('close-modal', name: 'campaign-email');
    }

    /**
     * The templates of the library a new email can start from, by name.
     *
     * @return Collection<int, EmailTemplate>
     */
    #[Computed]
    public function templates(): Collection
    {
        return EmailTemplate::query()->orderBy('name')->orderBy('id')->get(['id', 'name', 'subject', 'format']);
    }

    /**
     * A template was picked for the new email: its subject is offered while none is written yet.
     */
    public function updatedNewEmailTemplateId(): void
    {
        $template = $this->templates->firstWhere('id', $this->newEmailTemplateId);

        if (filled($template?->subject) && trim($this->subject) === '') {
            $this->subject = $template->subject;
        }
    }

    /**
     * Move an email to a new zero-based place of the sequence (wire:sort calls it after a drag and drop).
     */
    public function sortEmail(int $emailId, int $position): void
    {
        $this->authorize(Permission::CampaignsUpdate->value);

        if (! $this->sequenceAllows(emailId: $emailId, targetPosition: $position)) {
            return;
        }

        $this->campaign->moveEmail($this->findEmail($emailId), $position);

        $this->sequenceChanged();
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

        if (! $this->sequenceAllows(emailId: $emailId)) {
            return;
        }

        $this->emailToDelete = $this->findEmail($emailId)->id;

        $this->dispatch('open-modal', name: 'delete-campaign-email');
    }

    public function deleteEmail(): void
    {
        $this->authorize(Permission::CampaignsUpdate->value);

        if (! $this->sequenceAllows(emailId: (int) $this->emailToDelete)) {
            return;
        }

        $this->findEmail((int) $this->emailToDelete)->delete();
        $this->campaign->renumberEmails();

        $this->emailToDelete = null;
        $this->sequenceChanged();

        Toast::success(__('campaigns.messages.email_deleted'));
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
     * Whether the campaign's state allows the change: adding emails only before the start, any other change until the
     * campaign is completed, and in a broadcast nothing that touches an email that has gone out (or moves one before
     * it). When it does not (e.g. the page was opened before the campaign was started), it says why.
     */
    private function sequenceAllows(bool $addsEmail = false, ?int $emailId = null, ?int $targetPosition = null): bool
    {
        $this->campaign->refresh();
        unset($this->canAddEmails, $this->canEditSequence);

        if ($addsEmail && ! $this->campaign->acceptsNewEmails()) {
            Toast::danger(__('campaigns.messages.adding_locked'));

            return false;
        }

        if (! $this->campaign->hasEditableSequence()) {
            Toast::danger(__('campaigns.messages.sequence_locked'));

            return false;
        }

        $sentEmailCount = $this->campaign->emails()->whereNotNull('dispatched_at')->count();
        $email = is_null($emailId) ? null : $this->findEmail($emailId);

        if ($this->campaign->type === CampaignType::Broadcast && (
            ($email && $this->campaign->isEmailLocked($email))
            || (! is_null($targetPosition) && $targetPosition < $sentEmailCount)
        )) {
            Toast::danger(__('campaigns.messages.email_locked'));

            return false;
        }

        return true;
    }

    /**
     * Recipients already in the campaign follow the new sequence, and the page shows it.
     */
    private function sequenceChanged(): void
    {
        if ($this->campaign->status !== CampaignStatus::Draft) {
            $this->campaign->rescheduleRecipients();
            $this->campaign->completeIfFinished();
        }

        unset($this->timeline, $this->totalDuration);
        $this->forgetProgress();
    }

    private function forgetProgress(): void
    {
        unset($this->progress);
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
                <div class="flex flex-wrap items-center gap-2">
                    <h1 class="text-xl font-semibold text-neutral-900 dark:text-neutral-100">{{ $campaign->name }}</h1>
                    @if ($campaign->isScheduled())
                        <x-badge color="accent" data-test="campaign-status">{{ __('campaigns.schedule.badge') }}</x-badge>
                    @else
                        <x-badge :color="$campaign->status->color()" data-test="campaign-status">{{ $campaign->status->label() }}</x-badge>
                    @endif
                    <x-badge :title="$campaign->type->description()">{{ __('campaigns.types.'.$campaign->type->value.'.short') }}</x-badge>
                </div>
                <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">
                    {{ __('campaigns.timeline.summary', ['count' => count($this->timeline), 'duration' => \App\Enums\DelayUnit::describeMinutes($this->totalDuration)]) }}
                    @if ($campaign->isScheduled())
                        · <span data-test="scheduled-at">{{ __('campaigns.schedule.starts_at', ['date' => $campaign->scheduledAtLabel()]) }}</span>
                    @endif
                    @if ($campaign->started_at)
                        · {{ __('campaigns.lifecycle.started_at', ['date' => $campaign->started_at->translatedFormat(__('formats.datetime'))]) }}
                    @endif
                </p>
            </div>

            <div class="flex flex-col gap-3 sm:flex-row sm:items-center">
                @if ($campaign->status !== \App\Enums\CampaignStatus::Draft)
                    <x-button icon="chart-bar" :href="route('campaigns.stats', $campaign)" wire:navigate>
                        {{ __('campaigns.stats_action') }}
                    </x-button>
                @endif

                @if ($this->canUpdate || ($this->canSend && $campaign->status === \App\Enums\CampaignStatus::Draft && $campaign->type === \App\Enums\CampaignType::Broadcast))
                    <x-dropdown align="end" width="w-56">
                        <x-slot:trigger class="justify-center border border-neutral-200 px-3 py-3 text-sm font-medium text-neutral-900 shadow-xs hover:bg-neutral-50 dark:border-neutral-700 dark:text-neutral-100 dark:hover:bg-neutral-800" :aria-label="__('campaigns.actions_menu')" :title="__('campaigns.actions_menu')" data-test="campaign-actions">
                            <x-icon.ellipsis-vertical class="size-5" />
                        </x-slot:trigger>

                        @if ($this->canUpdate)
                            <x-dropdown.item icon="pencil-square" :href="route('campaigns.edit', $campaign)" data-test="edit-campaign">
                                {{ __('campaigns.edit') }}
                            </x-dropdown.item>
                        @endif

                        @if ($this->canSend && $campaign->status === \App\Enums\CampaignStatus::Draft && $campaign->type === \App\Enums\CampaignType::Broadcast)
                            <x-dropdown.item
                                icon="clock"
                                wire:click="openScheduleDialog"
                                :disabled="! $campaign->canBeScheduled()"
                                :title="$campaign->canBeScheduled() ? null : __('campaigns.lifecycle.start_requirements')"
                                class="disabled:cursor-not-allowed disabled:opacity-50"
                                data-test="schedule-button"
                            >
                                {{ $campaign->isScheduled() ? __('campaigns.schedule.change') : __('campaigns.schedule.button') }}
                            </x-dropdown.item>

                            @if ($campaign->isScheduled())
                                <x-dropdown.item icon="x-mark" wire:click="cancelSchedule" data-test="cancel-schedule">
                                    {{ __('campaigns.schedule.cancel') }}
                                </x-dropdown.item>
                            @endif
                        @endif
                    </x-dropdown>
                @endif

                @if ($this->canAddEmails)
                    <x-button icon="plus" wire:click="openEmailDialog">
                        {{ __('campaigns.email.add') }}
                    </x-button>
                @endif

                @if ($this->canSend)
                    @switch($campaign->status)
                        @case(\App\Enums\CampaignStatus::Draft)
                            <x-button
                                variant="primary"
                                icon="play"
                                wire:click="confirmStart"
                                :disabled="! $campaign->canBeStarted()"
                                :title="$campaign->canBeStarted() ? null : __('campaigns.lifecycle.start_requirements')"
                            >
                                {{ __('campaigns.lifecycle.start') }}
                            </x-button>
                            @break
                        @case(\App\Enums\CampaignStatus::Active)
                            <x-button icon="pause" wire:click="pauseCampaign" wire:loading.attr="disabled" wire:target="pauseCampaign">
                                {{ __('campaigns.lifecycle.pause') }}
                            </x-button>
                            @break
                        @case(\App\Enums\CampaignStatus::Paused)
                            <x-button variant="primary" icon="play" wire:click="resumeCampaign" wire:loading.attr="disabled" wire:target="resumeCampaign">
                                {{ __('campaigns.lifecycle.resume') }}
                            </x-button>
                            @break
                    @endswitch

                    @if ($campaign->status->canBeStopped())
                        <x-button variant="danger" icon="stop" wire:click="confirmStop">
                            {{ __('campaigns.lifecycle.stop') }}
                        </x-button>
                    @endif
                @endif
            </div>
        </div>

        @if ($campaign->status === \App\Enums\CampaignStatus::Paused)
            <div class="mt-4 flex items-start gap-3 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800 dark:border-amber-500/20 dark:bg-amber-500/10 dark:text-amber-300">
                <x-icon.pause class="mt-0.5 size-4 shrink-0" />
                {{ __('campaigns.lifecycle.paused_at', ['date' => $campaign->paused_at?->translatedFormat(__('formats.datetime'))]) }}
            </div>
        @elseif ($campaign->status === \App\Enums\CampaignStatus::Completed)
            <div class="mt-4 flex items-start gap-3 rounded-lg border border-accent/20 bg-accent/5 px-4 py-3 text-sm text-accent-content" data-test="campaign-completed">
                <x-icon.flag class="mt-0.5 size-4 shrink-0" />
                <div>
                    <p class="font-medium">{{ __('campaigns.lifecycle.completed_at', ['date' => $campaign->completed_at?->translatedFormat(__('formats.datetime'))]) }}</p>
                    <p class="mt-0.5 opacity-80">{{ __('campaigns.lifecycle.completed_help') }}</p>
                </div>
            </div>
        @elseif ($campaign->status === \App\Enums\CampaignStatus::Stopped)
            <div class="mt-4 flex items-start gap-3 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800 dark:border-red-500/20 dark:bg-red-500/10 dark:text-red-300" data-test="campaign-stopped">
                <x-icon.stop class="mt-0.5 size-4 shrink-0" />
                <div>
                    <p class="font-medium">{{ __('campaigns.lifecycle.stopped_at', ['date' => $campaign->stopped_at?->translatedFormat(__('formats.datetime'))]) }}</p>
                    <p class="mt-0.5 opacity-80">{{ __('campaigns.lifecycle.stopped_help') }}</p>
                </div>
            </div>
        @elseif ($campaign->status === \App\Enums\CampaignStatus::Draft && $this->canSend && ! $campaign->canBeStarted())
            <p class="mt-4 text-sm text-neutral-500 dark:text-neutral-400">{{ __('campaigns.lifecycle.start_requirements') }}</p>
        @endif

        @if ($campaign->status !== \App\Enums\CampaignStatus::Draft && $this->queuedEmailCount > 0)
            @php
                $workerStatus = app(\App\Actions\TrackBackgroundProcesses::class)->status()['worker'];
            @endphp
            <p @class([
                'mt-4 inline-flex items-center gap-2 text-sm',
                'text-neutral-500 dark:text-neutral-400' => ! ($workerStatus['is_stale'] ?? false),
                'font-medium text-red-700 dark:text-red-400' => $workerStatus['is_stale'] ?? false,
            ]) data-test="queued-emails">
                <x-icon.clock class="size-4 shrink-0" />
                {{ trans_choice('background_processes.queued', $this->queuedEmailCount, ['count' => number_format($this->queuedEmailCount, 0, ',', ' ')]) }}
            </p>
        @endif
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
                <p class="mt-0.5 text-xs text-neutral-500 dark:text-neutral-400">{{ __('campaigns.timeline.start_help.'.$campaign->type->value) }}</p>

                <div class="mt-2 flex flex-wrap gap-1">
                    @forelse ($campaign->mailingLists()->orderBy('name')->get() as $mailingList)
                        <x-badge wire:key="list-{{ $mailingList->id }}">
                            <x-icon.queue-list class="size-3" />
                            {{ $mailingList->name }}
                        </x-badge>
                    @empty
                        <x-badge color="amber">{{ __('campaigns.no_lists') }}</x-badge>
                    @endforelse

                    @if ($campaign->segment)
                        <x-badge color="sky" data-test="campaign-segment">
                            <x-icon.funnel class="size-3" />
                            {{ __('segments.campaign.badge', ['name' => $campaign->segment->name]) }}
                        </x-badge>
                    @endif
                </div>
            </div>
        </div>

        {{-- Emails --}}
        @php
            $isBroadcast = $campaign->type === \App\Enums\CampaignType::Broadcast;
            $isStarted = $campaign->status !== \App\Enums\CampaignStatus::Draft;
            $sentEmailCount = collect($this->timeline)->filter(fn (array $step): bool => $campaign->isEmailLocked($step['email']))->count();
        @endphp

        <ol @if ($this->canEditSequence) wire:sort="sortEmail" @endif class="relative" aria-label="{{ __('campaigns.columns.emails') }}">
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
                                @php
                                    $isLocked = $campaign->isEmailLocked($email);
                                @endphp

                                @if ($this->canEditSequence && ! $isLocked)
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

                                        @if ($isBroadcast && $email->dispatched_at)
                                            <span aria-hidden="true">·</span>
                                            <span class="inline-flex items-center gap-1 font-medium text-green-700 dark:text-green-400">
                                                <x-icon.check class="size-3" />
                                                {{ __('campaigns.timeline.dispatched_at', ['date' => $email->dispatched_at->translatedFormat(__('formats.datetime'))]) }}
                                            </span>
                                        @elseif ($isBroadcast && $isStarted && ! $campaign->status->hasEnded())
                                            <span aria-hidden="true">·</span>
                                            <span class="font-medium text-neutral-700 dark:text-neutral-300">
                                                {{ __('campaigns.timeline.scheduled_for', ['date' => $campaign->broadcastTimeOf($email)?->translatedFormat(__('formats.datetime'))]) }}
                                            </span>
                                        @endif
                                    </div>

                                    <h3 class="mt-1 flex items-center gap-2 text-sm font-semibold text-neutral-900 dark:text-neutral-100">
                                        <x-icon.envelope class="size-4 shrink-0 text-neutral-400 dark:text-neutral-500" />
                                        <a href="{{ route('campaigns.emails.edit', [$campaign, $email]) }}" wire:navigate class="truncate hover:text-accent-content hover:underline" wire:sort:ignore>{{ $email->subject }}</a>
                                        <x-badge color="neutral" class="shrink-0">{{ $email->format->label() }}</x-badge>
                                        @if ($email->hasSubjectTest())
                                            <x-badge color="accent" class="shrink-0" :title="implode(' / ', $email->subjectVariants())" data-test="subject-test-badge">{{ __('campaigns.subject_test.badge', ['count' => count($email->subjectVariants())]) }}</x-badge>
                                        @endif
                                    </h3>

                                    @if ($email->hasContent())
                                        <p class="mt-1.5 line-clamp-2 text-sm text-neutral-500 dark:text-neutral-400">{{ $email->excerpt() }}</p>
                                    @else
                                        <p class="mt-1.5 inline-flex items-center gap-1.5 text-sm font-medium text-amber-600 dark:text-amber-400" data-test="email-without-content">
                                            <x-icon.exclamation-triangle class="size-4" />
                                            {{ __('campaigns.email.no_content') }}
                                        </p>
                                    @endif

                                    @if ($campaign->status !== \App\Enums\CampaignStatus::Draft)
                                        @php
                                            $emailProgress = $this->progress[$email->id] ?? ['waiting' => 0, 'sent' => 0, 'failed' => 0];
                                        @endphp

                                        <div class="mt-3 flex flex-wrap items-center gap-1.5" data-test="email-progress">
                                            <x-badge :color="$emailProgress['waiting'] > 0 ? 'accent' : 'neutral'">
                                                <x-icon.user-group class="size-3" />
                                                {{ __('campaigns.progress.waiting', ['count' => number_format($emailProgress['waiting'], 0, ',', ' ')]) }}
                                            </x-badge>
                                            <x-badge color="green">
                                                <x-icon.check class="size-3" />
                                                {{ __('campaigns.progress.sent', ['count' => number_format($emailProgress['sent'], 0, ',', ' ')]) }}
                                            </x-badge>
                                            @if ($emailProgress['failed'] > 0)
                                                <x-badge color="red">
                                                    <x-icon.exclamation-triangle class="size-3" />
                                                    {{ __('campaigns.progress.failed', ['count' => number_format($emailProgress['failed'], 0, ',', ' ')]) }}
                                                </x-badge>
                                            @endif
                                        </div>
                                    @endif
                                </div>

                                @if ($this->canEditSequence && $isLocked)
                                    <div class="flex shrink-0 items-center gap-0.5" wire:sort:ignore>
                                        <x-button size="sm" variant="ghost" icon="eye" :href="route('campaigns.emails.edit', [$campaign, $email])" wire:navigate :aria-label="__('campaigns.email.view_content')" :title="__('campaigns.email.view_content')" />
                                        <span class="p-1 text-neutral-400 dark:text-neutral-500" title="{{ __('campaigns.timeline.locked') }}">
                                            <x-icon.lock-closed class="size-4" />
                                            <span class="sr-only">{{ __('campaigns.timeline.locked') }}</span>
                                        </span>
                                    </div>
                                @elseif ($this->canEditSequence)
                                    <div class="flex shrink-0 items-center gap-0.5" wire:sort:ignore>
                                        <x-button
                                            size="sm"
                                            variant="ghost"
                                            icon="chevron-up"
                                            wire:click="moveEmail({{ $email->id }}, -1)"
                                            :disabled="$index <= $sentEmailCount"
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
                                            :href="route('campaigns.emails.edit', [$campaign, $email])"
                                            wire:navigate
                                            :aria-label="__('campaigns.email.content')"
                                            :title="__('campaigns.email.content')"
                                        />
                                        <x-button
                                            size="sm"
                                            variant="ghost"
                                            icon="cog-6-tooth"
                                            wire:click="openEmailDialog({{ $email->id }})"
                                            :aria-label="__('campaigns.email.settings')"
                                            :title="__('campaigns.email.settings')"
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

                        @if ($this->canAddEmails)
                            <x-button variant="primary" icon="plus" class="mt-4" wire:click="openEmailDialog">
                                {{ __('campaigns.email.add') }}
                            </x-button>
                        @endif
                    </div>
                @else
                    <p class="text-sm font-semibold text-neutral-900 dark:text-neutral-100">{{ __('campaigns.timeline.end') }}</p>
                    <p class="mt-0.5 text-xs text-neutral-500 dark:text-neutral-400">
                        {{ __('campaigns.timeline.end_help.'.$campaign->type->value, ['duration' => \App\Enums\DelayUnit::describeMinutes($this->totalDuration)]) }}
                    </p>

                    @if ($this->canAddEmails)
                        <button
                            type="button"
                            wire:click="openEmailDialog"
                            class="mt-3 inline-flex cursor-pointer items-center gap-2 rounded-lg border border-dashed border-neutral-300 px-4 py-2.5 text-sm font-medium text-neutral-600 transition-colors hover:border-accent hover:text-accent-content dark:border-neutral-700 dark:text-neutral-300"
                        >
                            <x-icon.plus class="size-4" />
                            {{ __('campaigns.email.add') }}
                        </button>
                    @elseif ($this->canUpdate && ! $campaign->status->hasEnded())
                        <p class="mt-3 inline-flex items-center gap-2 text-xs text-neutral-500 dark:text-neutral-400">
                            <x-icon.lock-closed class="size-3.5" />
                            {{ __('campaigns.timeline.adding_locked') }}
                        </p>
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

                @if ($editedEmailId === null && $this->templates->isNotEmpty())
                    <div class="space-y-2">
                        <x-select
                            name="newEmailTemplateId"
                            wire:model.live="newEmailTemplateId"
                            :label="__('content.templates.start_from')"
                            :placeholder="__('content.templates.start_empty')"
                            :options="$this->templates->pluck('name', 'id')->all()"
                            data-test="new-email-template"
                        />
                        <p class="text-xs text-neutral-500 dark:text-neutral-400">{{ __('content.templates.start_from_help') }}</p>

                        @error('newEmailTemplateId')
                            <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                        @enderror
                    </div>
                @endif

                @if ($editedEmailId === null && is_null($newEmailTemplateId))
                    <div class="space-y-2">
                        <x-select
                            name="newEmailFormat"
                            wire:model="newEmailFormat"
                            :label="__('campaigns.email.format')"
                            :options="\App\Enums\EmailFormat::options()"
                        />
                        <p class="text-xs text-neutral-500 dark:text-neutral-400">{{ __('campaigns.email.format_help') }}</p>

                        @error('newEmailFormat')
                            <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                        @enderror
                    </div>
                @endif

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

    @if ($this->canSend && $campaign->status->canBeStopped())
        <x-modal.confirm
            name="stop-campaign"
            action="stopCampaign"
            :heading="__('campaigns.lifecycle.stop_heading')"
            :confirm-label="__('campaigns.lifecycle.stop_confirm')"
        >
            {{ __('campaigns.lifecycle.stop_message', ['name' => $campaign->name, 'count' => number_format($this->recipientsOnTheirWay, 0, ',', ' ')]) }}
        </x-modal.confirm>
    @endif

    @if ($this->canSend && $campaign->status === \App\Enums\CampaignStatus::Draft)
        <x-modal.confirm
            name="start-campaign"
            action="startCampaign"
            variant="primary"
            :heading="__('campaigns.lifecycle.start_heading')"
            :confirm-label="__('campaigns.lifecycle.start_confirm')"
        >
            {{ __('campaigns.lifecycle.start_message.'.$campaign->type->value, ['count' => number_format($this->eligibleSubscriberCount, 0, ',', ' ')]) }}
        </x-modal.confirm>
    @endif

    @if ($this->canSend && $campaign->status === \App\Enums\CampaignStatus::Draft && $campaign->type === \App\Enums\CampaignType::Broadcast)
        <x-modal name="schedule-campaign" :heading="__('campaigns.schedule.heading')">
            <div class="space-y-2">
                <p class="text-sm text-neutral-600 dark:text-neutral-400">{{ __('campaigns.schedule.description', ['timezone' => \App\Models\Setting::timezone()]) }}</p>

                <x-input
                    type="datetime-local"
                    name="scheduledAt"
                    wire:model="scheduledAt"
                    :label="__('campaigns.schedule.start_time')"
                    :min="now()->setTimezone(\App\Models\Setting::timezone())->format('Y-m-d\TH:i')"
                    required
                />

                @error('scheduledAt')
                    <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                @enderror

                @can(\App\Enums\Permission::SettingsView->value)
                    <a href="{{ route('system-settings.edit') }}" wire:navigate class="text-xs font-medium text-accent-content hover:underline">{{ __('campaigns.schedule.change_timezone') }}</a>
                @endcan
            </div>

            <x-slot:footer>
                <x-button x-on:click="close()">{{ __('Cancel') }}</x-button>
                <x-button variant="primary" wire:click="scheduleCampaign" wire:loading.attr="disabled" wire:target="scheduleCampaign" data-test="schedule-confirm">
                    {{ __('campaigns.schedule.confirm') }}
                </x-button>
            </x-slot:footer>
        </x-modal>
    @endif
</div>
