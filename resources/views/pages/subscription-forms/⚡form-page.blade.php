<?php

use App\Enums\Permission;
use App\Enums\SubscriptionFormType;
use App\Livewire\Toast;
use App\Models\CustomField;
use App\Models\MailingList;
use App\Models\SubscriptionForm;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\Rule;
use Laravel\Head\Facades\Head;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    /**
     * The edited form, or null when creating a new one.
     */
    public ?SubscriptionForm $subscriptionForm = null;

    public string $name = '';

    /**
     * The uuid of the chosen list.
     */
    public string $mailingList = '';

    public string $type = SubscriptionFormType::Hosted->value;

    public string $heading = '';

    public string $description = '';

    public bool $collectsNames = true;

    public bool $requiresCaptcha = false;

    public string $buttonLabel = '';

    public string $successMessage = '';

    public string $redirectUrl = '';

    public bool $isActive = true;

    /**
     * The uuids of the custom fields the form asks for.
     *
     * @var list<string>
     */
    public array $customFieldUuids = [];

    public function mount(?SubscriptionForm $subscriptionForm = null): void
    {
        $this->subscriptionForm = $subscriptionForm?->exists ? $subscriptionForm : null;
        $this->buttonLabel = __('subscription_forms.form.button_label_default');

        if ($form = $this->subscriptionForm) {
            $this->name = $form->name;
            $this->mailingList = $form->mailingList->uuid;
            $this->type = $form->type->value;
            $this->heading = $form->heading;
            $this->description = (string) $form->description;
            $this->collectsNames = $form->collects_names;
            $this->requiresCaptcha = $form->requires_captcha;
            $this->buttonLabel = $form->button_label;
            $this->successMessage = (string) $form->success_message;
            $this->redirectUrl = (string) $form->redirect_url;
            $this->isActive = $form->is_active;
            $this->customFieldUuids = $form->customFields->pluck('uuid')->all();
        }

        Head::title($this->subscriptionForm ? __('subscription_forms.form.edit_title') : __('subscription_forms.form.create_title'));
    }

    /**
     * The lists a form can subscribe to: the ones not archived, and the current list of the form even if it is.
     *
     * @return Collection<int, MailingList>
     */
    #[Computed]
    public function availableLists(): Collection
    {
        return MailingList::query()
            ->where(fn ($query) => $query
                ->where('is_archived', false)
                ->when($this->subscriptionForm, fn ($query, SubscriptionForm $form) => $query->orWhereKey($form->mailing_list_id)))
            ->orderBy('name')
            ->get();
    }

    /**
     * The custom fields the form can ask for.
     *
     * @return Collection<int, CustomField>
     */
    #[Computed]
    public function availableFields(): Collection
    {
        return CustomField::query()->orderBy('label')->get();
    }

    public function save(): void
    {
        $this->authorize($this->subscriptionForm ? Permission::FormsUpdate->value : Permission::FormsCreate->value);

        foreach (['name', 'mailingList', 'heading', 'description', 'buttonLabel', 'successMessage', 'redirectUrl'] as $property) {
            $this->{$property} = trim($this->{$property});
        }

        $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'mailingList' => ['required', Rule::in($this->availableLists->pluck('uuid')->all())],
            'type' => ['required', Rule::enum(SubscriptionFormType::class)],
            'heading' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'collectsNames' => ['boolean'],
            'requiresCaptcha' => ['boolean'],
            'buttonLabel' => ['required', 'string', 'max:100'],
            'successMessage' => ['nullable', 'string', 'max:2000'],
            'redirectUrl' => ['nullable', 'url:http,https', 'max:2048'],
            'isActive' => ['boolean'],
            'customFieldUuids' => ['array'],
            'customFieldUuids.*' => [Rule::in($this->availableFields->pluck('uuid')->all())],
        ], attributes: [
            'name' => __('subscription_forms.form.name'),
            'mailingList' => __('subscription_forms.form.list'),
            'type' => __('subscription_forms.form.type'),
            'heading' => __('subscription_forms.form.heading'),
            'description' => __('subscription_forms.form.description'),
            'buttonLabel' => __('subscription_forms.form.button_label'),
            'successMessage' => __('subscription_forms.form.success_message'),
            'redirectUrl' => __('subscription_forms.form.redirect_url'),
        ]);

        $isNewForm = is_null($this->subscriptionForm);
        $type = SubscriptionFormType::from($this->type);

        $form = $this->subscriptionForm ?? new SubscriptionForm;
        $form->fill([
            'mailing_list_id' => $this->availableLists->firstWhere('uuid', $this->mailingList)->id,
            'name' => $this->name,
            'type' => $type,
            'heading' => $this->heading,
            'description' => $this->description === '' ? null : $this->description,
            'collects_names' => $this->collectsNames,
            'requires_captcha' => $this->requiresCaptcha,
            'button_label' => $this->buttonLabel,
            'success_message' => $this->successMessage === '' ? null : $this->successMessage,
            // Only an embedded form sends its visitors away; a hosted one shows the success text on its own page.
            'redirect_url' => $type === SubscriptionFormType::Embedded && $this->redirectUrl !== '' ? $this->redirectUrl : null,
            'is_active' => $this->isActive,
        ]);
        $form->save();
        $form->customFields()->sync($this->availableFields->whereIn('uuid', $this->customFieldUuids)->pluck('id')->all());

        Toast::success($isNewForm ? __('subscription_forms.messages.created') : __('subscription_forms.messages.updated'));

        // A new form opens for editing, where its link or embed code can be copied.
        $isNewForm
            ? $this->redirectRoute('forms.edit', $form, navigate: true)
            : $this->redirectRoute('forms.index', navigate: true);
    }
};
?>

@php
    $textareaClasses = 'block w-full rounded-lg border border-neutral-200 bg-transparent px-4 py-3 text-sm text-neutral-900 placeholder:text-neutral-400 focus:border-accent focus:ring-1 focus:ring-accent focus:outline-hidden dark:border-neutral-700 dark:text-neutral-100 dark:placeholder:text-neutral-600';
    $isEmbedded = $type === \App\Enums\SubscriptionFormType::Embedded->value;
@endphp

<div class="flex max-w-3xl flex-col gap-6">
    <div>
        <a href="{{ route('forms.index') }}" wire:navigate class="inline-flex items-center gap-1.5 text-sm text-neutral-500 transition-colors hover:text-neutral-900 dark:text-neutral-400 dark:hover:text-neutral-100">
            <x-icon.arrow-left class="size-4" />
            {{ __('subscription_forms.back') }}
        </a>

        <h1 class="mt-4 text-xl font-semibold text-neutral-900 dark:text-neutral-100">
            {{ $subscriptionForm ? __('subscription_forms.form.edit_title') : __('subscription_forms.form.create_title') }}
        </h1>
        <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">
            {{ $subscriptionForm ? __('subscription_forms.form.edit_subheading') : __('subscription_forms.form.create_subheading') }}
        </p>
    </div>

    @if ($subscriptionForm)
        {{-- Where the saved form is used: its link, or the code to paste into another website --}}
        <x-card icon="paper-airplane" :heading="__('subscription_forms.publish.heading')" :description="$subscriptionForm->type === \App\Enums\SubscriptionFormType::Hosted ? __('subscription_forms.publish.hosted_description') : __('subscription_forms.publish.embedded_description')" data-test="publish-card">
            @php
                $publishedText = $subscriptionForm->type === \App\Enums\SubscriptionFormType::Hosted
                    ? route('subscription-forms.show', $subscriptionForm)
                    : $subscriptionForm->embedCode();
            @endphp

            {{-- The text sits in x-data: Blade directives such as @js are not compiled in the attributes of a component tag (x-button). --}}
            <div class="flex flex-col gap-3" x-data="{ copied: false, publishedText: @js($publishedText) }">
                @if ($subscriptionForm->type === \App\Enums\SubscriptionFormType::Hosted)
                    <x-input name="published-link" :value="$publishedText" readonly x-on:focus="$el.select()" :aria-label="__('subscription_forms.publish.heading')" />
                @else
                    <textarea id="published-code" rows="10" readonly x-on:focus="$el.select()" class="{{ $textareaClasses }} font-mono text-xs" aria-label="{{ __('subscription_forms.publish.heading') }}">{{ $publishedText }}</textarea>
                @endif

                <div class="flex flex-wrap items-center justify-between gap-3">
                    <p class="flex items-center gap-1.5 text-xs text-neutral-500 dark:text-neutral-400">
                        <x-icon.shield-check class="size-4 shrink-0" />
                        {{ __('subscription_forms.publish.spam_protection') }}
                    </p>

                    <div class="flex items-center gap-2">
                        @if ($subscriptionForm->type === \App\Enums\SubscriptionFormType::Hosted)
                            <x-button size="sm" variant="ghost" icon="arrow-right" :href="$publishedText" target="_blank" rel="noopener">
                                {{ __('subscription_forms.publish.open') }}
                            </x-button>
                        @endif

                        <x-button size="sm" icon="document-duplicate" x-on:click="navigator.clipboard.writeText(publishedText).then(() => { copied = true; setTimeout(() => copied = false, 1500) })" data-test="copy-button">
                            <span x-show="! copied">{{ __('subscription_forms.publish.copy') }}</span>
                            <span x-show="copied" x-cloak>{{ __('subscription_forms.publish.copied') }}</span>
                        </x-button>
                    </div>
                </div>
            </div>
        </x-card>
    @endif

    @if (is_null(\App\Models\SubscriptionForm::privacyPolicyUrl()))
        <div class="flex items-start gap-3 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-800 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-300" role="alert" data-test="privacy-policy-warning">
            <x-icon.exclamation-triangle class="mt-0.5 size-5 shrink-0" />
            <div class="space-y-1">
                <p class="font-semibold">{{ __('subscription_forms.privacy_warning.heading') }}</p>
                <p>{{ __('subscription_forms.privacy_warning.body') }}</p>
                @can(\App\Enums\Permission::SettingsView->value)
                    <a href="{{ route('system-settings.edit') }}" class="font-medium underline" wire:navigate>{{ __('subscription_forms.privacy_warning.link') }}</a>
                @endcan
            </div>
        </div>
    @endif

    <form wire:submit="save" class="flex flex-col gap-6">
        <x-card :heading="__('subscription_forms.form.details')">
            <div class="flex flex-col gap-5">
                <div class="space-y-2">
                    <x-input name="name" wire:model="name" :label="__('subscription_forms.form.name')" :placeholder="__('subscription_forms.form.name_placeholder')" required autofocus />
                    <p class="text-sm text-neutral-500 dark:text-neutral-400">{{ __('subscription_forms.form.name_help') }}</p>
                    @error('name')
                        <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </div>

                <div class="space-y-2">
                    <x-select
                        name="mailingList"
                        wire:model="mailingList"
                        :label="__('subscription_forms.form.list')"
                        :placeholder="__('subscription_forms.form.list_placeholder')"
                        :options="$this->availableLists->mapWithKeys(fn ($list) => [$list->uuid => $list->name])->all()"
                        required
                    />
                    <p class="text-sm text-neutral-500 dark:text-neutral-400">{{ __('subscription_forms.form.list_help') }}</p>
                    @error('mailingList')
                        <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </div>

                <div class="space-y-1.5">
                    <x-checkbox id="is-active" name="isActive" wire:model="isActive" :label="__('subscription_forms.form.is_active')" />
                    <p class="ps-8 text-sm text-neutral-500 dark:text-neutral-400">{{ __('subscription_forms.form.is_active_help') }}</p>
                </div>
            </div>
        </x-card>

        <x-card icon="squares-plus" :heading="__('subscription_forms.form.type')" :description="__('subscription_forms.form.type_description')">
            <div class="grid gap-3 sm:grid-cols-2" role="radiogroup" aria-label="{{ __('subscription_forms.form.type') }}">
                @foreach (\App\Enums\SubscriptionFormType::cases() as $formType)
                    <label
                        wire:key="type-{{ $formType->value }}"
                        @class([
                            'relative flex cursor-pointer gap-3 rounded-lg border p-4 transition-colors hover:border-accent/60',
                            'border-accent bg-accent/5 ring-1 ring-accent' => $type === $formType->value,
                            'border-neutral-200 dark:border-neutral-700' => $type !== $formType->value,
                        ])
                    >
                        <input type="radio" name="type" value="{{ $formType->value }}" wire:model.live="type" class="mt-0.5 size-4 shrink-0 accent-accent" />
                        <span class="min-w-0">
                            <span class="block text-sm font-semibold text-neutral-900 dark:text-neutral-100">{{ $formType->label() }}</span>
                            <span class="mt-1 block text-xs text-neutral-500 dark:text-neutral-400">{{ $formType->description() }}</span>
                        </span>
                    </label>
                @endforeach
            </div>

            @error('type')
                <p class="mt-3 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
            @enderror
        </x-card>

        <x-card icon="document-text" :heading="__('subscription_forms.form.content')" :description="__('subscription_forms.form.content_description')">
            <div class="flex flex-col gap-5">
                <div class="space-y-2">
                    <x-input name="heading" wire:model="heading" :label="__('subscription_forms.form.heading')" :placeholder="__('subscription_forms.form.heading_placeholder')" required />
                    @error('heading')
                        <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </div>

                <div class="space-y-2">
                    <label for="description" class="mb-2 block text-sm font-medium text-neutral-900 dark:text-neutral-100">{{ __('subscription_forms.form.description') }}</label>
                    <textarea id="description" name="description" rows="3" wire:model="description" placeholder="{{ __('subscription_forms.form.description_placeholder') }}" class="{{ $textareaClasses }}"></textarea>
                    @error('description')
                        <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </div>

                <div class="space-y-1.5">
                    <x-checkbox id="collects-names" name="collectsNames" wire:model="collectsNames" :label="__('subscription_forms.form.collects_names')" />
                    <p class="ps-8 text-sm text-neutral-500 dark:text-neutral-400">{{ __('subscription_forms.form.collects_names_help') }}</p>
                </div>

                <div class="space-y-1.5">
                    <x-checkbox id="requires-captcha" name="requiresCaptcha" wire:model="requiresCaptcha" :label="__('subscription_forms.form.requires_captcha')" />
                    <p class="ps-8 text-sm text-neutral-500 dark:text-neutral-400">{{ __('subscription_forms.form.requires_captcha_help') }}</p>
                </div>

                @if ($this->availableFields->isNotEmpty())
                    <fieldset class="space-y-3" data-test="custom-field-choice">
                        <legend class="text-sm font-medium text-neutral-900 dark:text-neutral-100">{{ __('subscription_forms.form.custom_fields') }}</legend>
                        <p class="text-sm text-neutral-500 dark:text-neutral-400">{{ __('subscription_forms.form.custom_fields_help') }}</p>

                        @foreach ($this->availableFields as $field)
                            <div wire:key="custom-field-{{ $field->uuid }}">
                                <x-checkbox
                                    id="custom-field-{{ $field->uuid }}"
                                    name="customFieldUuids[]"
                                    value="{{ $field->uuid }}"
                                    wire:model="customFieldUuids"
                                    :label="$field->label.' ('.$field->type->label().')'"
                                />
                            </div>
                        @endforeach
                    </fieldset>
                @endif

                <div class="space-y-2">
                    <x-input name="buttonLabel" wire:model="buttonLabel" :label="__('subscription_forms.form.button_label')" required />
                    @error('buttonLabel')
                        <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </div>
            </div>
        </x-card>

        <x-card icon="check" :heading="__('subscription_forms.form.after_submit')">
            <div class="flex flex-col gap-5">
                @if ($isEmbedded)
                    <div class="space-y-2" wire:key="redirect-url">
                        <x-input type="url" name="redirectUrl" wire:model="redirectUrl" :label="__('subscription_forms.form.redirect_url')" :placeholder="__('subscription_forms.form.redirect_url_placeholder')" />
                        <p class="text-sm text-neutral-500 dark:text-neutral-400">{{ __('subscription_forms.form.redirect_url_help') }}</p>
                        @error('redirectUrl')
                            <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                        @enderror
                    </div>
                @endif

                <div class="space-y-2">
                    <label for="success-message" class="mb-2 block text-sm font-medium text-neutral-900 dark:text-neutral-100">{{ __('subscription_forms.form.success_message') }}</label>
                    <textarea id="success-message" name="successMessage" rows="3" wire:model="successMessage" class="{{ $textareaClasses }}"></textarea>
                    <p class="text-sm text-neutral-500 dark:text-neutral-400">{{ __('subscription_forms.form.success_message_help') }}</p>
                    @error('successMessage')
                        <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </div>
            </div>
        </x-card>

        <div class="flex justify-end">
            <x-button type="submit" variant="primary">{{ __('subscription_forms.form.save') }}</x-button>
        </div>
    </form>
</div>
