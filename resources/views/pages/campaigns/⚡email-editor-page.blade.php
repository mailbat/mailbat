<?php

use App\Concerns\EditsEmailContent;
use App\Enums\CampaignType;
use App\Enums\EmailBlockType;
use App\Enums\EmailFormat;
use App\Enums\Permission;
use App\Enums\SubjectTestMetric;
use App\Livewire\Toast;
use App\Mail\CampaignMail;
use App\Mail\EmailContent;
use App\Mail\MergeTags;
use App\Models\Campaign;
use App\Models\CampaignEmail;
use App\Models\CustomField;
use App\Models\EmailImage;
use App\Models\EmailTemplate;
use App\Models\Subscriber;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Laravel\Head\Facades\Head;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

new class extends Component
{
    use EditsEmailContent;
    use WithFileUploads;

    public Campaign $campaign;

    public CampaignEmail $email;

    public string $subject = '';

    /**
     * The subjects tested against the subject in an A/B test (variants B, C…); none: no test.
     *
     * @var list<string>
     */
    public array $alternativeSubjects = [];

    /**
     * Whether a broadcast's test goes to a share of the recipients first, and the rest get the winner.
     */
    public bool $picksSubjectWinner = false;

    public int|string $subjectTestPercentage = 20;

    public int|string $subjectTestHours = 4;

    public string $subjectTestMetric = SubjectTestMetric::Opens->value;

    /**
     * The name the email is saved under as a template.
     */
    public string $templateName = '';

    /**
     * The template the "load template" dialog has picked.
     */
    public ?int $templateToLoad = null;

    /**
     * The addresses the test email goes to, separated by commas; the signed-in user's address by default.
     */
    public string $testRecipients = '';

    /**
     * The subscriber whose data the merge tags show in the preview and the test emails; null: made-up data.
     */
    public ?int $previewSubscriberId = null;

    /**
     * The most subscribers offered for the preview.
     */
    public const int PREVIEW_SUBSCRIBERS_SHOWN = 25;

    /**
     * The most addresses one test email goes to.
     */
    public const int TEST_MAIL_MAX_RECIPIENTS = 5;

    /**
     * The most test emails a user sends in TEST_MAIL_DECAY_SECONDS.
     */
    public const int TEST_MAIL_MAX_ATTEMPTS = 10;

    public const int TEST_MAIL_DECAY_SECONDS = 600;

    public function mount(Campaign $campaign, CampaignEmail $email): void
    {
        abort_unless($email->campaign_id === $campaign->id, 404);

        $this->campaign = $campaign;
        $this->email = $email;
        $this->fillFromEmail();
        $this->testRecipients = (string) auth()->user()?->email;

        Head::title($email->subject.' – '.$campaign->name);
    }

    /**
     * Whether the current user may change the email, and the campaign still lets it be changed.
     */
    #[Computed]
    public function isEditable(): bool
    {
        return (bool) auth()->user()?->can(Permission::CampaignsUpdate->value)
            && $this->campaign->hasEditableSequence()
            && ! $this->campaign->isEmailLocked($this->email);
    }

    /**
     * Why the email cannot be changed, if it cannot be.
     */
    #[Computed]
    public function lockReason(): ?string
    {
        return match (true) {
            ! auth()->user()?->can(Permission::CampaignsUpdate->value) => __('campaigns.editor.read_only'),
            ! $this->campaign->hasEditableSequence() => __('campaigns.messages.sequence_locked'),
            $this->campaign->isEmailLocked($this->email) => __('campaigns.editor.sent_locked'),
            default => null,
        };
    }

    /**
     * Whether the editor holds changes that are not saved yet.
     */
    #[Computed]
    public function isDirty(): bool
    {
        return $this->subject !== $this->email->subject
            || $this->alternativeSubjects !== array_values($this->email->alternative_subjects ?? [])
            || $this->picksSubjectWinner !== ! is_null($this->email->subject_test_percentage)
            || ($this->picksSubjectWinner && (
                (int) $this->subjectTestPercentage !== $this->email->subject_test_percentage
                || (int) $this->subjectTestHours !== $this->email->subject_test_hours
                || $this->subjectTestMetric !== $this->email->subject_test_metric?->value
            ))
            || $this->format !== $this->email->format->value
            || $this->body !== $this->email->body
            || $this->emailLayoutId !== $this->email->email_layout_id
            || $this->blocks !== $this->blocksWithIds($this->email->blocks);
    }

    /**
     * The email as it would be sent now, rendered without tracking: HTML for the preview frame.
     */
    #[Computed]
    public function previewDocument(): string
    {
        return CampaignMail::previewDocument($this->draftEmail(), $this->previewSubscriber);
    }

    /**
     * The subscribers of the campaign's lists the preview can be shown for. Their data is only offered to those who
     * may see the subscribers.
     *
     * @return Collection<int, Subscriber>
     */
    #[Computed]
    public function previewSubscribers(): Collection
    {
        if (! auth()->user()?->can(Permission::SubscribersView->value)) {
            return new Collection;
        }

        return $this->campaign->eligibleSubscribers()
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->orderBy('email')
            ->limit(self::PREVIEW_SUBSCRIBERS_SHOWN)
            ->get();
    }

    /**
     * The picked preview subscriber, if it is one of those offered.
     */
    #[Computed]
    public function previewSubscriber(): ?Subscriber
    {
        return is_null($this->previewSubscriberId) ? null : $this->previewSubscribers->firstWhere('id', $this->previewSubscriberId);
    }

    /**
     * The keys of the custom attributes the subscribers of the campaign's lists have, sorted.
     *
     * @return list<string>
     */
    #[Computed]
    public function attributeKeys(): array
    {
        $keys = [];

        $this->campaign->eligibleSubscribers()
            ->whereNotNull('attributes')
            ->limit(1000)
            ->pluck('attributes')
            ->each(function (mixed $attributes) use (&$keys): void {
                foreach (array_keys(is_array($attributes) ? $attributes : (json_decode((string) $attributes, true) ?: [])) as $key) {
                    $keys[(string) $key] = true;
                }
            });

        $keys = array_map('strval', array_keys($keys));
        $keys = [...$keys, ...CustomField::query()->pluck('key')->all()];
        $keys = array_values(array_unique($keys));
        sort($keys, SORT_NATURAL | SORT_FLAG_CASE);

        return array_values(array_diff($keys, MergeTags::BUILT_IN_TAGS));
    }

    /**
     * The tags of the subject and the content that are neither built in nor an attribute of a subscriber on the lists:
     * likely typos, which would come out empty (or as their fallback).
     *
     * @return list<string>
     */
    #[Computed]
    public function unknownMergeTags(): array
    {
        $usedKeys = MergeTags::keysIn($this->subject.' '.implode(' ', $this->alternativeSubjects).' '.$this->body.' '.json_encode($this->blocks, JSON_UNESCAPED_UNICODE));

        return array_values(array_diff($usedKeys, MergeTags::BUILT_IN_TAGS, $this->attributeKeys));
    }

    /**
     * The subject as the preview shows it, its tags replaced.
     */
    #[Computed]
    public function previewSubject(): string
    {
        return CampaignMail::preview($this->draftEmail(), $this->previewSubscriber)->mergeTags()->inText($this->subject);
    }

    /**
     * Whether the current user may send test emails. A sent (locked) email can still be tested.
     */
    #[Computed]
    public function canSendTestMail(): bool
    {
        return (bool) auth()->user()?->can(Permission::CampaignsUpdate->value);
    }

    /**
     * Send the email as it is in the editor (saved or not) to the given addresses, right away, marked as a test.
     * Nothing is tracked and the unsubscribe link leads nowhere.
     */
    public function sendTestMail(): void
    {
        $this->authorize(Permission::CampaignsUpdate->value);
        $this->resetErrorBag('testRecipients');

        $recipients = array_values(array_unique(array_filter(
            array_map(fn (string $address): string => mb_strtolower(trim($address)), preg_split('/[\s,;]+/', $this->testRecipients) ?: []),
            fn (string $address): bool => $address !== '',
        )));

        $validator = validator(
            ['testRecipients' => $recipients, 'subject' => trim($this->subject)],
            [
                'testRecipients' => ['required', 'array', 'max:'.self::TEST_MAIL_MAX_RECIPIENTS],
                'testRecipients.*' => ['email', 'max:255'],
                'subject' => ['required'],
            ],
            [
                'testRecipients.*.email' => __('campaigns.test_mail.invalid_address', ['address' => ':input']),
                'subject.required' => __('campaigns.test_mail.subject_required'),
            ],
            ['testRecipients' => __('campaigns.test_mail.recipients')],
        );

        if ($validator->fails()) {
            $this->addError('testRecipients', $validator->errors()->first());

            return;
        }

        $rateLimitKey = 'campaign-test-mail:'.auth()->id();

        if (RateLimiter::tooManyAttempts($rateLimitKey, self::TEST_MAIL_MAX_ATTEMPTS)) {
            $this->addError('testRecipients', __('campaigns.test_mail.throttled', ['minutes' => (int) ceil(RateLimiter::availableIn($rateLimitKey) / 60)]));

            return;
        }

        RateLimiter::hit($rateLimitKey, self::TEST_MAIL_DECAY_SECONDS);

        try {
            Mail::to($recipients)->send(CampaignMail::test($this->draftEmail(), $this->previewSubscriber));
        } catch (TransportExceptionInterface $exception) {
            $this->addError('testRecipients', __('campaigns.test_mail.failed', ['error' => $exception->getMessage()]));

            return;
        }

        $this->dispatch('close-modal', name: 'test-mail');
        Toast::success(trans_choice('campaigns.test_mail.sent', count($recipients), ['addresses' => implode(', ', $recipients)]));
    }

    /**
     * Whether the winner of a subject test can be picked: only a broadcast sends the email to everyone at once.
     */
    #[Computed]
    public function canPickSubjectWinner(): bool
    {
        return $this->campaign->type === CampaignType::Broadcast;
    }

    /**
     * The metrics the winner can be picked by: the opens only while they are tracked.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function subjectTestMetricOptions(): array
    {
        $metrics = $this->campaign->tracksOpensNow() ? SubjectTestMetric::cases() : [SubjectTestMetric::Clicks];

        return collect($metrics)->mapWithKeys(fn (SubjectTestMetric $metric): array => [$metric->value => $metric->label()])->all();
    }

    /**
     * Add an empty subject to test against the others.
     */
    public function addAlternativeSubject(): void
    {
        if (! $this->isEditable || count($this->alternativeSubjects) >= CampaignEmail::MAX_SUBJECT_VARIANTS - 1) {
            return;
        }

        $this->alternativeSubjects[] = '';

        if (! array_key_exists($this->subjectTestMetric, $this->subjectTestMetricOptions)) {
            $this->subjectTestMetric = array_key_first($this->subjectTestMetricOptions);
        }
    }

    public function removeAlternativeSubject(int $index): void
    {
        if (! $this->isEditable || ! array_key_exists($index, $this->alternativeSubjects)) {
            return;
        }

        array_splice($this->alternativeSubjects, $index, 1);
        $this->resetValidation();
    }

    /**
     * The templates of the library the email can start from, by name.
     *
     * @return Collection<int, EmailTemplate>
     */
    #[Computed]
    public function templates(): Collection
    {
        return EmailTemplate::query()->orderBy('name')->orderBy('id')->get();
    }

    /**
     * Put the content (and the layout) of a template of the library into the editor, in place of the current one. Its
     * subject too, if it has one. Nothing is saved until the email is.
     */
    public function loadTemplate(): void
    {
        $template = is_null($this->templateToLoad) ? null : EmailTemplate::query()->find($this->templateToLoad);

        if (! $this->isEditable || is_null($template)) {
            return;
        }

        $content = $template->contentForEmail();

        $this->subject = $content['subject'] ?? $this->subject;
        $this->format = $template->format->value;
        $this->body = $template->body;
        $this->blocks = $content['blocks'] ?? [];
        $this->emailLayoutId = $template->email_layout_id;
        $this->templateToLoad = null;
        $this->resetValidation();

        $this->dispatch('close-modal', name: 'load-template');
        Toast::success(__('content.templates.messages.loaded', ['name' => $template->name]));
    }

    public function openSaveTemplateDialog(): void
    {
        $this->authorize(Permission::CampaignsUpdate->value);

        $this->templateName = $this->subject;
        $this->resetValidation('templateName');

        $this->dispatch('open-modal', name: 'save-template');
    }

    /**
     * Save the email as it is in the editor (saved or not) as a new template of the library.
     */
    public function saveAsTemplate(): void
    {
        $this->authorize(Permission::CampaignsUpdate->value);

        $this->templateName = trim($this->templateName);

        [$rules, $attributes] = $this->contentRules();

        $this->validate(
            ['templateName' => ['required', 'string', 'max:255'], ...$rules],
            attributes: ['templateName' => __('content.templates.name'), ...$attributes],
        );

        $draft = $this->draftEmail();
        $draft->blocks = $this->blocks === [] ? null : $this->normalizedBlocks();

        EmailTemplate::makeFromEmail($draft, ['name' => $this->templateName, 'user_id' => auth()->id()])->save();

        unset($this->templates);
        $this->templateName = '';

        $this->dispatch('close-modal', name: 'save-template');
        Toast::success(__('content.templates.messages.saved_from_email'));
    }

    public function save(): void
    {
        $this->authorize(Permission::CampaignsUpdate->value);

        if (! $this->isEditable) {
            Toast::danger($this->lockReason);

            return;
        }

        $this->subject = trim($this->subject);
        $format = EmailFormat::tryFrom($this->format) ?? EmailFormat::Markdown;

        [$rules, $attributes] = $this->contentRules();
        $rules['subject'] = ['required', 'string', 'max:255'];
        $attributes['subject'] = __('campaigns.email.subject');

        $this->alternativeSubjects = array_values(array_map(fn (mixed $subject): string => trim((string) $subject), $this->alternativeSubjects));
        $picksSubjectWinner = $this->picksSubjectWinner && $this->alternativeSubjects !== [] && $this->canPickSubjectWinner;

        if ($this->alternativeSubjects !== []) {
            $rules['alternativeSubjects'] = ['array', 'max:'.(CampaignEmail::MAX_SUBJECT_VARIANTS - 1)];
            $rules['alternativeSubjects.*'] = ['required', 'string', 'max:255', 'distinct:ignore_case', 'different:subject'];
            $attributes['alternativeSubjects.*'] = __('campaigns.subject_test.variant_subject');
        }

        if ($picksSubjectWinner) {
            $rules['subjectTestPercentage'] = ['required', 'integer', 'min:'.CampaignEmail::MIN_SUBJECT_TEST_PERCENTAGE, 'max:'.CampaignEmail::MAX_SUBJECT_TEST_PERCENTAGE];
            $rules['subjectTestHours'] = ['required', 'integer', 'min:1', 'max:'.CampaignEmail::MAX_SUBJECT_TEST_HOURS];
            $rules['subjectTestMetric'] = ['required', Rule::in(array_keys($this->subjectTestMetricOptions))];
            $attributes['subjectTestPercentage'] = __('campaigns.subject_test.percentage');
            $attributes['subjectTestHours'] = __('campaigns.subject_test.hours');
            $attributes['subjectTestMetric'] = __('campaigns.subject_test.metric');
        }

        $this->validate($rules, attributes: $attributes);

        $this->email->update([
            'subject' => $this->subject,
            'alternative_subjects' => $this->alternativeSubjects === [] ? null : $this->alternativeSubjects,
            'subject_test_percentage' => $picksSubjectWinner ? (int) $this->subjectTestPercentage : null,
            'subject_test_hours' => $picksSubjectWinner ? (int) $this->subjectTestHours : null,
            'subject_test_metric' => $picksSubjectWinner ? SubjectTestMetric::from($this->subjectTestMetric) : null,
            'format' => $format,
            'body' => $this->body,
            'blocks' => $this->blocks === [] ? null : $this->normalizedBlocks(),
            'email_layout_id' => $this->emailLayoutId,
        ]);

        $this->fillFromEmail();

        Toast::success(__('campaigns.messages.email_updated'));
    }

    private function fillFromEmail(): void
    {
        $this->subject = $this->email->subject;
        $this->alternativeSubjects = array_values($this->email->alternative_subjects ?? []);
        $this->picksSubjectWinner = ! is_null($this->email->subject_test_percentage);
        $this->subjectTestPercentage = $this->email->subject_test_percentage ?? 20;
        $this->subjectTestHours = $this->email->subject_test_hours ?? 4;
        $this->subjectTestMetric = $this->email->subject_test_metric?->value ?? array_key_first($this->subjectTestMetricOptions);
        $this->format = $this->email->format->value;
        $this->body = $this->email->body;
        $this->blocks = $this->blocksWithIds($this->email->blocks);
        $this->emailLayoutId = $this->email->email_layout_id;

        unset($this->isDirty);
    }

    /**
     * An unsaved copy of the email with the editor's content, to render.
     */
    protected function draftEmail(): CampaignEmail
    {
        $draft = $this->email->replicate();
        $draft->setRelation('layout', $this->draftLayout());
        $draft->email_layout_id = $this->emailLayoutId;
        $draft->id = $this->email->id;
        $draft->subject = $this->subject;
        $draft->alternative_subjects = $this->alternativeSubjects;
        $draft->format = EmailFormat::tryFrom($this->format) ?? EmailFormat::Markdown;
        $draft->body = $this->body;
        $draft->blocks = $this->blocks;

        return $draft;
    }

};
?>

@php
    $textareaClasses = 'block w-full rounded-lg border border-neutral-200 bg-transparent px-4 py-3 text-sm text-neutral-900 placeholder:text-neutral-400 focus:border-accent focus:ring-1 focus:ring-accent focus:outline-hidden disabled:cursor-not-allowed disabled:opacity-60 dark:border-neutral-700 dark:text-neutral-100 dark:placeholder:text-neutral-600';
    $fieldClasses = 'block w-full rounded-lg border border-neutral-200 bg-transparent px-3 py-2 text-sm text-neutral-900 placeholder:text-neutral-400 focus:border-accent focus:ring-1 focus:ring-accent focus:outline-hidden disabled:cursor-not-allowed disabled:opacity-60 dark:border-neutral-700 dark:text-neutral-100 dark:placeholder:text-neutral-600';
    $labelClasses = 'mb-1 block text-xs font-medium text-neutral-600 dark:text-neutral-400';
    // The native arrow of a select sits against the border in some browsers (Safari, Chrome on macOS): it is hidden
    // and drawn as an icon instead, as in the x-select component.
    $selectClasses = $fieldClasses.' cursor-pointer appearance-none pe-9 dark:[color-scheme:dark]';
    $selectIconClasses = 'pointer-events-none absolute inset-y-0 end-3 my-auto size-4 text-neutral-400 dark:text-neutral-500';
    $currentFormat = \App\Enums\EmailFormat::tryFrom($format) ?? \App\Enums\EmailFormat::Markdown;
    $editable = $this->isEditable;
@endphp

<div class="flex flex-col gap-6">
    <div>
        <a href="{{ route('campaigns.show', $campaign) }}" wire:navigate class="inline-flex items-center gap-1.5 text-sm text-neutral-500 transition-colors hover:text-neutral-900 dark:text-neutral-400 dark:hover:text-neutral-100">
            <x-icon.arrow-left class="size-4" />
            {{ __('campaigns.stats.back') }}
        </a>

        <div class="mt-4 flex flex-wrap items-start justify-between gap-4">
            <div class="min-w-0">
                <p class="text-sm text-neutral-500 dark:text-neutral-400">{{ $campaign->name }}</p>
                <h1 class="truncate text-xl font-semibold text-neutral-900 dark:text-neutral-100">{{ __('campaigns.editor.heading') }}</h1>
            </div>

            @if ($editable || $this->canSendTestMail)
                <div class="flex items-center gap-3">
                    @if ($editable && $this->isDirty)
                        <span class="text-sm text-amber-600 dark:text-amber-400" data-test="unsaved-changes">{{ __('campaigns.editor.unsaved') }}</span>
                    @endif
                    @if ($this->canSendTestMail)
                        <x-dropdown align="end">
                            <x-slot:trigger class="justify-center border border-neutral-200 bg-transparent px-4 py-2 text-sm font-medium text-neutral-900 shadow-xs hover:bg-neutral-50 dark:border-neutral-700 dark:text-neutral-100 dark:hover:bg-neutral-800" data-test="template-menu">
                                <x-icon.document-text class="size-5" />
                                {{ __('content.templates.menu') }}
                                <x-icon.chevron-down class="size-4 text-neutral-500 dark:text-neutral-400" />
                            </x-slot:trigger>
                            @if ($editable)
                                <x-dropdown.item icon="arrow-down-tray" x-on:click="$dispatch('open-modal', 'load-template')">{{ __('content.templates.load') }}</x-dropdown.item>
                            @endif
                            <x-dropdown.item icon="document-duplicate" wire:click="openSaveTemplateDialog">{{ __('content.templates.save_as') }}</x-dropdown.item>
                        </x-dropdown>
                        <x-button icon="paper-airplane" x-on:click="$dispatch('open-modal', 'test-mail')" data-test="open-test-mail">
                            {{ __('campaigns.test_mail.button') }}
                        </x-button>
                    @endif
                    @if ($editable)
                        <x-button variant="primary" icon="check" wire:click="save" wire:loading.attr="disabled" wire:target="save">
                            {{ __('campaigns.email.save') }}
                        </x-button>
                    @endif
                </div>
            @endif
        </div>

        @if ($this->lockReason)
            <div class="mt-4 flex items-start gap-3 rounded-lg border border-neutral-200 bg-neutral-50 px-4 py-3 text-sm text-neutral-700 dark:border-neutral-800 dark:bg-neutral-900 dark:text-neutral-300" data-test="editor-locked">
                <x-icon.lock-closed class="mt-0.5 size-4 shrink-0" />
                <p>{{ $this->lockReason }}</p>
            </div>
        @endif
    </div>

    <div class="grid items-start gap-6 xl:grid-cols-2">
        {{-- Editor --}}
        <div class="flex min-w-0 flex-col gap-6">
            <x-card>
                <div class="flex flex-col gap-5">
                    <div class="space-y-2">
                        <x-input name="subject" wire:model.live.debounce.500ms="subject" :label="__('campaigns.email.subject')" :placeholder="__('campaigns.email.subject_placeholder')" :disabled="! $editable" required />
                        @error('subject')
                            <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                        @enderror
                    </div>

                    {{-- A/B test of the subject --}}
                    <div class="rounded-lg border border-neutral-200 p-4 dark:border-neutral-800" data-test="subject-test">
                        <div class="flex flex-wrap items-start justify-between gap-3">
                            <div>
                                <p class="text-sm font-medium text-neutral-900 dark:text-neutral-100">{{ __('campaigns.subject_test.heading') }}</p>
                                <p class="mt-1 text-xs text-neutral-500 dark:text-neutral-400">{{ __('campaigns.subject_test.description') }}</p>
                            </div>
                            @if ($editable && count($alternativeSubjects) < \App\Models\CampaignEmail::MAX_SUBJECT_VARIANTS - 1)
                                <x-button size="sm" icon="plus" wire:click="addAlternativeSubject" data-test="add-alternative-subject">
                                    {{ __('campaigns.subject_test.add') }}
                                </x-button>
                            @endif
                        </div>

                        @if ($alternativeSubjects !== [])
                            <div class="mt-4 flex flex-col gap-3">
                                @foreach ($alternativeSubjects as $index => $alternativeSubject)
                                    <div wire:key="alternative-subject-{{ $index }}">
                                        <div class="flex items-center gap-2">
                                            <span class="flex size-7 shrink-0 items-center justify-center rounded-full border border-accent/30 text-xs font-semibold text-accent-content">{{ \App\Models\CampaignEmail::variantLetter($index + 1) }}</span>
                                            <input
                                                type="text"
                                                id="alternative-subject-{{ $index }}"
                                                wire:model.live.debounce.500ms="alternativeSubjects.{{ $index }}"
                                                placeholder="{{ __('campaigns.subject_test.variant_placeholder') }}"
                                                aria-label="{{ __('campaigns.subject_test.variant_label', ['letter' => \App\Models\CampaignEmail::variantLetter($index + 1)]) }}"
                                                @disabled(! $editable)
                                                class="{{ $fieldClasses }}"
                                            />
                                            @if ($editable)
                                                <x-button size="sm" variant="ghost" icon="trash" wire:click="removeAlternativeSubject({{ $index }})" :aria-label="__('campaigns.subject_test.remove')" />
                                            @endif
                                        </div>
                                        @error('alternativeSubjects.'.$index)
                                            <p class="mt-1 ms-9 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                                        @enderror
                                    </div>
                                @endforeach
                            </div>

                            <div class="mt-4 border-t border-neutral-200 pt-4 dark:border-neutral-800">
                                @if ($this->canPickSubjectWinner)
                                    <x-checkbox id="picks-subject-winner" name="picksSubjectWinner" wire:model.live="picksSubjectWinner" :label="__('campaigns.subject_test.picks_winner')" :disabled="! $editable" />

                                    @if ($picksSubjectWinner)
                                        <div class="mt-4 grid gap-4 sm:grid-cols-3">
                                            <div>
                                                <label for="subject-test-percentage" class="{{ $labelClasses }}">{{ __('campaigns.subject_test.percentage') }}</label>
                                                <input type="number" id="subject-test-percentage" wire:model.live.debounce.500ms="subjectTestPercentage" min="{{ \App\Models\CampaignEmail::MIN_SUBJECT_TEST_PERCENTAGE }}" max="{{ \App\Models\CampaignEmail::MAX_SUBJECT_TEST_PERCENTAGE }}" @disabled(! $editable) class="{{ $fieldClasses }}" />
                                                @error('subjectTestPercentage')
                                                    <p class="mt-1 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                                                @enderror
                                            </div>
                                            <div>
                                                <label for="subject-test-hours" class="{{ $labelClasses }}">{{ __('campaigns.subject_test.hours') }}</label>
                                                <input type="number" id="subject-test-hours" wire:model.live.debounce.500ms="subjectTestHours" min="1" max="{{ \App\Models\CampaignEmail::MAX_SUBJECT_TEST_HOURS }}" @disabled(! $editable) class="{{ $fieldClasses }}" />
                                                @error('subjectTestHours')
                                                    <p class="mt-1 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                                                @enderror
                                            </div>
                                            <div>
                                                <label for="subject-test-metric" class="{{ $labelClasses }}">{{ __('campaigns.subject_test.metric') }}</label>
                                                <div class="relative">
                                                    <select id="subject-test-metric" wire:model.live="subjectTestMetric" @disabled(! $editable) class="{{ $selectClasses }}">
                                                        @foreach ($this->subjectTestMetricOptions as $metricValue => $metricLabel)
                                                            <option value="{{ $metricValue }}">{{ $metricLabel }}</option>
                                                        @endforeach
                                                    </select>
                                                    <x-icon.chevron-down class="{{ $selectIconClasses }}" />
                                                </div>
                                                @error('subjectTestMetric')
                                                    <p class="mt-1 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                                                @enderror
                                            </div>
                                        </div>
                                        <p class="mt-3 text-xs text-neutral-500 dark:text-neutral-400" data-test="subject-test-summary">
                                            {{ __('campaigns.subject_test.winner_help', ['percentage' => (int) $subjectTestPercentage, 'hours' => (int) $subjectTestHours]) }}
                                        </p>
                                    @else
                                        <p class="mt-2 text-xs text-neutral-500 dark:text-neutral-400">{{ __('campaigns.subject_test.split_help') }}</p>
                                    @endif
                                @else
                                    <p class="text-xs text-neutral-500 dark:text-neutral-400">{{ __('campaigns.subject_test.drip_help') }}</p>
                                @endif
                            </div>
                        @endif
                    </div>

                    <x-email-editor.format-picker :format="$currentFormat" :editable="$editable" />

                    <x-email-editor.layout-picker :layouts="$this->layouts" :format="$currentFormat" :editable="$editable" />
                </div>
            </x-card>

            <x-email-editor.content
                :format="$currentFormat"
                :blocks="$blocks"
                :editable="$editable"
                :reusable-blocks="$this->reusableBlocks"
                :new-block-prefix="$this::NEW_BLOCK_PREFIX"
                :reusable-block-prefix="$this::REUSABLE_BLOCK_PREFIX"
                :block-segments="$blocks === [] ? collect() : $this->blockSegments"
            />

            @if ($this->unknownMergeTags !== [])
                <div class="flex items-start gap-3 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-300" data-test="unknown-merge-tags">
                    <x-icon.exclamation-triangle class="mt-0.5 size-4 shrink-0" />
                    <p>{{ __('campaigns.merge_tags.unknown', ['tags' => collect($this->unknownMergeTags)->map(fn (string $key): string => \App\Mail\MergeTags::tag($key))->implode(', ')]) }}</p>
                </div>
            @endif

            <x-card icon="user" :heading="__('campaigns.merge_tags.heading')" :description="__('campaigns.merge_tags.description')" data-test="merge-tags">
                <div class="flex flex-col gap-4 text-sm">
                    <ul class="flex flex-wrap gap-2">
                        @foreach ([...\App\Mail\MergeTags::BUILT_IN_TAGS, ...$this->attributeKeys] as $tagKey)
                            @php($tag = \App\Mail\MergeTags::tag($tagKey))
                            <li wire:key="merge-tag-{{ $tagKey }}" x-data="{ copied: false, tag: @js($tag) }">
                                <button
                                    type="button"
                                    x-on:click="navigator.clipboard.writeText(tag).then(() => { copied = true; setTimeout(() => copied = false, 1500) })"
                                    class="inline-flex cursor-pointer items-center gap-1.5 rounded-md border border-neutral-200 px-2 py-1 font-mono text-xs text-neutral-700 transition-colors hover:bg-neutral-100 dark:border-neutral-700 dark:text-neutral-300 dark:hover:bg-white/5"
                                    title="{{ in_array($tagKey, \App\Mail\MergeTags::BUILT_IN_TAGS, true) ? __('campaigns.merge_tags.built_in.'.$tagKey) : __('campaigns.merge_tags.attribute') }}"
                                    data-test="merge-tag"
                                >
                                    <span x-show="! copied">{{ $tag }}</span>
                                    <span x-show="copied" x-cloak>{{ __('campaigns.merge_tags.copied') }}</span>
                                </button>
                            </li>
                        @endforeach
                    </ul>

                    <p class="text-xs text-neutral-500 dark:text-neutral-400">{{ __('campaigns.merge_tags.fallback_help') }}</p>
                </div>
            </x-card>
        </div>

        {{-- Preview --}}
        <div class="min-w-0 xl:sticky xl:top-6" x-data="{ mobile: false }">
            <x-card icon="eye" :heading="__('campaigns.editor.preview')" flush>
                <x-slot:actions>
                    <div class="flex items-center gap-1">
                        <x-button size="sm" variant="ghost" icon="computer-desktop" x-on:click="mobile = false" x-bind:class="! mobile && 'bg-neutral-100 dark:bg-neutral-800'" :aria-label="__('campaigns.editor.desktop')" :title="__('campaigns.editor.desktop')" />
                        <x-button size="sm" variant="ghost" icon="device-phone-mobile" x-on:click="mobile = true" x-bind:class="mobile && 'bg-neutral-100 dark:bg-neutral-800'" :aria-label="__('campaigns.editor.mobile')" :title="__('campaigns.editor.mobile')" />
                    </div>
                </x-slot:actions>

                <div class="flex flex-col gap-3 border-b border-neutral-200 px-5 py-3 text-sm sm:flex-row sm:items-center sm:justify-between dark:border-neutral-800">
                    <div class="min-w-0">
                        <span class="text-neutral-500 dark:text-neutral-400">{{ __('campaigns.email.subject') }}:</span>
                        <span class="font-medium text-neutral-900 dark:text-neutral-100" data-test="preview-subject">{{ $subject !== '' ? $this->previewSubject : '–' }}</span>
                    </div>

                    @if ($this->previewSubscribers->isNotEmpty())
                        <div class="relative shrink-0">
                            <select
                                wire:model.live="previewSubscriberId"
                                aria-label="{{ __('campaigns.merge_tags.preview_as') }}"
                                class="{{ $selectClasses }} max-w-64 py-1.5 text-xs"
                                data-test="preview-subscriber"
                            >
                                <option value="">{{ __('campaigns.merge_tags.sample_data') }}</option>
                                @foreach ($this->previewSubscribers as $previewOption)
                                    <option value="{{ $previewOption->id }}" wire:key="preview-subscriber-{{ $previewOption->id }}">{{ $previewOption->fullName() ? $previewOption->fullName().' – '.$previewOption->email : $previewOption->email }}</option>
                                @endforeach
                            </select>
                            <x-icon.chevron-down class="{{ $selectIconClasses }}" />
                        </div>
                    @endif
                </div>

                <div class="flex justify-center bg-neutral-100 p-4 dark:bg-neutral-950">
                    <iframe
                        title="{{ __('campaigns.editor.preview') }}"
                        sandbox=""
                        srcdoc="{{ $this->previewDocument }}"
                        class="h-[70vh] w-full rounded-md bg-white shadow-sm transition-[max-width]"
                        x-bind:style="mobile ? 'max-width: 375px' : 'max-width: 100%'"
                    ></iframe>
                </div>

                @if ($currentFormat === \App\Enums\EmailFormat::Text)
                    <p class="px-5 py-3 text-xs text-neutral-500 dark:text-neutral-400">{{ __('campaigns.editor.text_tracking_note') }}</p>
                @endif
            </x-card>
        </div>
    </div>

    @if ($this->canSendTestMail)
        <x-modal name="test-mail" :heading="__('campaigns.test_mail.heading')">
            <form wire:submit="sendTestMail" class="flex flex-col gap-4 pt-2">
                <p class="text-sm text-neutral-600 dark:text-neutral-400">{{ __('campaigns.test_mail.description') }}</p>

                <div class="space-y-2">
                    <x-input
                        id="test-recipients"
                        name="testRecipients"
                        wire:model="testRecipients"
                        :label="__('campaigns.test_mail.recipients')"
                        :placeholder="__('campaigns.test_mail.recipients_placeholder')"
                    />
                    <p class="text-xs text-neutral-500 dark:text-neutral-400">{{ __('campaigns.test_mail.recipients_help', ['max' => $this::TEST_MAIL_MAX_RECIPIENTS]) }}</p>
                    @error('testRecipients')
                        <p class="text-sm break-words text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </div>

                <div class="flex justify-end gap-3">
                    <x-button variant="ghost" x-on:click="close()">{{ __('campaigns.test_mail.cancel') }}</x-button>
                    <x-button type="submit" variant="primary" icon="paper-airplane" wire:loading.attr="disabled" wire:target="sendTestMail">
                        <span wire:loading.remove wire:target="sendTestMail">{{ __('campaigns.test_mail.send') }}</span>
                        <span wire:loading wire:target="sendTestMail">{{ __('campaigns.test_mail.sending') }}</span>
                    </x-button>
                </div>
            </form>
        </x-modal>
    @endif

    <x-email-editor.modals :editable="$editable" :library-images="$this->libraryImages" :library-search="$librarySearch" />

    @if ($editable)
        <x-modal name="load-template" :heading="__('content.templates.load_heading')">
            <form id="load-template-form" wire:submit="loadTemplate" class="flex flex-col gap-4 pt-2">
                <p class="text-sm text-neutral-600 dark:text-neutral-400">{{ __('content.templates.load_description') }}</p>
                @if ($this->templates->isEmpty())
                    <p class="text-sm text-neutral-500 dark:text-neutral-400">{{ __('content.templates.none_yet') }}</p>
                @else
                    <x-select id="template-to-load" name="templateToLoad" wire:model="templateToLoad" :label="__('content.templates.template')" :placeholder="__('content.templates.pick')" :options="$this->templates->pluck('name', 'id')->all()" />
                @endif
            </form>

            <x-slot:footer>
                <x-button :href="route('email-templates.index')" variant="ghost" icon="document-text" wire:navigate>{{ __('content.templates.library') }}</x-button>
                <x-button x-on:click="close()">{{ __('Cancel') }}</x-button>
                @if ($this->templates->isNotEmpty())
                    <x-button type="submit" form="load-template-form" variant="primary">{{ __('content.templates.load_confirm') }}</x-button>
                @endif
            </x-slot:footer>
        </x-modal>
    @endif

    @if ($this->canSendTestMail)
        <x-modal name="save-template" :heading="__('content.templates.save_heading')">
            <form id="save-template-form" wire:submit="saveAsTemplate" class="flex flex-col gap-4 pt-2">
                <p class="text-sm text-neutral-600 dark:text-neutral-400">{{ __('content.templates.save_description') }}</p>
                <div class="space-y-2">
                    <x-input id="template-name" name="templateName" wire:model="templateName" :label="__('content.templates.name')" required />
                    @error('templateName')
                        <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                    @error('body')
                        <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                    @error('blocks')
                        <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </div>
            </form>

            <x-slot:footer>
                <x-button x-on:click="close()">{{ __('Cancel') }}</x-button>
                <x-button type="submit" form="save-template-form" variant="primary" wire:loading.attr="disabled" wire:target="saveAsTemplate">{{ __('content.templates.save') }}</x-button>
            </x-slot:footer>
        </x-modal>
    @endif
</div>
