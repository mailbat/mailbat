<?php

use App\Enums\Permission;
use App\Livewire\Toast;
use App\Mail\TestMail;
use App\Models\Sender;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Validation\Rule;
use Laravel\Head\Facades\Head;
use Livewire\Component;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

new class extends Component
{
    /**
     * The edited sender, or null when creating a new one.
     */
    public ?Sender $sender = null;

    public string $name = '';

    public string $host = '';

    public string $port = '';

    public string $encryption = 'tls';

    public string $username = '';

    /**
     * The new password; empty keeps the stored one. The stored one is never sent to the browser.
     */
    public string $password = '';

    public string $fromAddress = '';

    public string $fromName = '';

    public string $perMinute = '';

    public string $perHour = '';

    public bool $isActive = true;

    /**
     * Where the test mail goes; the signed-in user's address by default.
     */
    public string $testMailRecipient = '';

    public function mount(?Sender $sender = null): void
    {
        $this->sender = $sender?->exists ? $sender : null;

        if ($this->sender) {
            $this->name = $this->sender->name;
            $this->host = $this->sender->host;
            $this->port = (string) $this->sender->port;
            $this->encryption = $this->sender->encryption;
            $this->username = (string) $this->sender->username;
            $this->fromAddress = (string) $this->sender->from_address;
            $this->fromName = (string) $this->sender->from_name;
            $this->perMinute = (string) $this->sender->per_minute;
            $this->perHour = (string) $this->sender->per_hour;
            $this->isActive = $this->sender->is_active;
        }

        $this->testMailRecipient = (string) auth()->user()?->email;

        Head::title($this->sender ? __('senders.meta.edit_title') : __('senders.meta.create_title'));
    }

    public function save(): void
    {
        $this->authorize(Permission::SettingsUpdate->value);

        foreach (['name', 'host', 'port', 'username', 'fromAddress', 'fromName', 'perMinute', 'perHour'] as $property) {
            $this->{$property} = trim($this->{$property});
        }

        $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'host' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9.-]+$/'],
            'port' => ['nullable', 'integer', 'between:1,65535'],
            'encryption' => ['required', Rule::in(Sender::ENCRYPTIONS)],
            'username' => ['nullable', 'string', 'max:255'],
            'password' => ['nullable', 'string', 'max:1000'],
            'fromAddress' => ['nullable', 'email', 'max:255'],
            'fromName' => ['nullable', 'string', 'max:255'],
            'perMinute' => ['nullable', 'integer', 'between:1,1000000'],
            'perHour' => ['nullable', 'integer', 'between:1,1000000'],
            'isActive' => ['boolean'],
        ], attributes: [
            'name' => __('senders.form.name'),
            'host' => __('senders.form.host'),
            'port' => __('senders.form.port'),
            'encryption' => __('senders.form.encryption'),
            'username' => __('senders.form.username'),
            'password' => __('senders.form.password'),
            'fromAddress' => __('senders.form.from_address'),
            'fromName' => __('senders.form.from_name'),
            'perMinute' => __('senders.form.per_minute'),
            'perHour' => __('senders.form.per_hour'),
        ]);

        $isNewSender = is_null($this->sender);
        $sender = $this->sender ?? new Sender;
        $sender->fill([
            'name' => $this->name,
            'host' => $this->host,
            'port' => $this->port === '' ? null : (int) $this->port,
            'encryption' => $this->encryption,
            'username' => $this->username === '' ? null : $this->username,
            'from_address' => $this->fromAddress === '' ? null : $this->fromAddress,
            'from_name' => $this->fromName === '' ? null : $this->fromName,
            'per_minute' => $this->perMinute === '' ? null : (int) $this->perMinute,
            'per_hour' => $this->perHour === '' ? null : (int) $this->perHour,
            'is_active' => $this->isActive,
        ]);

        if ($this->password !== '') {
            $sender->password = $this->password;
        }

        $sender->save();
        $this->password = '';

        // Queue workers keep the mailers they built; restarting them makes the queued emails use the new settings.
        Artisan::call('queue:restart');

        Toast::success($isNewSender ? __('senders.messages.created') : __('senders.messages.updated'));

        $this->redirectRoute('senders.edit', $sender, navigate: true);
    }

    /**
     * Send a test mail through the stored settings of the sender, right away, and show the error if sending fails.
     */
    public function sendTestMail(): void
    {
        abort_unless($this->sender, 404);
        $this->authorize(Permission::SettingsUpdate->value);

        $this->validate(
            ['testMailRecipient' => ['required', 'email', 'max:255']],
            attributes: ['testMailRecipient' => __('senders.test_mail.recipient')],
        );

        try {
            $this->sender->mailer()->to($this->testMailRecipient)->send(new TestMail(sentBy: (string) auth()->user()?->name));
        } catch (TransportExceptionInterface $exception) {
            $this->addError('testMailRecipient', __('senders.test_mail.failed', ['error' => $exception->getMessage()]));

            return;
        }

        Toast::success(__('senders.test_mail.sent', ['email' => $this->testMailRecipient]));
    }
};
?>

<div class="flex max-w-3xl flex-col gap-6">
    <div>
        <a href="{{ route('senders.index') }}" wire:navigate class="inline-flex items-center gap-1.5 text-sm text-neutral-500 transition-colors hover:text-neutral-900 dark:text-neutral-400 dark:hover:text-neutral-100">
            <x-icon.arrow-left class="size-4" />
            {{ __('senders.back') }}
        </a>

        <h1 class="mt-4 text-xl font-semibold text-neutral-900 dark:text-neutral-100">
            {{ $sender ? __('senders.meta.edit_title') : __('senders.meta.create_title') }}
        </h1>
    </div>

    <form wire:submit="save" class="flex flex-col gap-6">
        <x-card :heading="__('senders.form.connection')">
            <div class="flex flex-col gap-5">
                <div class="space-y-2">
                    <x-input name="name" wire:model="name" :label="__('senders.form.name')" :placeholder="__('senders.form.name_placeholder')" required autofocus />
                    @error('name')
                        <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </div>

                <div class="grid gap-5 sm:grid-cols-3">
                    <div class="space-y-2 sm:col-span-2">
                        <x-input name="host" wire:model="host" :label="__('senders.form.host')" placeholder="smtp.example.com" class="font-mono" required />
                        @error('host')
                            <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                        @enderror
                    </div>

                    <div class="space-y-2">
                        <x-input type="number" name="port" wire:model="port" :label="__('senders.form.port')" min="1" max="65535" />
                        <p class="text-xs text-neutral-500 dark:text-neutral-400">{{ __('senders.form.port_help') }}</p>
                        @error('port')
                            <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                        @enderror
                    </div>
                </div>

                <x-select name="encryption" wire:model="encryption" :label="__('senders.form.encryption')" :options="__('senders.form.encryptions')" />

                <div class="grid gap-5 sm:grid-cols-2">
                    <div class="space-y-2">
                        <x-input name="username" wire:model="username" :label="__('senders.form.username')" autocomplete="off" />
                        @error('username')
                            <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                        @enderror
                    </div>

                    <div class="space-y-2">
                        <x-input type="password" name="password" wire:model="password" :label="__('senders.form.password')" autocomplete="new-password" viewable />
                        @if ($sender?->password)
                            <p class="text-xs text-neutral-500 dark:text-neutral-400">{{ __('senders.form.password_keep') }}</p>
                        @endif
                        @error('password')
                            <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                        @enderror
                    </div>
                </div>

                <div class="space-y-1.5">
                    <x-checkbox id="is-active" name="isActive" wire:model="isActive" :label="__('senders.form.is_active')" />
                    <p class="ps-8 text-sm text-neutral-500 dark:text-neutral-400">{{ __('senders.form.is_active_help') }}</p>
                </div>
            </div>
        </x-card>

        <x-card :heading="__('senders.form.sender')" :description="__('senders.form.sender_description')">
            <div class="grid gap-5 sm:grid-cols-2">
                <div class="space-y-2">
                    <x-input type="email" name="fromAddress" wire:model="fromAddress" :label="__('senders.form.from_address')" placeholder="news@example.com" />
                    @error('fromAddress')
                        <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </div>

                <div class="space-y-2">
                    <x-input name="fromName" wire:model="fromName" :label="__('senders.form.from_name')" />
                    @error('fromName')
                        <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </div>
            </div>
        </x-card>

        <x-card :heading="__('senders.form.limits')" :description="__('senders.form.limits_description')">
            <div class="grid gap-5 sm:grid-cols-2">
                <div class="space-y-2">
                    <x-input type="number" name="perMinute" wire:model="perMinute" :label="__('senders.form.per_minute')" min="1" />
                    @error('perMinute')
                        <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </div>

                <div class="space-y-2">
                    <x-input type="number" name="perHour" wire:model="perHour" :label="__('senders.form.per_hour')" min="1" />
                    @error('perHour')
                        <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </div>
            </div>
        </x-card>

        @can(\App\Enums\Permission::SettingsUpdate->value)
            <div class="flex justify-end">
                <x-button type="submit" variant="primary">{{ __('senders.form.save') }}</x-button>
            </div>
        @endcan
    </form>

    @if ($sender)
        @can(\App\Enums\Permission::SettingsUpdate->value)
            <x-card icon="paper-airplane" :heading="__('senders.test_mail.heading')" :description="__('senders.test_mail.description')">
                <form wire:submit="sendTestMail" class="flex flex-col gap-3 sm:flex-row sm:items-end">
                    <div class="min-w-0 flex-1">
                        <x-input type="email" name="testMailRecipient" wire:model="testMailRecipient" :label="__('senders.test_mail.recipient')" required />
                    </div>
                    <x-button type="submit" icon="paper-airplane" wire:loading.attr="disabled" wire:target="sendTestMail" data-test="send-sender-test-mail">{{ __('senders.test_mail.send') }}</x-button>
                </form>
                @error('testMailRecipient')
                    <p class="mt-3 text-sm break-words text-red-600 dark:text-red-400">{{ $message }}</p>
                @enderror
            </x-card>
        @endcan
    @endif
</div>
