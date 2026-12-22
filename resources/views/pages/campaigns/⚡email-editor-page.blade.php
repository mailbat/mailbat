<?php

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
    use WithFileUploads;

    /**
     * The prefix of the palette items: dropping one into the canvas adds a block of its kind.
     */
    public const string NEW_BLOCK_PREFIX = 'new:';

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

    public string $format = EmailFormat::Markdown->value;

    /**
     * The written content (Markdown, HTML or plain text). Kept while the blocks are edited, and the other way round.
     */
    public string $body = '';

    /**
     * The blocks of the drag and drop editor, each with an id of its own besides its type and settings.
     *
     * @var list<array<string, mixed>>
     */
    public array $blocks = [];

    /**
     * The images being uploaded, keyed by the id of their image block. Stored and cleared as soon as they arrive.
     *
     * @var array<string, TemporaryUploadedFile|null>
     */
    public array $imageUploads = [];

    /**
     * The id of the image block the image library is open for.
     */
    public ?string $pickingImageFor = null;

    public string $librarySearch = '';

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
            || $this->blocks !== $this->storedBlocks();
    }

    /**
     * The email as it would be sent now, rendered without tracking: HTML for the preview frame.
     */
    #[Computed]
    public function previewDocument(): string
    {
        $draft = $this->draftEmail();

        try {
            $rendered = CampaignMail::preview($draft, $this->previewSubscriber)->render();
        } catch (Throwable $exception) {
            report($exception);

            return '<p style="font-family: sans-serif; color: #b91c1c;">'.e(__('campaigns.editor.preview_failed')).'</p>';
        }

        if ($draft->format === EmailFormat::Text) {
            return '<pre style="margin: 0; padding: 24px; white-space: pre-wrap; font: 14px/1.6 ui-monospace, Menlo, monospace; color: #18181b;">'.e($rendered).'</pre>';
        }

        return $rendered;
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

    public function setFormat(string $format): void
    {
        if (! $this->isEditable || is_null($newFormat = EmailFormat::tryFrom($format))) {
            return;
        }

        $oldFormat = EmailFormat::from($this->format);

        // Start the new editor from what was written in the old one, if the new one is still empty.
        if ($newFormat === EmailFormat::Blocks && $this->blocks === [] && in_array($oldFormat, [EmailFormat::Markdown, EmailFormat::Text], true) && trim($this->body) !== '') {
            $this->blocks = [$this->newBlock(EmailBlockType::Text, ['text' => trim($this->body)])];
        } elseif ($newFormat === EmailFormat::Html && trim($this->body) === '' && $oldFormat === EmailFormat::Blocks && $this->blocks !== []) {
            $this->body = (new EmailContent($this->draftEmail()))->html();
        }

        $this->format = $newFormat->value;
        $this->resetValidation();
    }

    /**
     * Add a block of the given kind, at the given zero-based place or at the end.
     */
    public function addBlock(string $type, ?int $position = null): void
    {
        $blockType = EmailBlockType::tryFrom($type);

        if (! $this->isEditable || is_null($blockType)) {
            return;
        }

        $position = is_null($position) ? count($this->blocks) : max(0, min($position, count($this->blocks)));

        array_splice($this->blocks, $position, 0, [$this->newBlock($blockType)]);
    }

    /**
     * Handle a drop in the canvas (wire:sort): a palette item adds a new block there, a block is moved there.
     */
    public function sortBlock(string $id, int $position): void
    {
        if (str_starts_with($id, self::NEW_BLOCK_PREFIX)) {
            $this->addBlock(Str::after($id, self::NEW_BLOCK_PREFIX), $position);

            return;
        }

        $index = $this->blockIndex($id);

        if (! $this->isEditable || is_null($index)) {
            return;
        }

        $block = $this->blocks[$index];
        array_splice($this->blocks, $index, 1);
        array_splice($this->blocks, max(0, min($position, count($this->blocks))), 0, [$block]);
    }

    /**
     * An image arrived for an image block: it is stored on the public disk and the block shows it.
     */
    public function updatedImageUploads(mixed $file, string $blockId): void
    {
        $this->authorize(Permission::CampaignsUpdate->value);

        $index = $this->blockIndex($blockId);

        if (! $this->isEditable || is_null($index) || ($this->blocks[$index]['type'] ?? null) !== EmailBlockType::Image->value) {
            unset($this->imageUploads[$blockId]);

            return;
        }

        $this->validate([
            "imageUploads.$blockId" => EmailImage::uploadRules(),
        ], attributes: [
            "imageUploads.$blockId" => __('campaigns.blocks.fields.image'),
        ]);

        $this->useImage($index, EmailImage::storeUpload($this->imageUploads[$blockId], auth()->user()));

        unset($this->imageUploads[$blockId], $this->libraryImages);
    }

    /**
     * The images of the library the picker shows, newest first.
     *
     * @return Collection<int, EmailImage>
     */
    #[Computed]
    public function libraryImages(): Collection
    {
        return EmailImage::query()->search($this->librarySearch)->latest()->latest('id')->limit(48)->get();
    }

    /**
     * Open the image library to pick an image for an image block.
     */
    public function openImageLibrary(string $blockId): void
    {
        $index = $this->blockIndex($blockId);

        if (! $this->isEditable || is_null($index) || ($this->blocks[$index]['type'] ?? null) !== EmailBlockType::Image->value) {
            return;
        }

        $this->pickingImageFor = $blockId;
        $this->librarySearch = '';
        unset($this->libraryImages);

        $this->dispatch('open-modal', name: 'image-library');
    }

    /**
     * Put the chosen image of the library into the block the library was opened for.
     */
    public function pickImage(int $imageId): void
    {
        $index = is_null($this->pickingImageFor) ? null : $this->blockIndex($this->pickingImageFor);

        if (! $this->isEditable || is_null($index) || ($this->blocks[$index]['type'] ?? null) !== EmailBlockType::Image->value) {
            return;
        }

        $this->useImage($index, EmailImage::findOrFail($imageId));
        $this->pickingImageFor = null;

        $this->dispatch('close-modal', name: 'image-library');
    }

    /**
     * Show an image of the library in a block; its name describes it until a real description is written.
     */
    private function useImage(int $index, EmailImage $image): void
    {
        $this->blocks[$index]['src'] = $image->url();

        if (blank($this->blocks[$index]['alt'] ?? null)) {
            $this->blocks[$index]['alt'] = $image->name;
        }
    }

    /**
     * A drop in the palette changes nothing; the render puts its items back.
     */
    public function dropInPalette(): void {}

    /**
     * Move a block one place up (-1) or down (1), for those who do not drag.
     */
    public function moveBlock(string $id, int $direction): void
    {
        $index = $this->blockIndex($id);

        if (! is_null($index)) {
            $this->sortBlock($id, $index + ($direction < 0 ? -1 : 1));
        }
    }

    public function duplicateBlock(string $id): void
    {
        $index = $this->blockIndex($id);

        if (! $this->isEditable || is_null($index)) {
            return;
        }

        array_splice($this->blocks, $index + 1, 0, [[...$this->blocks[$index], 'id' => $this->newBlockId()]]);
    }

    public function removeBlock(string $id): void
    {
        $index = $this->blockIndex($id);

        if (! $this->isEditable || is_null($index)) {
            return;
        }

        array_splice($this->blocks, $index, 1);
        $this->resetValidation();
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

        $rules = [
            'subject' => ['required', 'string', 'max:255'],
            'format' => ['required', Rule::enum(EmailFormat::class)],
        ];
        $attributes = [
            'subject' => __('campaigns.email.subject'),
            'body' => __('campaigns.email.body'),
            'blocks' => __('campaigns.editor.blocks'),
        ];

        if ($format->isWritten()) {
            $rules['body'] = ['required', 'string', 'max:200000'];
        } else {
            $rules['blocks'] = ['required', 'array', 'max:100'];

            foreach ($this->blocks as $index => $block) {
                $rules["blocks.$index.type"] = ['required', Rule::enum(EmailBlockType::class)];

                foreach (EmailBlockType::tryFrom((string) ($block['type'] ?? ''))?->rules() ?? [] as $setting => $settingRules) {
                    $rules["blocks.$index.$setting"] = $settingRules;
                    $attributes["blocks.$index.$setting"] = __('campaigns.blocks.fields.'.$setting);
                }
            }
        }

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
        $this->blocks = $this->storedBlocks();

        unset($this->isDirty);
    }

    /**
     * The saved blocks, each with an id for the editor.
     *
     * @return list<array<string, mixed>>
     */
    private function storedBlocks(): array
    {
        return array_values(array_map(
            fn (array $block, int $index): array => ['id' => $block['id'] ?? 'b'.$index, ...$block],
            $this->email->blocks ?? [],
            array_keys($this->email->blocks ?? []),
        ));
    }

    /**
     * The blocks as validation let them through, with only their own settings, numbers as numbers and text trimmed.
     *
     * @return list<array<string, mixed>>
     */
    private function normalizedBlocks(): array
    {
        return array_map(function (array $block): array {
            $type = EmailBlockType::from($block['type']);
            $block = array_intersect_key($block, array_flip(['id', 'type', ...array_keys($type->defaults())]));

            foreach (['level', 'height'] as $number) {
                if (array_key_exists($number, $block)) {
                    $block[$number] = (int) $block[$number];
                }
            }

            return array_map(fn (mixed $value): mixed => is_string($value) ? trim($value) : $value, $block);
        }, $this->blocks);
    }

    /**
     * An unsaved copy of the email with the editor's content, to render.
     */
    private function draftEmail(): CampaignEmail
    {
        $draft = $this->email->replicate();
        $draft->id = $this->email->id;
        $draft->subject = $this->subject;
        $draft->alternative_subjects = $this->alternativeSubjects;
        $draft->format = EmailFormat::tryFrom($this->format) ?? EmailFormat::Markdown;
        $draft->body = $this->body;
        $draft->blocks = $this->blocks;

        return $draft;
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    private function newBlock(EmailBlockType $type, array $settings = []): array
    {
        return ['id' => $this->newBlockId(), 'type' => $type->value, ...$type->defaults(), ...$settings];
    }

    private function newBlockId(): string
    {
        return 'b'.Str::lower(Str::random(10));
    }

    private function blockIndex(string $id): ?int
    {
        foreach ($this->blocks as $index => $block) {
            if (($block['id'] ?? null) === $id) {
                return $index;
            }
        }

        return null;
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

                    <div>
                        <p class="mb-2 block text-sm font-medium text-neutral-900 dark:text-neutral-100">{{ __('campaigns.editor.format') }}</p>
                        <div class="flex flex-wrap gap-2" role="radiogroup" aria-label="{{ __('campaigns.editor.format') }}">
                            @foreach (\App\Enums\EmailFormat::cases() as $formatOption)
                                <button
                                    type="button"
                                    role="radio"
                                    aria-checked="{{ $currentFormat === $formatOption ? 'true' : 'false' }}"
                                    wire:key="format-{{ $formatOption->value }}"
                                    wire:click="setFormat('{{ $formatOption->value }}')"
                                    @disabled(! $editable)
                                    @class([
                                        'flex-auto cursor-pointer rounded-lg border px-3 py-2 text-center text-sm font-medium whitespace-nowrap transition-colors disabled:cursor-not-allowed',
                                        'border-accent bg-accent/10 text-accent-content' => $currentFormat === $formatOption,
                                        'border-neutral-200 text-neutral-700 hover:bg-neutral-50 disabled:opacity-60 dark:border-neutral-700 dark:text-neutral-300 dark:hover:bg-neutral-800' => $currentFormat !== $formatOption,
                                    ])
                                >
                                    {{ $formatOption->label() }}
                                </button>
                            @endforeach
                        </div>
                        <p class="mt-2 text-xs text-neutral-500 dark:text-neutral-400">{{ $currentFormat->description() }}</p>
                    </div>
                </div>
            </x-card>

            @if ($currentFormat->isWritten())
                <x-card>
                    <label for="body" class="mb-2 block text-sm font-medium text-neutral-900 dark:text-neutral-100">{{ __('campaigns.email.body') }}</label>
                    <textarea
                        id="body"
                        name="body"
                        rows="22"
                        spellcheck="{{ $currentFormat === \App\Enums\EmailFormat::Html ? 'false' : 'true' }}"
                        wire:model.live.debounce.600ms="body"
                        placeholder="{{ __('campaigns.editor.placeholders.'.$currentFormat->value) }}"
                        @disabled(! $editable)
                        @class([$textareaClasses, 'font-mono' => $currentFormat !== \App\Enums\EmailFormat::Text])
                    ></textarea>
                    @error('body')
                        <p class="mt-2 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </x-card>
            @else
                {{-- Palette: drag an item into the canvas, or click it to add it at the end --}}
                @if ($editable)
                    <x-card :heading="__('campaigns.blocks.palette')" :description="__('campaigns.blocks.palette_help')">
                        <div class="flex flex-wrap gap-2" wire:sort="dropInPalette" wire:sort:group="email-blocks" data-test="block-palette">
                            @foreach (\App\Enums\EmailBlockType::cases() as $blockType)
                                <div wire:key="palette-{{ $blockType->value }}" wire:sort:item="{{ $this::NEW_BLOCK_PREFIX.$blockType->value }}">
                                    <button
                                        type="button"
                                        wire:sort:handle
                                        wire:click="addBlock('{{ $blockType->value }}')"
                                        class="inline-flex cursor-grab items-center gap-2 rounded-lg border border-dashed border-neutral-300 px-3 py-2 text-sm text-neutral-700 transition-colors hover:border-accent hover:bg-accent/5 hover:text-accent-content active:cursor-grabbing dark:border-neutral-700 dark:text-neutral-300"
                                    >
                                        <x-icon :name="$blockType->icon()" class="size-4" />
                                        {{ $blockType->label() }}
                                    </button>
                                </div>
                            @endforeach
                        </div>
                    </x-card>
                @endif

                {{-- Canvas --}}
                <div
                    class="flex min-h-40 flex-col gap-3 rounded-xl border-2 border-dashed border-neutral-200 p-3 dark:border-neutral-800"
                    @if ($editable) wire:sort="sortBlock" wire:sort:group="email-blocks" @endif
                    data-test="block-canvas"
                >
                    @forelse ($blocks as $index => $block)
                        @php
                            $blockType = \App\Enums\EmailBlockType::tryFrom($block['type'] ?? '') ?? \App\Enums\EmailBlockType::Text;
                            $field = "blocks.$index";
                        @endphp
                        <div wire:key="block-{{ $block['id'] }}" wire:sort:item="{{ $block['id'] }}" class="rounded-lg border border-neutral-200 bg-white shadow-xs dark:border-neutral-800 dark:bg-neutral-900">
                            <div class="flex items-center gap-2 border-b border-neutral-100 px-3 py-2 dark:border-neutral-800">
                                @if ($editable)
                                    <span wire:sort:handle class="cursor-grab p-1 text-neutral-400 active:cursor-grabbing" title="{{ __('campaigns.blocks.drag') }}">
                                        <x-icon.bars-2 class="size-4" />
                                    </span>
                                @endif
                                <x-icon :name="$blockType->icon()" class="size-4 text-neutral-500" />
                                <span class="flex-1 text-sm font-medium text-neutral-900 dark:text-neutral-100">{{ $blockType->label() }}</span>

                                @if ($editable)
                                    <div class="flex items-center gap-0.5" wire:sort:ignore>
                                        <x-button size="sm" variant="ghost" icon="chevron-up" wire:click="moveBlock('{{ $block['id'] }}', -1)" :disabled="$loop->first" :aria-label="__('campaigns.timeline.move_up')" :title="__('campaigns.timeline.move_up')" />
                                        <x-button size="sm" variant="ghost" icon="chevron-down" wire:click="moveBlock('{{ $block['id'] }}', 1)" :disabled="$loop->last" :aria-label="__('campaigns.timeline.move_down')" :title="__('campaigns.timeline.move_down')" />
                                        <x-button size="sm" variant="ghost" icon="document-duplicate" wire:click="duplicateBlock('{{ $block['id'] }}')" :aria-label="__('campaigns.blocks.duplicate')" :title="__('campaigns.blocks.duplicate')" />
                                        <x-button size="sm" variant="ghost" icon="trash" class="text-red-600! hover:bg-red-50! dark:text-red-400! dark:hover:bg-red-500/10!" wire:click="removeBlock('{{ $block['id'] }}')" :aria-label="__('campaigns.blocks.remove')" :title="__('campaigns.blocks.remove')" />
                                    </div>
                                @endif
                            </div>

                            @if ($blockType !== \App\Enums\EmailBlockType::Divider)
                                <div class="grid gap-3 p-3 sm:grid-cols-6" wire:sort:ignore>
                                    @switch ($blockType)
                                        @case (\App\Enums\EmailBlockType::Heading)
                                            <div class="sm:col-span-6">
                                                <label for="{{ $field }}.text" class="{{ $labelClasses }}">{{ __('campaigns.blocks.fields.text') }}</label>
                                                <input id="{{ $field }}.text" type="text" wire:model.live.debounce.500ms="{{ $field }}.text" class="{{ $fieldClasses }}" @disabled(! $editable)>
                                            </div>
                                            <div class="sm:col-span-3">
                                                <label for="{{ $field }}.level" class="{{ $labelClasses }}">{{ __('campaigns.blocks.fields.level') }}</label>
                                                <div class="relative">
                                                    <select id="{{ $field }}.level" wire:model.live="{{ $field }}.level" class="{{ $selectClasses }}" @disabled(! $editable)>
                                                        <option value="1">{{ __('campaigns.blocks.levels.1') }}</option>
                                                        <option value="2">{{ __('campaigns.blocks.levels.2') }}</option>
                                                    </select>
                                                    <x-icon.chevron-down class="{{ $selectIconClasses }}" />
                                                </div>
                                            </div>
                                            @break
                                        @case (\App\Enums\EmailBlockType::Text)
                                            <div class="sm:col-span-6">
                                                <label for="{{ $field }}.text" class="{{ $labelClasses }}">{{ __('campaigns.blocks.fields.text') }}</label>
                                                <textarea id="{{ $field }}.text" rows="4" wire:model.live.debounce.600ms="{{ $field }}.text" class="{{ $fieldClasses }}" @disabled(! $editable)></textarea>
                                                <p class="mt-1 text-xs text-neutral-500 dark:text-neutral-400">{{ __('campaigns.blocks.text_help') }}</p>
                                            </div>
                                            @break
                                        @case (\App\Enums\EmailBlockType::Button)
                                            <div class="sm:col-span-3">
                                                <label for="{{ $field }}.label" class="{{ $labelClasses }}">{{ __('campaigns.blocks.fields.label') }}</label>
                                                <input id="{{ $field }}.label" type="text" wire:model.live.debounce.500ms="{{ $field }}.label" class="{{ $fieldClasses }}" @disabled(! $editable)>
                                            </div>
                                            <div class="sm:col-span-3">
                                                <label for="{{ $field }}.url" class="{{ $labelClasses }}">{{ __('campaigns.blocks.fields.url') }}</label>
                                                <input id="{{ $field }}.url" type="url" wire:model.live.debounce.500ms="{{ $field }}.url" class="{{ $fieldClasses }}" placeholder="https://" @disabled(! $editable)>
                                            </div>
                                            @break
                                        @case (\App\Enums\EmailBlockType::Image)
                                            @php
                                                $upload = 'imageUploads.'.$block['id'];
                                                $accept = implode(',', array_map(fn (string $type): string => '.'.$type, \App\Models\EmailImage::TYPES));
                                            @endphp
                                            <div class="sm:col-span-6">
                                                <p class="{{ $labelClasses }}">{{ __('campaigns.blocks.fields.image') }}</p>
                                                <div
                                                    @if ($editable)
                                                        x-data="{ dragging: false, uploading: false, progress: 0 }"
                                                        x-on:dragover.prevent="dragging = $event.dataTransfer.types.includes('Files')"
                                                        x-on:dragleave="dragging = false"
                                                        x-on:drop.prevent="
                                                            dragging = false;
                                                            if ($event.dataTransfer.files.length) {
                                                                uploading = true;
                                                                progress = 0;
                                                                $wire.$upload('{{ $upload }}', $event.dataTransfer.files[0], () => uploading = false, () => uploading = false, (event) => progress = event.detail.progress);
                                                            }
                                                        "
                                                        x-on:livewire-upload-start="uploading = true; progress = 0"
                                                        x-on:livewire-upload-finish="uploading = false"
                                                        x-on:livewire-upload-error="uploading = false"
                                                        x-on:livewire-upload-cancel="uploading = false"
                                                        x-on:livewire-upload-progress="progress = $event.detail.progress"
                                                        x-bind:class="dragging && 'border-accent! bg-accent/5'"
                                                    @endif
                                                    class="flex flex-col items-center gap-3 rounded-lg border-2 border-dashed border-neutral-200 px-4 py-5 text-center transition-colors dark:border-neutral-700"
                                                    data-test="image-dropzone"
                                                >
                                                    @if ($editable)
                                                        <input type="file" x-ref="file" wire:model="{{ $upload }}" accept="{{ $accept }}" class="hidden">
                                                    @endif
                                                    @if (filled($block['src'] ?? null))
                                                        <img src="{{ $block['src'] }}" alt="{{ $block['alt'] ?? '' }}" class="max-h-40 max-w-full rounded-md object-contain">
                                                    @else
                                                        <x-icon.photo class="size-8 text-neutral-300 dark:text-neutral-600" />
                                                    @endif

                                                    @if ($editable)
                                                        <div x-show="uploading" x-cloak class="flex items-center gap-2 text-sm text-accent-content">
                                                            <x-icon.arrow-up-tray class="size-4 animate-pulse" />
                                                            {{ __('campaigns.blocks.uploading') }}
                                                            <span class="tabular-nums" x-text="progress + '%'"></span>
                                                        </div>

                                                        <div x-show="! uploading" class="flex flex-col items-center gap-1">
                                                            <div class="flex flex-wrap justify-center gap-2">
                                                                <x-button size="sm" icon="arrow-up-tray" type="button" x-on:click="$refs.file.click()">
                                                                    {{ filled($block['src'] ?? null) ? __('campaigns.blocks.replace_image') : __('campaigns.blocks.upload_image') }}
                                                                </x-button>
                                                                <x-button size="sm" icon="photo" type="button" wire:click="openImageLibrary('{{ $block['id'] }}')">
                                                                    {{ __('campaigns.blocks.pick_image') }}
                                                                </x-button>
                                                            </div>
                                                            <p class="text-xs text-neutral-500 dark:text-neutral-400">{{ __('campaigns.blocks.upload_help', ['types' => 'JPG, PNG, GIF, WebP', 'size' => \App\Models\EmailImage::MAX_KILOBYTES / 1024]) }}</p>
                                                        </div>
                                                    @endif
                                                </div>
                                                @error($upload)
                                                    <p class="mt-1 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                                                @enderror
                                            </div>
                                            <div class="sm:col-span-6">
                                                <label for="{{ $field }}.src" class="{{ $labelClasses }}">{{ __('campaigns.blocks.fields.src_or') }}</label>
                                                <input id="{{ $field }}.src" type="url" wire:model.live.debounce.500ms="{{ $field }}.src" class="{{ $fieldClasses }}" placeholder="https://" @disabled(! $editable)>
                                            </div>
                                            <div class="sm:col-span-3">
                                                <label for="{{ $field }}.alt" class="{{ $labelClasses }}">{{ __('campaigns.blocks.fields.alt') }}</label>
                                                <input id="{{ $field }}.alt" type="text" wire:model.live.debounce.500ms="{{ $field }}.alt" class="{{ $fieldClasses }}" @disabled(! $editable)>
                                            </div>
                                            <div class="sm:col-span-3">
                                                <label for="{{ $field }}.url" class="{{ $labelClasses }}">{{ __('campaigns.blocks.fields.image_url') }}</label>
                                                <input id="{{ $field }}.url" type="url" wire:model.live.debounce.500ms="{{ $field }}.url" class="{{ $fieldClasses }}" placeholder="https://" @disabled(! $editable)>
                                            </div>
                                            @break
                                        @case (\App\Enums\EmailBlockType::Spacer)
                                            <div class="sm:col-span-3">
                                                <label for="{{ $field }}.height" class="{{ $labelClasses }}">{{ __('campaigns.blocks.fields.height') }}</label>
                                                <input id="{{ $field }}.height" type="number" min="8" max="120" step="4" wire:model.live.debounce.500ms="{{ $field }}.height" class="{{ $fieldClasses }}" @disabled(! $editable)>
                                            </div>
                                            @break
                                    @endswitch

                                    @if (array_key_exists('align', $block))
                                        <div class="sm:col-span-3">
                                            <label for="{{ $field }}.align" class="{{ $labelClasses }}">{{ __('campaigns.blocks.fields.align') }}</label>
                                            <div class="relative">
                                                <select id="{{ $field }}.align" wire:model.live="{{ $field }}.align" class="{{ $selectClasses }}" @disabled(! $editable)>
                                                    @foreach (\App\Enums\EmailBlockType::ALIGNMENTS as $alignment)
                                                        <option value="{{ $alignment }}">{{ __('campaigns.blocks.alignments.'.$alignment) }}</option>
                                                    @endforeach
                                                </select>
                                                <x-icon.chevron-down class="{{ $selectIconClasses }}" />
                                            </div>
                                        </div>
                                    @endif

                                    @foreach (array_keys($blockType->rules()) as $setting)
                                        @error("$field.$setting")
                                            <p class="text-sm text-red-600 sm:col-span-6 dark:text-red-400">{{ $message }}</p>
                                        @enderror
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    @empty
                        <div class="flex flex-1 flex-col items-center justify-center gap-1 py-10 text-center" wire:key="canvas-empty">
                            <x-icon.squares-plus class="size-6 text-neutral-400" />
                            <p class="text-sm text-neutral-500 dark:text-neutral-400">{{ __('campaigns.blocks.empty') }}</p>
                        </div>
                    @endforelse
                </div>

                @error('blocks')
                    <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                @enderror
            @endif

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

    @if ($editable)
        <x-modal name="image-library" :heading="__('images.picker.heading')" max-width="max-w-4xl">
            <div class="flex flex-col gap-4 pt-2">
                <x-input
                    type="search"
                    name="librarySearch"
                    icon="magnifying-glass"
                    wire:model.live.debounce.300ms="librarySearch"
                    :placeholder="__('images.search')"
                    :aria-label="__('images.search')"
                />

                @if ($this->libraryImages->isEmpty())
                    <p class="py-10 text-center text-sm text-neutral-500 dark:text-neutral-400">{{ $librarySearch === '' ? __('images.empty') : __('images.no_results') }}</p>
                @else
                    <div class="grid max-h-[60vh] grid-cols-2 gap-3 overflow-y-auto sm:grid-cols-3 lg:grid-cols-4" data-test="image-picker">
                        @foreach ($this->libraryImages as $image)
                            <button
                                type="button"
                                wire:key="library-image-{{ $image->id }}"
                                wire:click="pickImage({{ $image->id }})"
                                class="group flex cursor-pointer flex-col overflow-hidden rounded-lg border border-neutral-200 text-start transition-colors hover:border-accent focus-visible:outline-hidden focus-visible:ring-2 focus-visible:ring-accent dark:border-neutral-700"
                            >
                                <span class="flex aspect-[4/3] items-center justify-center bg-neutral-100 dark:bg-neutral-800">
                                    <img src="{{ $image->url() }}" alt="{{ $image->name }}" loading="lazy" class="max-h-full max-w-full object-contain">
                                </span>
                                <span class="truncate px-2 py-1.5 text-xs font-medium text-neutral-700 group-hover:text-accent-content dark:text-neutral-300">{{ $image->name }}</span>
                            </button>
                        @endforeach
                    </div>
                @endif
            </div>

            <x-slot:footer>
                <x-button :href="route('images.index')" target="_blank" variant="ghost" icon="photo">{{ __('images.manage') }}</x-button>
                <x-button x-on:click="close()">{{ __('Cancel') }}</x-button>
            </x-slot:footer>
        </x-modal>
    @endif
</div>
