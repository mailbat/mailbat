<?php

use App\Enums\CustomFieldType;
use App\Enums\Permission;
use App\Livewire\Toast;
use App\Mail\MergeTags;
use App\Models\CustomField;
use Illuminate\Validation\Rule;
use Laravel\Head\Facades\Head;
use Livewire\Component;

new class extends Component
{
    /**
     * The edited field, or null when creating a new one.
     */
    public ?CustomField $customField = null;

    public string $label = '';

    public string $key = '';

    public string $type = 'text';

    public function mount(?CustomField $customField = null): void
    {
        $this->customField = $customField?->exists ? $customField : null;

        if ($this->customField) {
            $this->label = $this->customField->label;
            $this->key = $this->customField->key;
            $this->type = $this->customField->type->value;
        }

        Head::title($this->customField ? __('custom_fields.meta.edit_title') : __('custom_fields.meta.create_title'));
    }

    public function save(): void
    {
        $this->authorize($this->customField ? Permission::FieldsUpdate->value : Permission::FieldsCreate->value);

        $this->label = trim($this->label);
        $this->key = $this->customField ? $this->customField->key : trim($this->key);

        $this->validate([
            'label' => ['required', 'string', 'max:255'],
            'key' => [
                'required',
                'string',
                'max:64',
                'regex:/^[A-Za-z_][A-Za-z0-9_]*$/',
                Rule::notIn([...MergeTags::BUILT_IN_TAGS, ...MergeTags::RESERVED_TAGS]),
                Rule::unique('custom_fields', 'key')->ignore($this->customField?->id),
            ],
            'type' => ['required', Rule::enum(CustomFieldType::class)],
        ], attributes: [
            'label' => __('custom_fields.form.label'),
            'key' => __('custom_fields.form.key'),
            'type' => __('custom_fields.form.type'),
        ]);

        $isNewField = is_null($this->customField);

        $field = $this->customField ?? new CustomField;
        $field->fill(['key' => $this->key, 'label' => $this->label, 'type' => $this->type])->save();

        Toast::success($isNewField ? __('custom_fields.messages.created') : __('custom_fields.messages.updated'));

        $this->redirectRoute('fields.index', navigate: true);
    }
};
?>

<div class="flex max-w-3xl flex-col gap-6">
    <div>
        <a href="{{ route('fields.index') }}" wire:navigate class="inline-flex items-center gap-1.5 text-sm text-neutral-500 transition-colors hover:text-neutral-900 dark:text-neutral-400 dark:hover:text-neutral-100">
            <x-icon.arrow-left class="size-4" />
            {{ __('custom_fields.back') }}
        </a>

        <h1 class="mt-4 text-xl font-semibold text-neutral-900 dark:text-neutral-100">
            {{ $customField ? __('custom_fields.meta.edit_title') : __('custom_fields.meta.create_title') }}
        </h1>
    </div>

    <form wire:submit="save" class="flex flex-col gap-6">
        <x-card :heading="__('custom_fields.form.details')">
            <div class="grid gap-5 sm:grid-cols-2">
                <div class="space-y-2">
                    <x-input name="label" wire:model="label" :label="__('custom_fields.form.label')" :placeholder="__('custom_fields.form.label_placeholder')" required autofocus />

                    @error('label')
                        <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </div>

                <div class="space-y-2">
                    <x-input
                        name="key"
                        wire:model="key"
                        :label="__('custom_fields.form.key')"
                        :placeholder="__('custom_fields.form.key_placeholder')"
                        autocomplete="off"
                        :disabled="(bool) $customField"
                        required
                    />

                    <p class="text-xs text-neutral-500 dark:text-neutral-400">
                        {{ $customField ? __('custom_fields.form.key_locked') : __('custom_fields.form.key_help', ['tag' => \App\Mail\MergeTags::tag('city')]) }}
                    </p>

                    @error('key')
                        <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </div>

                <div class="space-y-2">
                    <x-select
                        name="type"
                        wire:model="type"
                        :label="__('custom_fields.form.type')"
                        :options="collect(\App\Enums\CustomFieldType::cases())->mapWithKeys(fn ($case) => [$case->value => $case->label()])->all()"
                    />

                    @error('type')
                        <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </div>
            </div>
        </x-card>

        <div class="flex justify-end">
            <x-button type="submit" variant="primary">{{ __('custom_fields.form.save') }}</x-button>
        </div>
    </form>
</div>
