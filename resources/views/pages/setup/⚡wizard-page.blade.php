<?php

use App\Actions\CheckSetupStatus;
use App\Actions\CompleteSetup;
use App\Actions\SetupToken;
use App\Concerns\PasswordValidationRules;
use App\Enums\SettingField;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Head\Facades\Head;
use Livewire\Attributes\Layout;
use Livewire\Component;

new #[Layout('layouts::auth', ['width' => 'max-w-2xl'])] class extends Component
{
    use PasswordValidationRules;

    /**
     * The steps in order. The last one only summarizes.
     *
     * @var list<string>
     */
    public const array STEPS = ['account', 'site', 'mail', 'sending', 'summary'];

    public string $step = 'account';

    public string $name = '';

    public string $email = '';

    public string $password = '';

    public string $password_confirmation = '';

    /**
     * The settings' values, keyed by group and key like on the system settings page.
     *
     * @var array<string, array<string, mixed>>
     */
    public array $values = [];

    /**
     * Nothing is stored before the last step, so the wizard's state lives here.
     */
    public function mount(): void
    {
        foreach (SettingField::cases() as $field) {
            $this->values[$field->group()][$field->key()] = match ($field) {
                SettingField::SiteUrl => request()->root(),
                SettingField::MailFromAddress => config('mail.from.address'),
                SettingField::MailFromName => config('mail.from.name'),
                default => $field->isEncrypted() ? '' : $field->default(),
            };
        }

        Head::title(__('setup.meta.title'));
    }

    /**
     * The wizard disappears once the setup is done, also for a page that was open at the time. Its requests need the
     * session the setup token unlocked, like the page itself (see RequireSetupToken).
     */
    public function boot(): void
    {
        abort_if(app(CheckSetupStatus::class)(), 404);
        abort_unless(app(SetupToken::class)->isUnlocked(), 403);
    }

    public function next(): void
    {
        $this->validateStep($this->step);

        $this->step = $this->steps()[min($this->stepNumber(), count($this->steps()) - 1)];
    }

    public function back(): void
    {
        $this->resetValidation();

        $this->step = $this->steps()[max($this->stepNumber() - 2, 0)];
    }

    /**
     * @return list<string>
     */
    public function steps(): array
    {
        return self::STEPS;
    }

    /**
     * The position of the open step, from 1.
     */
    public function stepNumber(): int
    {
        return array_search($this->step, self::STEPS, true) + 1;
    }

    /**
     * The setting groups the step shows.
     *
     * @return list<string>
     */
    public function groupsOf(string $step): array
    {
        return match ($step) {
            'site' => ['site'],
            'mail' => ['mail'],
            'sending' => ['footer', 'sending'],
            default => [],
        };
    }

    /**
     * Create the super admin with every permission, store the settings and sign the new admin in. The inputs are
     * validated again, and the wizard returns to the first step that has an error.
     */
    public function finish(CompleteSetup $completeSetup): void
    {
        foreach (array_slice(self::STEPS, 0, -1) as $step) {
            try {
                $this->validateStep($step);
            } catch (ValidationException $exception) {
                $this->step = $step;

                throw $exception;
            }
        }

        $user = $completeSetup(
            ['name' => $this->name, 'email' => $this->email, 'password' => $this->password],
            $this->settingsToStore(),
        );

        Auth::guard('web')->login($user);
        session()->regenerate();
        session()->flash('status', __('setup.finished'));

        $this->redirectRoute('dashboard');
    }

    private function validateStep(string $step): void
    {
        $this->name = trim($this->name);
        $this->email = mb_strtolower(trim($this->email));

        [$rules, $attributes] = $this->rulesOf($step);

        $this->validate($rules, attributes: $attributes);
    }

    /**
     * @return array{0: array<string, mixed>, 1: array<string, string>}
     */
    private function rulesOf(string $step): array
    {
        if ($step === 'account') {
            return [[
                'name' => ['required', 'string', 'max:255'],
                'email' => ['required', 'string', 'email', 'max:255', Rule::unique(User::class, 'email')],
                'password' => $this->passwordRules(),
            ], [
                'name' => __('setup.account.name'),
                'email' => __('setup.account.email'),
                'password' => __('setup.account.password'),
            ]];
        }

        $rules = [];
        $attributes = [];

        foreach ($this->fieldsOf($step) as $field) {
            $statePath = "values.{$field->group()}.{$field->key()}";

            $rules[$statePath] = match ($field) {
                SettingField::MailFromAddress => ['required', 'email', 'max:255'],
                SettingField::MailFromName => ['required', 'string', 'max:255'],
                default => $field->rules(),
            };
            $attributes[$statePath] = $field->label();
        }

        return [$rules, $attributes];
    }

    /**
     * @return list<SettingField>
     */
    public function fieldsOf(string $step): array
    {
        return array_merge(...array_map(fn (string $group): array => SettingField::grouped()[$group], $this->groupsOf($step)));
    }

    /**
     * The normalized values to store. Without an SMTP host the other SMTP settings are left out, so the .env
     * configuration stays in force; the sender is always stored.
     *
     * @return array<string, mixed>
     */
    private function settingsToStore(): array
    {
        $hasSmtpHost = ! is_null(SettingField::MailHost->normalize($this->values['mail']['host'] ?? null));
        $smtpFields = [SettingField::MailHost, SettingField::MailPort, SettingField::MailEncryption, SettingField::MailUsername, SettingField::MailPassword];

        $settings = [];

        foreach (self::STEPS as $step) {
            foreach ($this->fieldsOf($step) as $field) {
                if (! $hasSmtpHost && in_array($field, $smtpFields, true)) {
                    continue;
                }

                $value = $field->normalize($this->values[$field->group()][$field->key()] ?? null);

                if ($field->isEncrypted() && is_null($value)) {
                    continue;
                }

                $settings[$field->value] = $value;
            }
        }

        return $settings;
    }
};
?>

<div class="flex flex-col gap-6">
    <div class="flex w-full flex-col text-center">
        <h1 class="text-2xl font-medium text-neutral-900 dark:text-white">{{ __('setup.heading') }}</h1>
        <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">{{ __('setup.subheading') }}</p>
    </div>

    <nav aria-label="{{ __('setup.progress', ['current' => $this->stepNumber(), 'total' => count($this->steps())]) }}">
        <ol class="flex items-center justify-between gap-2">
            @foreach ($this->steps() as $index => $stepName)
                @php
                    $isCurrent = $stepName === $step;
                    $isDone = $index + 1 < $this->stepNumber();
                @endphp

                <li wire:key="progress-{{ $stepName }}" class="flex flex-1 flex-col items-center gap-1.5 text-center" @if ($isCurrent) aria-current="step" @endif>
                    <span @class([
                        'flex size-8 items-center justify-center rounded-full border text-sm font-medium',
                        'border-accent bg-accent text-accent-foreground' => $isCurrent || $isDone,
                        'border-neutral-300 text-neutral-500 dark:border-neutral-700 dark:text-neutral-400' => ! $isCurrent && ! $isDone,
                    ])>
                        @if ($isDone)
                            <x-icon.check class="size-4" />
                        @else
                            {{ $index + 1 }}
                        @endif
                    </span>
                    <span @class([
                        'hidden text-xs sm:block',
                        'font-medium text-neutral-900 dark:text-neutral-100' => $isCurrent,
                        'text-neutral-500 dark:text-neutral-400' => ! $isCurrent,
                    ])>{{ __('setup.steps.'.$stepName) }}</span>
                </li>
            @endforeach
        </ol>
    </nav>

    <form wire:submit="{{ $step === 'summary' ? 'finish' : 'next' }}" class="flex flex-col gap-6" data-test="setup-step-{{ $step }}">
        @if ($step === 'account')
            <x-card :heading="__('setup.account.heading')" :description="__('setup.account.description')">
                <div class="grid gap-5 sm:grid-cols-2">
                    <div class="space-y-2">
                        <x-input id="setup-name" name="name" wire:model="name" :label="__('setup.account.name')" autocomplete="name" required autofocus />
                        @error('name')
                            <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                        @enderror
                    </div>

                    <div class="space-y-2">
                        <x-input id="setup-email" name="email" type="email" wire:model="email" :label="__('setup.account.email')" autocomplete="email" required />
                        @error('email')
                            <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                        @enderror
                    </div>

                    <div class="space-y-2">
                        <x-input id="setup-password" name="password" wire:model="password" :label="__('setup.account.password')" autocomplete="new-password" required viewable passwordrules="{{ \Illuminate\Validation\Rules\Password::defaults()->toPasswordRulesString() }}" />
                        @error('password')
                            <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                        @enderror
                    </div>

                    <div class="space-y-2">
                        <x-input id="setup-password-confirmation" name="password_confirmation" wire:model="password_confirmation" :label="__('setup.account.password_confirmation')" autocomplete="new-password" required viewable />
                    </div>
                </div>
            </x-card>
        @elseif ($step === 'summary')
            <x-card :heading="__('setup.summary.heading')" :description="__('setup.summary.description')">
                <dl class="grid gap-x-6 gap-y-3 text-sm sm:grid-cols-[minmax(0,12rem)_1fr]">
                    <dt class="text-neutral-500 dark:text-neutral-400">{{ __('setup.summary.admin') }}</dt>
                    <dd class="text-neutral-900 dark:text-neutral-100">{{ $name }} &lt;{{ $email }}&gt;</dd>

                    @foreach (['site', 'mail', 'sending'] as $summaryStep)
                        @foreach ($this->fieldsOf($summaryStep) as $field)
                            @continue($field->isEncrypted())

                            <dt class="text-neutral-500 dark:text-neutral-400">{{ $field->label() }}</dt>
                            <dd class="break-words whitespace-pre-line text-neutral-900 dark:text-neutral-100">
                                @if (filled($values[$field->group()][$field->key()] ?? null))
                                    {{ $values[$field->group()][$field->key()] }}
                                @elseif ($field === \App\Enums\SettingField::MailHost)
                                    {{ __('setup.summary.env_mail') }}
                                @else
                                    <span class="text-neutral-400 dark:text-neutral-500">{{ __('setup.summary.not_set') }}</span>
                                @endif
                            </dd>
                        @endforeach
                    @endforeach
                </dl>

                <p class="mt-5 text-xs text-neutral-500 dark:text-neutral-400">{{ __('setup.summary.once') }}</p>
            </x-card>
        @else
            @foreach ($this->groupsOf($step) as $group)
                <x-card wire:key="card-{{ $group }}" :heading="$loop->first ? __('setup.'.$step.'.heading') : __('system_settings.groups.'.$group.'.label')" :description="$loop->first ? __('setup.'.$step.'.description') : null">
                    <div class="grid gap-5 sm:grid-cols-2">
                        @foreach (\App\Enums\SettingField::grouped()[$group] as $field)
                            @php
                                $statePath = "values.{$field->group()}.{$field->key()}";
                                $inputId = 'setup-'.str_replace(['.', '_'], '-', $field->value);
                                $help = $field === \App\Enums\SettingField::MailHost ? __('setup.mail.host_help') : $field->help();
                            @endphp

                            <div wire:key="field-{{ $field->value }}" class="space-y-2">
                                @if ($field->inputType() === 'select')
                                    <x-select :id="$inputId" :name="$statePath" wire:model="{{ $statePath }}" :label="$field->label()" :options="$field->options()" />
                                @elseif ($field->inputType() === 'textarea')
                                    <label for="{{ $inputId }}" class="mb-2 block text-sm font-medium text-neutral-900 dark:text-neutral-100">{{ $field->label() }}</label>
                                    <textarea
                                        id="{{ $inputId }}"
                                        name="{{ $statePath }}"
                                        rows="3"
                                        wire:model="{{ $statePath }}"
                                        class="block w-full rounded-lg border border-neutral-200 bg-transparent px-4 py-3 text-sm text-neutral-900 placeholder:text-neutral-400 focus:border-accent focus:ring-1 focus:ring-accent focus:outline-hidden dark:border-neutral-700 dark:text-neutral-100 dark:placeholder:text-neutral-600"
                                    ></textarea>
                                @elseif ($field->isEncrypted())
                                    <x-input :id="$inputId" :name="$statePath" wire:model="{{ $statePath }}" :label="$field->label()" viewable autocomplete="new-password" />
                                @else
                                    <x-input :id="$inputId" :name="$statePath" :type="$field->inputType()" wire:model="{{ $statePath }}" :label="$field->label()" />
                                @endif

                                @if ($help)
                                    <p class="text-xs text-neutral-500 dark:text-neutral-400">{{ $help }}</p>
                                @endif

                                @error($statePath)
                                    <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                                @enderror
                            </div>
                        @endforeach
                    </div>
                </x-card>
            @endforeach
        @endif

        <div class="flex items-center justify-between gap-3">
            @if ($this->stepNumber() > 1)
                <x-button type="button" variant="ghost" icon="arrow-left" wire:click="back" data-test="setup-back">
                    {{ __('setup.back') }}
                </x-button>
            @else
                <span></span>
            @endif

            @if ($step === 'summary')
                <x-button type="submit" variant="primary" icon="check" wire:loading.attr="disabled" wire:target="finish" data-test="setup-finish">
                    {{ __('setup.finish') }}
                </x-button>
            @else
                <x-button type="submit" variant="primary" icon-trailing="arrow-right" wire:loading.attr="disabled" wire:target="next" data-test="setup-next">
                    {{ __('setup.next') }}
                </x-button>
            @endif
        </div>
    </form>
</div>
