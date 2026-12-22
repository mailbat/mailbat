<?php

namespace App\Concerns;

use App\Enums\EmailBlockType;
use App\Enums\EmailFormat;
use App\Enums\LogoVariant;
use App\Enums\Permission;
use App\Enums\SettingField;
use App\Livewire\Toast;
use App\Mail\EmailContent;
use App\Mail\MergeTags;
use App\Models\CampaignEmail;
use App\Models\EmailImage;
use App\Models\EmailLayout;
use App\Models\ReusableBlock;
use App\Models\Setting;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * The content editor of the email editing pages (a campaign email, a template, a reusable block): the format, the
 * written content, the blocks of the drag and drop editor with their images, the reusable blocks and the layout. The
 * markup is in the email-editor Blade components.
 *
 * The page has to use WithFileUploads, and to tell whether the content may be changed (the isEditable computed
 * property) and how the edited content renders (draftEmail()).
 *
 * @property-read bool $isEditable
 * @property-read Collection<int, EmailImage> $libraryImages
 * @property-read Collection<int, ReusableBlock> $reusableBlocks
 * @property-read Collection<int, EmailLayout> $layouts
 */
trait EditsEmailContent
{
    /**
     * The prefix of the palette items: dropping one into the canvas adds a block of its kind.
     */
    public const string NEW_BLOCK_PREFIX = 'new:';

    /**
     * The prefix of the reusable blocks of the palette: dropping one into the canvas puts a copy of its blocks there.
     */
    public const string REUSABLE_BLOCK_PREFIX = 'reusable:';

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
     * The layout the email is sent in; null: the default layout (or the mail theme).
     */
    public ?int $emailLayoutId = null;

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
     * The name the blocks are saved under as a reusable block.
     */
    public string $reusableBlockName = '';

    /**
     * The id of the block the "save as reusable block" dialog is open for; null: every block.
     */
    public ?string $reusableBlockSourceId = null;

    /**
     * An unsaved email with the editor's content, to render.
     */
    abstract protected function draftEmail(): CampaignEmail;

    /**
     * The reusable blocks the palette offers, by name.
     *
     * @return Collection<int, ReusableBlock>
     */
    #[Computed]
    public function reusableBlocks(): Collection
    {
        return ReusableBlock::query()->orderBy('name')->orderBy('id')->get();
    }

    /**
     * The layouts the email can be sent in, by name.
     *
     * @return Collection<int, EmailLayout>
     */
    #[Computed]
    public function layouts(): Collection
    {
        return EmailLayout::query()->orderByDesc('is_default')->orderBy('name')->orderBy('id')->get();
    }

    /**
     * Put a copy of a reusable block's blocks into the canvas, at the given zero-based place or at the end.
     */
    public function insertReusableBlock(int $reusableBlockId, ?int $position = null): void
    {
        $reusableBlock = ReusableBlock::query()->find($reusableBlockId);

        if (! $this->isEditable || is_null($reusableBlock) || EmailFormat::tryFrom($this->format) !== EmailFormat::Blocks) {
            return;
        }

        $position = is_null($position) ? count($this->blocks) : max(0, min($position, count($this->blocks)));

        array_splice($this->blocks, $position, 0, ReusableBlock::withNewIds($reusableBlock->blocks));
    }

    /**
     * Open the dialog that saves a block (or, without an id, every block) as a reusable block.
     */
    public function openReusableBlockDialog(?string $blockId = null): void
    {
        $this->authorize(Permission::CampaignsUpdate->value);

        if (! is_null($blockId) && is_null($this->blockIndex($blockId))) {
            return;
        }

        $this->reusableBlockSourceId = $blockId;
        $this->reusableBlockName = '';
        $this->resetValidation('reusableBlockName');

        $this->dispatch('open-modal', name: 'save-reusable-block');
    }

    /**
     * Save the block the dialog is open for (or every block) as a new reusable block, as it is in the editor.
     */
    public function saveAsReusableBlock(): void
    {
        $this->authorize(Permission::CampaignsUpdate->value);

        $this->reusableBlockName = trim($this->reusableBlockName);
        $index = is_null($this->reusableBlockSourceId) ? null : $this->blockIndex($this->reusableBlockSourceId);
        $blocks = is_null($index) ? $this->blocks : [$this->blocks[$index]];

        [$rules, $attributes] = $this->blockRules($blocks);

        $this->validate(
            [
                'reusableBlockName' => ['required', 'string', 'max:255'],
                ...(is_null($index) ? ['blocks' => ['required', 'array', 'max:100']] : []),
                ...$this->prefixedRules($rules, $index),
            ],
            attributes: ['reusableBlockName' => __('content.blocks.name'), 'blocks' => __('campaigns.editor.blocks'), ...$this->prefixedRules($attributes, $index)],
        );

        ReusableBlock::query()->create([
            'user_id' => auth()->id(),
            'name' => $this->reusableBlockName,
            'blocks' => $this->normalized($blocks),
        ]);

        unset($this->reusableBlocks);
        $this->reset('reusableBlockName', 'reusableBlockSourceId');

        $this->dispatch('close-modal', name: 'save-reusable-block');
        Toast::success(__('content.blocks.messages.saved_from_editor'));
    }

    /**
     * The validation rules of the content in its format, and the names of its fields.
     *
     * @return array{0: array<string, mixed>, 1: array<string, string>}
     */
    protected function contentRules(): array
    {
        $format = EmailFormat::tryFrom($this->format) ?? EmailFormat::Markdown;

        $rules = [
            'format' => ['required', Rule::enum(EmailFormat::class)],
            'emailLayoutId' => ['nullable', 'integer', Rule::exists('email_layouts', 'id')],
        ];
        $attributes = [
            'body' => __('campaigns.email.body'),
            'blocks' => __('campaigns.editor.blocks'),
            'emailLayoutId' => __('content.layouts.layout'),
        ];

        if ($format->isWritten()) {
            $rules['body'] = ['required', 'string', 'max:200000'];
        } else {
            [$blockRules, $blockAttributes] = $this->blockRules($this->blocks);

            $rules['blocks'] = ['required', 'array', 'max:100'];
            $rules = [...$rules, ...$this->prefixedRules($blockRules)];
            $attributes = [...$attributes, ...$this->prefixedRules($blockAttributes)];
        }

        return [$rules, $attributes];
    }

    /**
     * The validation rules of the given blocks keyed by "index.setting", and the names of their fields. The blocks
     * come from the page's state, so their keys are renumbered.
     *
     * @param  array<array-key, array<string, mixed>>  $blocks
     * @return array{0: array<string, mixed>, 1: array<string, string>}
     */
    private function blockRules(array $blocks): array
    {
        $rules = [];
        $attributes = [];

        foreach (array_values($blocks) as $index => $block) {
            $rules["$index.type"] = ['required', Rule::enum(EmailBlockType::class)];

            foreach (EmailBlockType::tryFrom((string) ($block['type'] ?? ''))?->rules() ?? [] as $setting => $settingRules) {
                $rules["$index.$setting"] = $settingRules;
                $attributes["$index.$setting"] = __('campaigns.blocks.fields.'.$setting);
            }
        }

        return [$rules, $attributes];
    }

    /**
     * Rules keyed by "index.setting" turned into keys of the blocks property ("blocks.index.setting"). With an index
     * given, the rules of a single block are put at that place of the blocks.
     *
     * @template TValue
     *
     * @param  array<string, TValue>  $rules
     * @return array<string, TValue>
     */
    private function prefixedRules(array $rules, ?int $index = null): array
    {
        $prefixed = [];

        foreach ($rules as $key => $value) {
            $key = is_null($index) ? $key : $index.Str::after($key, '0');
            $prefixed['blocks.'.$key] = $value;
        }

        return $prefixed;
    }

    /**
     * The blocks of the editor as validation let them through (see normalized()).
     *
     * @return list<array<string, mixed>>
     */
    protected function normalizedBlocks(): array
    {
        return $this->normalized($this->blocks);
    }

    /**
     * The layout of the editor's content, for the draft email: none for plain text.
     */
    protected function draftLayout(): ?EmailLayout
    {
        return is_null($this->emailLayoutId) ? null : $this->layouts->firstWhere('id', $this->emailLayoutId);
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

        if (str_starts_with($id, self::REUSABLE_BLOCK_PREFIX)) {
            $this->insertReusableBlock((int) Str::after($id, self::REUSABLE_BLOCK_PREFIX), $position);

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
     * Show the site logo in an image block: its address becomes the {{ logo }} tag, so the email always shows the
     * logo uploaded in the system settings.
     */
    public function useLogo(string $blockId): void
    {
        $index = $this->blockIndex($blockId);

        if (! $this->isEditable || is_null($index) || ($this->blocks[$index]['type'] ?? null) !== EmailBlockType::Image->value) {
            return;
        }

        $this->blocks[$index]['src'] = MergeTags::tag(LogoVariant::Light->mergeTagKey());

        if (blank($this->blocks[$index]['alt'] ?? null)) {
            $this->blocks[$index]['alt'] = (string) Setting::getValue(SettingField::SiteName->value, SettingField::SiteName->default());
        }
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
    protected function useImage(int $index, EmailImage $image): void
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

    /**
     * Saved blocks, each with an id for the editor.
     *
     * @param  array<array-key, array<string, mixed>>|null  $blocks
     * @return list<array<string, mixed>>
     */
    protected function blocksWithIds(?array $blocks): array
    {
        // With two arrays, array_map() numbers the result from 0.
        return array_map(
            fn (array $block, int|string $index): array => ['id' => $block['id'] ?? 'b'.$index, ...$block],
            $blocks ?? [],
            array_keys($blocks ?? []),
        );
    }

    /**
     * Blocks with only their own settings, numbers as numbers and text trimmed.
     *
     * @param  array<array-key, array<string, mixed>>  $blocks
     * @return list<array<string, mixed>>
     */
    protected function normalized(array $blocks): array
    {
        return array_values(array_map(function (array $block): array {
            $type = EmailBlockType::from($block['type']);
            $block = array_intersect_key($block, array_flip(['id', 'type', ...array_keys($type->defaults())]));

            foreach (['level', 'height'] as $number) {
                if (array_key_exists($number, $block)) {
                    $block[$number] = (int) $block[$number];
                }
            }

            return array_map(fn (mixed $value): mixed => is_string($value) ? trim($value) : $value, $block);
        }, $blocks));
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    protected function newBlock(EmailBlockType $type, array $settings = []): array
    {
        return ['id' => $this->newBlockId(), 'type' => $type->value, ...$type->defaults(), ...$settings];
    }

    protected function newBlockId(): string
    {
        return ReusableBlock::newBlockId();
    }

    protected function blockIndex(string $id): ?int
    {
        foreach ($this->blocks as $index => $block) {
            if (($block['id'] ?? null) === $id) {
                return $index;
            }
        }

        return null;
    }
}
