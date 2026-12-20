<?php

use App\Enums\Permission;
use App\Models\MailingList;
use Flux\Flux;
use Laravel\Head\Facades\Head;
use Livewire\Component;

new class extends Component
{
    /**
     * The edited list, or null when creating a new one.
     */
    public ?MailingList $mailingList = null;

    public string $name = '';

    public string $description = '';

    public bool $requiresDoubleOptIn = false;

    public function mount(?MailingList $mailingList = null): void
    {
        $this->mailingList = $mailingList?->exists ? $mailingList : null;

        if ($this->mailingList) {
            $this->name = $this->mailingList->name;
            $this->description = (string) $this->mailingList->description;
            $this->requiresDoubleOptIn = $this->mailingList->requires_double_opt_in;
        }

        Head::title($this->mailingList ? __('mailing_lists.form.edit_title') : __('mailing_lists.form.create_title'));
    }

    public function save(): void
    {
        $this->authorize($this->mailingList ? Permission::ListsUpdate->value : Permission::ListsCreate->value);

        $this->name = trim($this->name);
        $this->description = trim($this->description);

        $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:1000'],
            'requiresDoubleOptIn' => ['boolean'],
        ], attributes: [
            'name' => __('mailing_lists.form.name'),
            'description' => __('mailing_lists.form.description'),
            'requiresDoubleOptIn' => __('mailing_lists.form.requires_double_opt_in'),
        ]);

        $isNewList = is_null($this->mailingList);

        $mailingList = $this->mailingList ?? new MailingList;
        $mailingList->fill([
            'name' => $this->name,
            'description' => $this->description === '' ? null : $this->description,
            'requires_double_opt_in' => $this->requiresDoubleOptIn,
        ]);
        $mailingList->save();

        Flux::toast(variant: 'success', text: $isNewList ? __('mailing_lists.messages.created') : __('mailing_lists.messages.updated'));

        $this->redirectRoute('lists.index', navigate: true);
    }
};
?>

<div class="flex max-w-3xl flex-col gap-6">
    <div>
        <a href="{{ route('lists.index') }}" wire:navigate class="inline-flex items-center gap-1.5 text-sm text-neutral-500 transition-colors hover:text-neutral-900 dark:text-neutral-400 dark:hover:text-neutral-100">
            <x-icon.arrow-left class="size-4" />
            {{ __('mailing_lists.back') }}
        </a>

        <h1 class="mt-4 text-xl font-semibold text-neutral-900 dark:text-neutral-100">
            {{ $mailingList ? __('mailing_lists.form.edit_title') : __('mailing_lists.form.create_title') }}
        </h1>
        <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">
            {{ $mailingList ? __('mailing_lists.form.edit_subheading') : __('mailing_lists.form.create_subheading') }}
        </p>
    </div>

    <form wire:submit="save" class="flex flex-col gap-6">
        <x-card :heading="__('mailing_lists.form.details')">
            <div class="flex flex-col gap-5">
                <div class="space-y-2">
                    <x-input
                        name="name"
                        wire:model="name"
                        :label="__('mailing_lists.form.name')"
                        :placeholder="__('mailing_lists.form.name_placeholder')"
                        required
                        autofocus
                    />

                    @error('name')
                        <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </div>

                <div class="space-y-2">
                    <label for="description" class="mb-2 block text-sm font-medium text-neutral-900 dark:text-neutral-100">
                        {{ __('mailing_lists.form.description') }}
                    </label>
                    <textarea
                        id="description"
                        name="description"
                        rows="3"
                        wire:model="description"
                        placeholder="{{ __('mailing_lists.form.description_placeholder') }}"
                        class="block w-full rounded-lg border border-neutral-200 bg-transparent px-4 py-3 text-sm text-neutral-900 placeholder:text-neutral-400 focus:border-accent focus:ring-1 focus:ring-accent focus:outline-hidden dark:border-neutral-700 dark:text-neutral-100 dark:placeholder:text-neutral-600"
                    ></textarea>

                    @error('description')
                        <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </div>
            </div>
        </x-card>

        <x-card :heading="__('mailing_lists.form.subscription')">
            <div class="space-y-1.5">
                <x-checkbox
                    id="requires-double-opt-in"
                    name="requiresDoubleOptIn"
                    wire:model="requiresDoubleOptIn"
                    :label="__('mailing_lists.form.requires_double_opt_in')"
                />
                <p class="ps-8 text-sm text-neutral-500 dark:text-neutral-400">{{ __('mailing_lists.form.requires_double_opt_in_help') }}</p>
            </div>
        </x-card>

        <div class="flex justify-end">
            <x-button type="submit" variant="primary">
                {{ __('mailing_lists.form.save') }}
            </x-button>
        </div>
    </form>
</div>
