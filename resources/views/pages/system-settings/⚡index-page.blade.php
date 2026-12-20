<?php

use App\Enums\Permission;
use App\Enums\SettingField;
use App\Mail\TestMail;
use App\Models\Setting;
use Flux\Flux;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Laravel\Head\Facades\Head;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

new class extends Component
{
    /**
     * The group whose tab is open.
     */
    #[Url(except: 'site')]
    public string $group = 'site';

    /**
     * The edited values, keyed by group and key. Secrets are never loaded: their inputs start empty,
     * and an empty secret input keeps the stored value.
     *
     * @var array<string, array<string, mixed>>
     */
    public array $values = [];

    /**
     * The names of the secrets to delete on save.
     *
     * @var list<string>
     */
    public array $clearedSecrets = [];

    /**
     * Where the test mail goes; the signed-in user's address by default.
     */
    public string $testMailRecipient = '';

    public function mount(): void
    {
        if (! array_key_exists($this->group, SettingField::grouped())) {
            $this->group = array_key_first(SettingField::grouped());
        }

        foreach (SettingField::cases() as $field) {
            $this->values[$field->group()][$field->key()] = $field->isEncrypted()
                ? ''
                : Setting::getValue($field->value, $field->default());
        }

        $this->testMailRecipient = (string) auth()->user()?->email;

        Head::title(__('system_settings.meta.title'));
    }

    public function selectGroup(string $group): void
    {
        if (array_key_exists($group, SettingField::grouped())) {
            $this->group = $group;
            $this->resetValidation();
        }
    }

    /**
     * Whether each secret of the open group is stored, keyed by setting name.
     *
     * @return array<string, bool>
     */
    #[Computed]
    public function storedSecrets(): array
    {
        $storedSecrets = [];

        foreach (SettingField::grouped()[$this->group] as $field) {
            if ($field->isEncrypted()) {
                $storedSecrets[$field->value] = ! is_null(Setting::getValue($field->value));
            }
        }

        return $storedSecrets;
    }

    #[Computed]
    public function canUpdate(): bool
    {
        return (bool) auth()->user()?->can(Permission::SettingsUpdate->value);
    }

    public function clearSecret(string $name): void
    {
        $field = SettingField::tryFrom($name);

        if ($field?->isEncrypted() && ! in_array($name, $this->clearedSecrets, true)) {
            $this->clearedSecrets[] = $name;
            $this->values[$field->group()][$field->key()] = '';
        }
    }

    public function undoClearSecret(string $name): void
    {
        $this->clearedSecrets = array_values(array_diff($this->clearedSecrets, [$name]));
    }

    /**
     * Send a test mail with the stored mail settings, right away, and show the error if sending fails.
     */
    public function sendTestMail(): void
    {
        $this->authorize(Permission::SettingsUpdate->value);

        $this->validate(
            ['testMailRecipient' => ['required', 'email', 'max:255']],
            attributes: ['testMailRecipient' => __('system_settings.test_mail.recipient')],
        );

        try {
            Mail::to($this->testMailRecipient)->send(new TestMail(sentBy: (string) auth()->user()?->name));
        } catch (TransportExceptionInterface $exception) {
            $this->addError('testMailRecipient', __('system_settings.test_mail.failed', ['error' => $exception->getMessage()]));

            return;
        }

        Flux::toast(variant: 'success', text: __('system_settings.test_mail.sent', ['email' => $this->testMailRecipient]));
    }

    /**
     * Save the settings of the open group.
     */
    public function save(): void
    {
        $this->authorize(Permission::SettingsUpdate->value);

        $fields = SettingField::grouped()[$this->group];

        $rules = [];
        $attributes = [];

        foreach ($fields as $field) {
            $rules["values.{$field->group()}.{$field->key()}"] = $field->rules();
            $attributes["values.{$field->group()}.{$field->key()}"] = $field->label();
        }

        $validated = $this->validate($rules, attributes: $attributes);

        foreach ($fields as $field) {
            $value = $field->normalize($validated['values'][$field->group()][$field->key()] ?? null);

            if ($field->isEncrypted()) {
                if (in_array($field->value, $this->clearedSecrets, true)) {
                    Setting::forget($field->value);
                } elseif (! is_null($value)) {
                    Setting::setValue($field->value, $value, encrypted: true);
                }

                $this->values[$field->group()][$field->key()] = '';

                continue;
            }

            Setting::setValue($field->value, $value, encrypted: false);
        }

        $this->clearedSecrets = array_values(array_filter(
            $this->clearedSecrets,
            fn (string $name): bool => SettingField::from($name)->group() !== $this->group,
        ));

        unset($this->storedSecrets);

        if ($this->group === 'mail') {
            // Queue workers keep the mail configuration they booted with; restarting them makes queued mail use the new settings.
            Artisan::call('queue:restart');
        }

        Flux::toast(variant: 'success', text: __('system_settings.saved'));
    }
};
?>

<div class="flex max-w-4xl flex-col gap-6">
    <div>
        <h1 class="text-xl font-semibold text-neutral-900 dark:text-neutral-100">{{ __('system_settings.heading') }}</h1>
        <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">{{ __('system_settings.subheading') }}</p>
    </div>

    <x-tabs :label="__('system_settings.heading')">
        @foreach (array_keys(\App\Enums\SettingField::grouped()) as $tabGroup)
            <x-tabs.tab wire:key="tab-{{ $tabGroup }}" :current="$group === $tabGroup" wire:click="selectGroup('{{ $tabGroup }}')">
                {{ __("system_settings.groups.{$tabGroup}.label") }}
            </x-tabs.tab>
        @endforeach
    </x-tabs>

    @unless ($this->canUpdate)
        <div class="flex items-start gap-3 rounded-xl border border-neutral-200 bg-neutral-50 p-4 text-sm text-neutral-600 dark:border-neutral-800 dark:bg-white/5 dark:text-neutral-400">
            <x-icon.lock-closed class="mt-0.5 size-5 shrink-0" />
            <p>{{ __('system_settings.read_only') }}</p>
        </div>
    @endunless

    <form wire:submit="save" wire:key="settings-form-{{ $group }}" role="tabpanel">
        <x-card
            :heading="__('system_settings.groups.'.$group.'.label')"
            :description="__('system_settings.groups.'.$group.'.description')"
        >
            <div class="grid gap-5 sm:grid-cols-2">
                @foreach (\App\Enums\SettingField::grouped()[$group] as $field)
                    @php
                        $statePath = "values.{$field->group()}.{$field->key()}";
                        $inputId = 'setting-'.str_replace(['.', '_'], '-', $field->value);
                        $isCleared = in_array($field->value, $clearedSecrets, true);
                    @endphp

                    <div wire:key="field-{{ $field->value }}" class="space-y-2">
                        @if ($field->inputType() === 'select')
                            <x-select
                                :id="$inputId"
                                :name="$statePath"
                                wire:model="{{ $statePath }}"
                                :label="$field->label()"
                                :options="$field->options()"
                                :disabled="! $this->canUpdate"
                            />
                        @elseif ($field->isEncrypted())
                            <x-input
                                :id="$inputId"
                                :name="$statePath"
                                wire:model="{{ $statePath }}"
                                :label="$field->label()"
                                viewable
                                autocomplete="new-password"
                                :placeholder="$isCleared ? __('system_settings.secret.cleared') : (($this->storedSecrets[$field->value] ?? false) ? __('system_settings.secret.placeholder_set') : __('system_settings.secret.placeholder_unset'))"
                                :disabled="! $this->canUpdate || $isCleared"
                            />

                            @if ($this->canUpdate && ($this->storedSecrets[$field->value] ?? false))
                                @if ($isCleared)
                                    <button type="button" wire:click="undoClearSecret('{{ $field->value }}')" class="cursor-pointer text-xs font-medium text-neutral-500 hover:text-neutral-900 dark:text-neutral-400 dark:hover:text-neutral-100">
                                        {{ __('system_settings.secret.undo') }}
                                    </button>
                                @else
                                    <button type="button" wire:click="clearSecret('{{ $field->value }}')" class="cursor-pointer text-xs font-medium text-red-600 hover:text-red-700 dark:text-red-400 dark:hover:text-red-300">
                                        {{ __('system_settings.secret.clear') }}
                                    </button>
                                @endif
                            @endif
                        @else
                            <x-input
                                :id="$inputId"
                                :name="$statePath"
                                :type="$field->inputType()"
                                wire:model="{{ $statePath }}"
                                :label="$field->label()"
                                :disabled="! $this->canUpdate"
                            />
                        @endif

                        @if ($field->help())
                            <p class="text-xs text-neutral-500 dark:text-neutral-400">{{ $field->help() }}</p>
                        @endif

                        @error($statePath)
                            <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                        @enderror
                    </div>
                @endforeach
            </div>

            @if ($this->canUpdate)
                <x-slot:footer>
                    <x-button type="submit" variant="primary">
                        {{ __('system_settings.save') }}
                    </x-button>
                </x-slot:footer>
            @endif
        </x-card>
    </form>

    @if ($group === 'mail' && $this->canUpdate)
        <form wire:submit="sendTestMail">
            <x-card icon="envelope" :heading="__('system_settings.test_mail.heading')" :description="__('system_settings.test_mail.description')">
                <div class="flex flex-col gap-3 sm:flex-row sm:items-start">
                    <div class="flex-1">
                        <x-input
                            id="test-mail-recipient"
                            name="testMailRecipient"
                            type="email"
                            wire:model="testMailRecipient"
                            :aria-label="__('system_settings.test_mail.recipient')"
                            :placeholder="__('system_settings.test_mail.recipient')"
                        />
                    </div>

                    <x-button type="submit" icon="envelope" wire:loading.attr="disabled" wire:target="sendTestMail">
                        <span wire:loading.remove wire:target="sendTestMail">{{ __('system_settings.test_mail.send') }}</span>
                        <span wire:loading wire:target="sendTestMail">{{ __('system_settings.test_mail.sending') }}</span>
                    </x-button>
                </div>

                @error('testMailRecipient')
                    <p class="mt-3 text-sm break-words text-red-600 dark:text-red-400">{{ $message }}</p>
                @enderror
            </x-card>
        </form>
    @endif
</div>
