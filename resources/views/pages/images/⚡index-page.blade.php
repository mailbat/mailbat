<?php

use App\Enums\Permission;
use App\Livewire\Toast;
use App\Models\EmailImage;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;
use Laravel\Head\Facades\Head;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

new class extends Component
{
    use WithFileUploads;
    use WithPagination;

    /**
     * The most images one upload may carry.
     */
    public const int MAX_FILES_PER_UPLOAD = 20;

    public string $search = '';

    /**
     * The images being uploaded; stored in the library and cleared as soon as they arrive.
     *
     * @var list<TemporaryUploadedFile>
     */
    public array $uploads = [];

    /**
     * The id of the image the delete dialog is open for.
     */
    public ?int $imageToDelete = null;

    public function mount(): void
    {
        Head::title(__('images.meta.title'));
    }

    #[Computed]
    public function canManage(): bool
    {
        return (bool) auth()->user()?->can(Permission::CampaignsUpdate->value);
    }

    /**
     * @return LengthAwarePaginator<int, EmailImage>
     */
    #[Computed]
    public function images(): LengthAwarePaginator
    {
        return EmailImage::query()
            ->with('user')
            ->search($this->search)
            ->latest()
            ->latest('id')
            ->paginate(24);
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    /**
     * The images arrived: every one is checked, then stored in the library.
     */
    public function updatedUploads(): void
    {
        $this->authorize(Permission::CampaignsUpdate->value);

        try {
            $this->validate([
                'uploads' => ['array', 'max:'.self::MAX_FILES_PER_UPLOAD],
                'uploads.*' => EmailImage::uploadRules(),
            ], attributes: [
                'uploads.*' => __('images.image'),
            ]);
        } catch (ValidationException $exception) {
            // Nothing of a refused batch is kept, so the next upload starts afresh.
            $this->uploads = [];

            throw $exception;
        }

        foreach ($this->uploads as $upload) {
            EmailImage::storeUpload($upload, auth()->user());
        }

        Toast::success(trans_choice('images.messages.uploaded', count($this->uploads), ['count' => count($this->uploads)]));

        $this->uploads = [];
        $this->resetPage();
        unset($this->images);
    }

    /**
     * The image the delete dialog is open for.
     */
    #[Computed]
    public function imageBeingDeleted(): ?EmailImage
    {
        return is_null($this->imageToDelete) ? null : EmailImage::find($this->imageToDelete);
    }

    /**
     * The emails that show the image the delete dialog is open for: while there are any, it cannot be deleted.
     *
     * @return Collection<int, \App\Models\CampaignEmail>
     */
    #[Computed]
    public function usagesOfImageBeingDeleted(): Collection
    {
        return $this->imageBeingDeleted?->usages()->with('campaign')->orderBy('campaign_id')->orderBy('position')->get() ?? new Collection;
    }

    public function confirmDelete(int $imageId): void
    {
        $this->authorize(Permission::CampaignsUpdate->value);

        $this->imageToDelete = EmailImage::findOrFail($imageId)->id;
        unset($this->imageBeingDeleted, $this->usagesOfImageBeingDeleted);

        $this->dispatch('open-modal', name: 'delete-image');
    }

    public function deleteImage(): void
    {
        $this->authorize(Permission::CampaignsUpdate->value);

        $image = $this->imageBeingDeleted;

        if (is_null($image)) {
            return;
        }

        // Sent emails would show a broken image: an image in use is kept.
        if ($image->usages()->exists()) {
            Toast::danger(__('images.messages.in_use'));

            return;
        }

        $image->delete();
        $this->imageToDelete = null;
        unset($this->images, $this->imageBeingDeleted, $this->usagesOfImageBeingDeleted);

        Toast::success(__('images.messages.deleted'));
        $this->dispatch('close-modal', name: 'delete-image');
    }
};
?>

@php
    $accept = implode(',', array_map(fn (string $type): string => '.'.$type, \App\Models\EmailImage::TYPES));
@endphp

{{-- Files can be dropped anywhere on the page, or picked with the hidden file input behind the upload button. --}}
<div
    class="flex flex-col gap-6"
    @if ($this->canManage)
        x-data="{ dragging: false, uploading: false, progress: 0 }"
        x-on:dragover.window.prevent="dragging = $event.dataTransfer.types.includes('Files')"
        x-on:dragleave.window="if (! $event.relatedTarget) dragging = false"
        x-on:drop.window.prevent="
            dragging = false;
            if ($event.dataTransfer.files.length) {
                uploading = true;
                progress = 0;
                $wire.$uploadMultiple('uploads', [...$event.dataTransfer.files], () => uploading = false, () => uploading = false, (event) => progress = event.detail.progress);
            }
        "
        x-on:livewire-upload-start="uploading = true; progress = 0"
        x-on:livewire-upload-finish="uploading = false"
        x-on:livewire-upload-error="uploading = false"
        x-on:livewire-upload-cancel="uploading = false"
        x-on:livewire-upload-progress="progress = $event.detail.progress"
    @endif
>
    @if ($this->canManage)
        <input type="file" x-ref="fileInput" wire:model="uploads" multiple accept="{{ $accept }}" class="hidden" data-test="image-file-input">

        {{-- Shown while files are dragged over the page --}}
        <div x-show="dragging" x-cloak class="pointer-events-none fixed inset-0 z-50 grid place-items-center bg-neutral-950/50">
            <div class="rounded-xl bg-white px-8 py-6 text-center shadow-lg dark:bg-neutral-900">
                <x-icon.arrow-up-tray class="mx-auto size-8 text-accent-content" />
                <p class="mt-2 text-sm font-medium text-neutral-900 dark:text-neutral-100">{{ __('images.drop_here') }}</p>
            </div>
        </div>
    @endif

    <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <h1 class="text-xl font-semibold text-neutral-900 dark:text-neutral-100">{{ __('images.heading') }}</h1>
            <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">{{ __('images.subheading') }}</p>
            @if ($this->canManage)
                <p class="mt-1 text-xs text-neutral-500 dark:text-neutral-400" data-test="image-storage">{{ \App\Actions\MediaStorage::usesS3() ? __('images.stored_in_s3') : __('images.stored_locally') }}</p>
            @endif
        </div>

        <div class="flex w-full flex-col gap-3 sm:w-auto sm:flex-row sm:items-center">
            @if ($this->canManage)
                <x-button
                    variant="primary"
                    icon="arrow-up-tray"
                    class="sm:order-last"
                    x-on:click="$refs.fileInput.click()"
                    x-bind:disabled="uploading"
                >
                    {{ __('images.upload') }}
                </x-button>
            @endif

            <div class="w-full sm:w-72">
                <x-input
                    type="search"
                    name="search"
                    icon="magnifying-glass"
                    wire:model.live.debounce.300ms="search"
                    :placeholder="__('images.search')"
                    :aria-label="__('images.search')"
                />
            </div>
        </div>
    </div>

    @if ($this->canManage)
        <p class="-mt-3 text-xs text-neutral-500 dark:text-neutral-400">{{ __('images.upload_help', ['types' => 'JPG, PNG, GIF, WebP', 'size' => \App\Models\EmailImage::MAX_KILOBYTES / 1024, 'count' => $this::MAX_FILES_PER_UPLOAD]) }}</p>
    @endif

    @if ($this->canManage)
        <div x-show="uploading" x-cloak class="flex items-center gap-2 text-sm text-accent-content">
            <x-icon.arrow-up-tray class="size-4 animate-pulse" />
            {{ __('images.uploading') }}
            <span class="tabular-nums" x-text="progress + '%'"></span>
        </div>
    @endif

    @if ($errors->any())
        <div class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700 dark:border-red-500/20 dark:bg-red-500/10 dark:text-red-300" data-test="upload-errors">
            @foreach (collect($errors->all())->unique() as $error)
                <p>{{ $error }}</p>
            @endforeach
        </div>
    @endif

    @if ($this->images->isEmpty())
        <x-card>
            <div class="flex flex-col items-center gap-2 py-10 text-center">
                <x-icon.photo class="size-8 text-neutral-300 dark:text-neutral-600" />
                <p class="text-sm text-neutral-500 dark:text-neutral-400">{{ $search === '' ? __('images.empty') : __('images.no_results') }}</p>
            </div>
        </x-card>
    @else
        <div class="grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-4 2xl:grid-cols-6" wire:loading.class="opacity-60" wire:target="search, gotoPage, nextPage, previousPage">
            @foreach ($this->images as $image)
                <div wire:key="image-{{ $image->id }}" class="flex flex-col overflow-hidden rounded-xl border border-neutral-200 bg-white dark:border-neutral-800 dark:bg-neutral-900">
                    <a href="{{ $image->url() }}" target="_blank" rel="noopener" class="flex aspect-[4/3] items-center justify-center bg-neutral-100 dark:bg-neutral-800">
                        <img src="{{ $image->url() }}" alt="{{ $image->name }}" loading="lazy" class="max-h-full max-w-full object-contain">
                    </a>

                    <div class="flex flex-1 flex-col gap-1 p-3">
                        <p class="truncate text-sm font-medium text-neutral-900 dark:text-neutral-100" title="{{ $image->name }}">{{ $image->name }}</p>
                        <p class="text-xs text-neutral-500 dark:text-neutral-400">
                            @if ($image->width && $image->height)
                                {{ $image->width }} × {{ $image->height }} ·
                            @endif
                            {{ $image->sizeForHumans() }}
                        </p>
                        <p class="text-xs text-neutral-500 dark:text-neutral-400" title="{{ $image->user?->name }}">{{ $image->created_at?->translatedFormat(__('formats.date')) }}</p>

                        {{-- The URL sits in x-data: Blade directives such as @js are not compiled in the attributes of a component tag (x-button). --}}
                        <div class="mt-auto flex items-center justify-end gap-0.5 pt-2" x-data="{ copied: false, imageUrl: @js($image->url()) }">
                            <span x-show="copied" x-cloak class="me-auto text-xs text-green-600 dark:text-green-400">{{ __('images.copied') }}</span>
                            <x-button
                                size="sm"
                                variant="ghost"
                                icon="document-duplicate"
                                x-on:click="navigator.clipboard.writeText(imageUrl).then(() => { copied = true; setTimeout(() => copied = false, 1500) })"
                                :aria-label="__('images.copy_url')"
                                :title="__('images.copy_url')"
                            />
                            @if ($this->canManage)
                                <x-button
                                    size="sm"
                                    variant="ghost"
                                    icon="trash"
                                    class="text-red-600! hover:bg-red-50! dark:text-red-400! dark:hover:bg-red-500/10!"
                                    wire:click="confirmDelete({{ $image->id }})"
                                    :aria-label="__('images.delete')"
                                    :title="__('images.delete')"
                                />
                            @endif
                        </div>
                    </div>
                </div>
            @endforeach
        </div>

        <x-table.pagination :paginator="$this->images" />
    @endif

    @if ($this->canManage)
        <x-modal name="delete-image" :heading="__('images.delete_heading')">
            @if ($this->imageBeingDeleted)
                <div class="flex flex-col gap-3 pt-2 text-sm text-neutral-600 dark:text-neutral-300">
                    @if ($this->usagesOfImageBeingDeleted->isEmpty())
                        <p>{{ __('images.delete_message', ['name' => $this->imageBeingDeleted->name]) }}</p>
                    @else
                        <p data-test="image-in-use">{{ __('images.in_use_message', ['name' => $this->imageBeingDeleted->name]) }}</p>
                        <ul class="list-disc space-y-1 ps-5">
                            @foreach ($this->usagesOfImageBeingDeleted as $usage)
                                <li wire:key="usage-{{ $usage->id }}">
                                    <a href="{{ route('campaigns.emails.edit', [$usage->campaign, $usage]) }}" wire:navigate class="text-accent-content hover:underline">{{ $usage->subject }}</a>
                                    <span class="text-neutral-500 dark:text-neutral-400">({{ $usage->campaign->name }})</span>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            @endif

            <x-slot:footer>
                <x-button x-on:click="close()">{{ __('Cancel') }}</x-button>
                @if ($this->imageBeingDeleted && $this->usagesOfImageBeingDeleted->isEmpty())
                    <x-button variant="danger" wire:click="deleteImage" wire:loading.attr="disabled" wire:target="deleteImage">{{ __('images.delete_confirm') }}</x-button>
                @endif
            </x-slot:footer>
        </x-modal>
    @endif
</div>
