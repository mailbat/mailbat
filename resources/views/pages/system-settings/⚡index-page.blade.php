<?php

use App\Actions\BounceMailbox\CheckBounceMailbox;
use App\Actions\BounceMailbox\OpenBounceMailbox;
use App\Actions\MediaStorage;
use App\Actions\OffsiteStorage;
use App\Actions\CheckSenderDomain;
use App\Actions\ListBackups;
use App\Enums\BounceProvider;
use App\Enums\LogoVariant;
use App\Enums\Permission;
use App\Enums\SettingField;
use App\Livewire\Toast;
use App\Mail\TestMail;
use App\Models\EmailImage;
use App\Models\Setting;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Laravel\Head\Facades\Head;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

new class extends Component
{
    use WithFileUploads;

    /**
     * The logos being uploaded, keyed by their variant. Stored and cleared as soon as they arrive.
     *
     * @var array<string, TemporaryUploadedFile|null>
     */
    public array $logoUploads = [];

    /**
     * The largest logo that may be uploaded, in kilobytes.
     */
    public const int LOGO_MAX_KILOBYTES = 2048;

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

    /**
     * The DKIM selector the sender domain check looks for; empty: the common ones are tried.
     */
    public string $dkimSelector = '';

    /**
     * The result of the last sender domain check, see CheckSenderDomain.
     *
     * @var array{domain: string, spf: array{status: string, record: string|null, message: string}, dkim: array{status: string, record: string|null, message: string}, dmarc: array{status: string, record: string|null, message: string}}|null
     */
    public ?array $domainCheck = null;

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

    /**
     * The backups on the server, newest first.
     *
     * @return list<array{name: string, size: int, created_at: \Illuminate\Support\Carbon}>
     */
    #[Computed]
    public function backups(): array
    {
        return app(ListBackups::class)();
    }

    /**
     * The bounce webhook address of each provider. They carry a secret token, so only those who may edit the
     * settings see them.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function bounceWebhookUrls(): array
    {
        if (! $this->canUpdate) {
            return [];
        }

        $webhookUrls = [];

        foreach (BounceProvider::webhookProviders() as $provider) {
            $webhookUrls[$provider->value] = $provider->webhookUrl();
        }

        return $webhookUrls;
    }

    /**
     * The outcome of the last copy of a backup to the offsite storage, if there was one.
     *
     * @return array{uploaded_at: string, name: string|null, error: string|null}|null
     */
    #[Computed]
    public function lastOffsiteUpload(): ?array
    {
        return OffsiteStorage::lastUpload();
    }

    /**
     * Try the connection to the S3-compatible storage with the settings saved.
     */
    public function checkOffsiteStorage(OffsiteStorage $offsiteStorage): void
    {
        $this->authorize(Permission::SettingsUpdate->value);

        $error = $offsiteStorage->check();

        if (is_null($error)) {
            Toast::success(__('system_settings.offsite.check_succeeded'));
        } else {
            Toast::danger(__('system_settings.offsite.check_failed', ['error' => $error]));
        }
    }

    /**
     * Try the storage of the image library: store a file and load it from its public address.
     */
    public function checkMediaStorage(MediaStorage $mediaStorage): void
    {
        $this->authorize(Permission::SettingsUpdate->value);

        $error = $mediaStorage->check();

        if (is_null($error)) {
            Toast::success(__('system_settings.media.check_succeeded'));
        } else {
            Toast::danger(__('system_settings.media.check_failed', ['error' => $error]));
        }
    }

    /**
     * The outcome of the last check of the bounce mailbox, if it was checked.
     *
     * @return array{checked_at: string, messages: int, bounces: int, error: string|null}|null
     */
    #[Computed]
    public function lastBounceMailboxCheck(): ?array
    {
        return CheckBounceMailbox::lastCheck();
    }

    /**
     * Check the bounce mailbox right away, e.g. to try the settings just saved.
     */
    public function checkBounceMailbox(CheckBounceMailbox $checkBounceMailbox): void
    {
        $this->authorize(Permission::SettingsUpdate->value);

        if (! OpenBounceMailbox::isConfigured()) {
            Toast::danger(__('bounces.mailbox.not_configured'));

            return;
        }

        $result = $checkBounceMailbox();
        unset($this->lastBounceMailboxCheck);

        if (is_null($result['error'])) {
            Toast::success(__('bounces.mailbox.checked', ['messages' => $result['messages'], 'bounces' => $result['bounces']]));
        } else {
            Toast::danger(__('bounces.mailbox.failed'));
        }
    }

    /**
     * Give the webhook addresses a new token, e.g. when one got out: the old addresses stop working.
     */
    public function regenerateWebhookToken(): void
    {
        $this->authorize(Permission::SettingsUpdate->value);

        BounceProvider::regenerateWebhookToken();
        unset($this->bounceWebhookUrls);

        Toast::success(__('bounces.webhooks.regenerated'));
    }

    /**
     * The domain of the sender address the mail goes out from, if one is set.
     */
    #[Computed]
    public function senderDomain(): ?string
    {
        $fromAddress = (string) (Setting::getValue(SettingField::MailFromAddress->value) ?? config('mail.from.address'));

        return str_contains($fromAddress, '@') ? mb_strtolower(substr($fromAddress, strrpos($fromAddress, '@') + 1)) : null;
    }

    /**
     * Look up the SPF, DKIM and DMARC records of the sender domain.
     */
    public function checkSenderDomain(CheckSenderDomain $checkSenderDomain): void
    {
        $this->authorize(Permission::SettingsView->value);

        $this->validate(
            ['dkimSelector' => ['nullable', 'string', 'max:63', 'regex:/^[A-Za-z0-9]([A-Za-z0-9._-]*[A-Za-z0-9])?$/']],
            attributes: ['dkimSelector' => __('sender_domain.dkim_selector')],
        );

        $domain = $this->senderDomain;

        if (is_null($domain)) {
            return;
        }

        $this->domainCheck = $checkSenderDomain($domain, $this->dkimSelector);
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

        Toast::success(__('system_settings.test_mail.sent', ['email' => $this->testMailRecipient]));
    }

    /**
     * Save the settings of the open group.
     */
    /**
     * The address of each uploaded logo by variant; null where there is none (the dark one does not stand in for
     * itself with the light one here).
     *
     * @return array<string, string|null>
     */
    #[Computed]
    public function logos(): array
    {
        $logos = [];

        foreach (LogoVariant::cases() as $variant) {
            $logos[$variant->value] = Setting::hasLogo($variant) ? Setting::logoUrl($variant) : null;
        }

        return $logos;
    }

    /**
     * A logo arrived: it is stored on the public disk at once, in place of the one before.
     */
    public function updatedLogoUploads(mixed $file, string $variantValue): void
    {
        $this->authorize(Permission::SettingsUpdate->value);

        $variant = LogoVariant::tryFrom($variantValue);

        if (is_null($variant)) {
            unset($this->logoUploads[$variantValue]);

            return;
        }

        $this->validate([
            "logoUploads.$variantValue" => ['required', 'image', 'mimes:'.implode(',', EmailImage::TYPES), 'max:'.self::LOGO_MAX_KILOBYTES],
        ], attributes: [
            "logoUploads.$variantValue" => $variant->label(),
        ]);

        Setting::storeLogo($variant, $this->logoUploads[$variantValue]);

        unset($this->logoUploads[$variantValue], $this->logos);
        Toast::success(__('system_settings.logo.messages.uploaded'));
    }

    public function removeLogo(string $variantValue): void
    {
        $this->authorize(Permission::SettingsUpdate->value);

        $variant = LogoVariant::tryFrom($variantValue);

        if (is_null($variant)) {
            return;
        }

        Setting::removeLogo($variant);

        unset($this->logos);
        Toast::success(__('system_settings.logo.messages.removed'));
    }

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

        Toast::success(__('system_settings.saved'));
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
                        @elseif ($field->inputType() === 'textarea')
                            <label for="{{ $inputId }}" class="mb-2 block text-sm font-medium text-neutral-900 dark:text-neutral-100">{{ $field->label() }}</label>
                            <textarea
                                id="{{ $inputId }}"
                                name="{{ $statePath }}"
                                rows="3"
                                wire:model="{{ $statePath }}"
                                @disabled(! $this->canUpdate)
                                class="block w-full rounded-lg border border-neutral-200 bg-transparent px-4 py-3 text-sm text-neutral-900 placeholder:text-neutral-400 focus:border-accent focus:ring-1 focus:ring-accent focus:outline-hidden disabled:cursor-not-allowed disabled:opacity-50 dark:border-neutral-700 dark:text-neutral-100 dark:placeholder:text-neutral-600"
                            ></textarea>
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

    @if ($group === 'site')
        @php
            $logoAccept = implode(',', array_map(fn (string $type): string => '.'.$type, \App\Models\EmailImage::TYPES));
        @endphp
        <x-card icon="photo" :heading="__('system_settings.logo.heading')" :description="__('system_settings.logo.description')" data-test="logo-card">
            <div class="grid gap-5 sm:grid-cols-2">
                @foreach (\App\Enums\LogoVariant::cases() as $variant)
                    @php
                        $logoUrl = $this->logos[$variant->value];
                    @endphp
                    <div wire:key="logo-{{ $variant->value }}" class="flex flex-col gap-3" x-data="{ uploading: false }" x-on:livewire-upload-start="uploading = true" x-on:livewire-upload-finish="uploading = false" x-on:livewire-upload-error="uploading = false">
                        <div>
                            <p class="text-sm font-medium text-neutral-900 dark:text-neutral-100">{{ $variant->label() }}</p>
                            <p class="text-xs text-neutral-500 dark:text-neutral-400">{{ $variant->description() }}</p>
                        </div>

                        {{-- Each logo on the background it is meant for --}}
                        <div @class([
                            'flex h-28 items-center justify-center rounded-lg border p-4',
                            'border-neutral-200 bg-white' => $variant === \App\Enums\LogoVariant::Light,
                            'border-neutral-700 bg-neutral-900' => $variant === \App\Enums\LogoVariant::Dark,
                        ])>
                            @if ($logoUrl)
                                <img src="{{ $logoUrl }}" alt="{{ $variant->label() }}" class="max-h-full max-w-full object-contain" data-test="logo-{{ $variant->value }}">
                            @else
                                <span @class(['text-sm', 'text-neutral-400' => $variant === \App\Enums\LogoVariant::Light, 'text-neutral-500' => $variant === \App\Enums\LogoVariant::Dark])>{{ __('system_settings.logo.none') }}</span>
                            @endif
                        </div>

                        @if ($this->canUpdate)
                            <input type="file" x-ref="logoFile" wire:model="logoUploads.{{ $variant->value }}" accept="{{ $logoAccept }}" class="hidden">
                            <div class="flex flex-wrap items-center gap-2">
                                <x-button size="sm" icon="arrow-up-tray" type="button" x-on:click="$refs.logoFile.click()" x-bind:disabled="uploading">
                                    {{ $logoUrl ? __('system_settings.logo.replace') : __('system_settings.logo.upload') }}
                                </x-button>
                                @if ($logoUrl)
                                    <x-button size="sm" variant="ghost" icon="trash" type="button" class="text-red-600! hover:bg-red-50! dark:text-red-400! dark:hover:bg-red-500/10!" wire:click="removeLogo('{{ $variant->value }}')" data-test="remove-logo-{{ $variant->value }}">
                                        {{ __('system_settings.logo.remove') }}
                                    </x-button>
                                @endif
                                <span x-show="uploading" x-cloak class="text-xs text-accent-content">{{ __('system_settings.logo.uploading') }}</span>
                            </div>
                        @endif

                        @error('logoUploads.'.$variant->value)
                            <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                        @enderror

                        <p class="text-xs text-neutral-500 dark:text-neutral-400">
                            {{ __('system_settings.logo.tag_help') }}
                            <code class="rounded bg-neutral-100 px-1 py-0.5 font-mono text-neutral-700 dark:bg-white/10 dark:text-neutral-300">{{ \App\Mail\MergeTags::tag($variant->mergeTagKey()) }}</code>
                        </p>
                    </div>
                @endforeach
            </div>

            <p class="mt-5 border-t border-neutral-200 pt-4 text-xs text-neutral-500 dark:border-neutral-800 dark:text-neutral-400">
                {{ __('system_settings.logo.usage_help', ['types' => 'JPG, PNG, GIF, WebP', 'size' => $this::LOGO_MAX_KILOBYTES / 1024]) }}
            </p>
        </x-card>
    @endif

    @if ($group === 'backups')
        <x-card icon="arrow-down-tray" :heading="__('system_settings.backups.heading')" :description="__('system_settings.backups.description')" data-test="backups-card">
            <x-table>
                <x-table.columns>
                    <x-table.column>{{ __('system_settings.backups.columns.name') }}</x-table.column>
                    <x-table.column>{{ __('system_settings.backups.columns.created_at') }}</x-table.column>
                    <x-table.column align="end">{{ __('system_settings.backups.columns.size') }}</x-table.column>
                </x-table.columns>

                <x-table.rows>
                    @forelse ($this->backups as $backup)
                        <x-table.row :key="$backup['name']">
                            <x-table.cell variant="strong" class="font-mono text-xs">{{ $backup['name'] }}</x-table.cell>
                            <x-table.cell>{{ $backup['created_at']->translatedFormat(__('formats.datetime')) }}</x-table.cell>
                            <x-table.cell align="end" class="tabular-nums">{{ \Illuminate\Support\Number::fileSize($backup['size'], precision: 1) }}</x-table.cell>
                        </x-table.row>
                    @empty
                        <x-table.empty colspan="3">{{ __('system_settings.backups.empty') }}</x-table.empty>
                    @endforelse
                </x-table.rows>
            </x-table>

            <x-slot:footer>
                <p class="text-xs text-neutral-500 dark:text-neutral-400">{{ __('system_settings.backups.restore_help') }}</p>
            </x-slot:footer>
        </x-card>

        @if (\App\Actions\OffsiteStorage::copiesBackups())
            @php
                $lastOffsiteUpload = $this->lastOffsiteUpload;
            @endphp
            <x-card icon="server-stack" :heading="__('system_settings.offsite.heading')" :description="__('system_settings.offsite.description', ['keep' => \App\Models\Setting::getValue(\App\Enums\SettingField::BackupsOffsiteKeep->value, \App\Enums\SettingField::BackupsOffsiteKeep->default())])" data-test="offsite-card">
                <div class="text-sm">
                    @if (is_null($lastOffsiteUpload))
                        <p class="text-neutral-500 dark:text-neutral-400">{{ __('system_settings.offsite.never') }}</p>
                    @elseif ($lastOffsiteUpload['error'])
                        <p class="break-words text-red-600 dark:text-red-400" data-test="offsite-error">{{ __('system_settings.offsite.last_failed', ['date' => \Illuminate\Support\Carbon::parse($lastOffsiteUpload['uploaded_at'])->translatedFormat(__('formats.datetime')), 'name' => $lastOffsiteUpload['name'], 'error' => $lastOffsiteUpload['error']]) }}</p>
                    @else
                        <p class="text-neutral-900 dark:text-neutral-100" data-test="offsite-last-upload">{{ __('system_settings.offsite.last_upload', ['date' => \Illuminate\Support\Carbon::parse($lastOffsiteUpload['uploaded_at'])->translatedFormat(__('formats.datetime')), 'name' => $lastOffsiteUpload['name']]) }}</p>
                    @endif
                </div>
            </x-card>
        @else
            <div class="flex items-start gap-3 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-300" role="alert" data-test="offsite-warning">
                <x-icon.exclamation-triangle class="mt-0.5 size-5 shrink-0" />
                <p>{{ __('system_settings.offsite.warning') }}</p>
            </div>
        @endif
    @endif

    @if ($group === 'media')
        @if (\App\Enums\SettingField::MediaStorage->default() !== \App\Models\Setting::getValue(\App\Enums\SettingField::MediaStorage->value, \App\Enums\SettingField::MediaStorage->default()) && ! \App\Actions\OffsiteStorage::isConfigured())
            <div class="flex items-start gap-3 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-300" role="alert" data-test="media-not-configured">
                <x-icon.exclamation-triangle class="mt-0.5 size-5 shrink-0" />
                <p>{{ __('system_settings.media.not_configured') }}</p>
            </div>
        @endif

        @if ($this->canUpdate)
            <x-card icon="photo" :heading="__('system_settings.media.check_heading')" :description="__('system_settings.media.check_description')" data-test="media-check-card">
                <x-slot:footer>
                    <x-button size="sm" icon="arrow-path" class="shrink-0 whitespace-nowrap" wire:click="checkMediaStorage" wire:loading.attr="disabled" wire:target="checkMediaStorage" data-test="check-media">
                        {{ __('system_settings.media.check') }}
                    </x-button>
                </x-slot:footer>
            </x-card>
        @endif
    @endif

    @if ($group === 'storage' && $this->canUpdate)
        <x-card icon="server-stack" :heading="__('system_settings.offsite.check_heading')" :description="__('system_settings.offsite.check_description')" data-test="storage-check-card">
            <x-slot:footer>
                <x-button size="sm" icon="arrow-path" class="shrink-0 whitespace-nowrap" wire:click="checkOffsiteStorage" wire:loading.attr="disabled" wire:target="checkOffsiteStorage" data-test="check-storage">
                    {{ __('system_settings.offsite.check') }}
                </x-button>
            </x-slot:footer>
        </x-card>
    @endif

    @if ($group === 'bounces' && $this->canUpdate)
        @php
            $lastCheck = $this->lastBounceMailboxCheck;
        @endphp
        <x-card icon="inbox" :heading="__('bounces.mailbox.heading')" :description="__('bounces.mailbox.description')" data-test="bounce-mailbox-card">
            <div class="flex flex-col gap-2 text-sm">
                @if (! \App\Actions\BounceMailbox\OpenBounceMailbox::isConfigured())
                    <p class="text-neutral-500 dark:text-neutral-400">{{ __('bounces.mailbox.not_configured') }}</p>
                @elseif (is_null($lastCheck))
                    <p class="text-neutral-500 dark:text-neutral-400">{{ __('bounces.mailbox.never') }}</p>
                @else
                    <p class="text-neutral-900 dark:text-neutral-100">{{ __('bounces.mailbox.last_check', ['date' => \Illuminate\Support\Carbon::parse($lastCheck['checked_at'])->translatedFormat(__('formats.datetime')), 'messages' => $lastCheck['messages'], 'bounces' => $lastCheck['bounces']]) }}</p>
                    @if ($lastCheck['error'])
                        <p class="break-words text-red-600 dark:text-red-400" data-test="bounce-mailbox-error">{{ __('bounces.mailbox.last_error', ['error' => $lastCheck['error']]) }}</p>
                    @endif
                @endif
            </div>

            <x-slot:footer>
                <p class="me-auto text-xs text-neutral-500 dark:text-neutral-400">{{ __('bounces.mailbox.schedule') }}</p>

                <x-button size="sm" icon="arrow-path" class="shrink-0 whitespace-nowrap" wire:click="checkBounceMailbox" wire:loading.attr="disabled" wire:target="checkBounceMailbox" data-test="check-bounce-mailbox">
                    {{ __('bounces.mailbox.check_now') }}
                </x-button>
            </x-slot:footer>
        </x-card>

        <x-card icon="arrow-uturn-left" :heading="__('bounces.webhooks.heading')" :description="__('bounces.webhooks.description')" data-test="bounce-webhooks-card">
            <div class="flex flex-col divide-y divide-neutral-200 dark:divide-neutral-800">
                @foreach (\App\Enums\BounceProvider::webhookProviders() as $provider)
                    <div wire:key="webhook-{{ $provider->value }}" class="flex flex-col gap-2 py-4 first:pt-0 last:pb-0" x-data="{ copied: false, webhookUrl: @js($this->bounceWebhookUrls[$provider->value]) }">
                        <div>
                            <p class="text-sm font-medium text-neutral-900 dark:text-neutral-100">{{ $provider->label() }}</p>
                            <p class="mt-0.5 text-xs text-neutral-500 dark:text-neutral-400">{{ __('bounces.webhooks.setup.'.$provider->value) }}</p>
                        </div>

                        <div class="flex flex-col gap-2 sm:flex-row sm:items-center">
                            <div class="min-w-0 flex-1">
                                <x-input :name="'webhook-url-'.$provider->value" :value="$this->bounceWebhookUrls[$provider->value]" readonly x-on:focus="$el.select()" class="font-mono text-xs" :aria-label="__('bounces.webhooks.url', ['provider' => $provider->label()])" />
                            </div>

                            <x-button size="sm" icon="document-duplicate" x-on:click="navigator.clipboard.writeText(webhookUrl).then(() => { copied = true; setTimeout(() => copied = false, 1500) })" data-test="copy-webhook-url">
                                <span x-show="! copied">{{ __('bounces.webhooks.copy') }}</span>
                                <span x-show="copied" x-cloak>{{ __('bounces.webhooks.copied') }}</span>
                            </x-button>
                        </div>
                    </div>
                @endforeach
            </div>

            <x-slot:footer>
                <p class="me-auto text-xs text-neutral-500 dark:text-neutral-400">{{ __('bounces.webhooks.rules', ['limit' => \App\Models\Subscriber::SOFT_BOUNCE_LIMIT]) }}</p>

                <x-button size="sm" variant="ghost" icon="arrow-path" class="shrink-0 whitespace-nowrap" x-on:click="$dispatch('open-modal', 'regenerate-webhook-token')">
                    {{ __('bounces.webhooks.regenerate') }}
                </x-button>
            </x-slot:footer>
        </x-card>

        <x-modal.confirm
            name="regenerate-webhook-token"
            action="regenerateWebhookToken"
            :heading="__('bounces.webhooks.regenerate_heading')"
            :confirm-label="__('bounces.webhooks.regenerate')"
        >
            {{ __('bounces.webhooks.regenerate_message') }}
        </x-modal.confirm>
    @endif

    @if ($group === 'mail')
        <x-card icon="shield-check" :heading="__('sender_domain.heading')" :description="__('sender_domain.description')" data-test="sender-domain-card">
            <div class="flex flex-col gap-5">
                @if (is_null($this->senderDomain))
                    <p class="text-sm text-neutral-600 dark:text-neutral-400">{{ __('sender_domain.no_sender') }}</p>
                @else
                    <form wire:submit="checkSenderDomain" class="flex flex-col gap-3 sm:flex-row sm:items-end">
                        <div class="flex-1">
                            <x-input
                                id="dkim-selector"
                                name="dkimSelector"
                                wire:model="dkimSelector"
                                :label="__('sender_domain.dkim_selector')"
                                :placeholder="__('sender_domain.dkim_selector_placeholder')"
                            />
                        </div>

                        <x-button type="submit" icon="magnifying-glass" wire:loading.attr="disabled" wire:target="checkSenderDomain">
                            <span wire:loading.remove wire:target="checkSenderDomain">{{ __('sender_domain.check', ['domain' => $this->senderDomain]) }}</span>
                            <span wire:loading wire:target="checkSenderDomain">{{ __('sender_domain.checking') }}</span>
                        </x-button>
                    </form>

                    @error('dkimSelector')
                        <p class="-mt-3 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror

                    @if ($domainCheck)
                        <ul class="flex flex-col divide-y divide-neutral-200 rounded-lg border border-neutral-200 dark:divide-neutral-800 dark:border-neutral-800" data-test="domain-check-results">
                            @foreach (['spf', 'dkim', 'dmarc'] as $recordType)
                                @php
                                    $check = $domainCheck[$recordType];
                                @endphp
                                @php
                                    $status = \App\Enums\DnsCheckStatus::from($check['status']);
                                @endphp
                                <li wire:key="check-{{ $recordType }}" class="flex flex-col gap-2 p-4">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <span class="text-sm font-semibold text-neutral-900 dark:text-neutral-100">{{ strtoupper($recordType) }}</span>
                                        <x-badge :color="$status->color()">{{ $status->label() }}</x-badge>
                                    </div>
                                    <p class="text-sm text-neutral-600 dark:text-neutral-400">{{ $check['message'] }}</p>
                                    @if ($check['record'])
                                        <code class="block rounded-md bg-neutral-100 px-3 py-2 font-mono text-xs break-all whitespace-pre-wrap text-neutral-700 dark:bg-white/5 dark:text-neutral-300">{{ $check['record'] }}</code>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    @endif
                @endif

                <div class="flex flex-col gap-4 text-sm text-neutral-600 dark:text-neutral-400">
                    @php
                        $exampleDomain = $this->senderDomain ?? 'example.com';
                    @endphp

                    @foreach (['spf', 'dkim', 'dmarc'] as $recordType)
                        <details wire:key="guide-{{ $recordType }}" class="group rounded-lg border border-neutral-200 dark:border-neutral-800">
                            <summary class="flex cursor-pointer list-none items-center justify-between gap-3 px-4 py-3 font-medium text-neutral-900 dark:text-neutral-100">
                                {{ __('sender_domain.guide.'.$recordType.'.heading') }}
                                <x-icon.chevron-down class="size-4 shrink-0 text-neutral-500 transition-transform group-open:rotate-180" />
                            </summary>

                            <div class="flex flex-col gap-3 border-t border-neutral-200 px-4 py-3 dark:border-neutral-800">
                                <p>{{ __('sender_domain.guide.'.$recordType.'.what') }}</p>

                                <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 text-xs">
                                    <dt class="font-medium text-neutral-500">{{ __('sender_domain.guide.type') }}</dt>
                                    <dd class="font-mono">{{ __('sender_domain.guide.'.$recordType.'.type') }}</dd>
                                    <dt class="font-medium text-neutral-500">{{ __('sender_domain.guide.name') }}</dt>
                                    <dd class="font-mono break-all">{{ __('sender_domain.guide.'.$recordType.'.name', ['domain' => $exampleDomain]) }}</dd>
                                    <dt class="font-medium text-neutral-500">{{ __('sender_domain.guide.value') }}</dt>
                                    <dd class="font-mono break-all">{{ __('sender_domain.guide.'.$recordType.'.value', ['domain' => $exampleDomain]) }}</dd>
                                </dl>

                                @if ($recordType === 'spf')
                                    <ul class="list-disc space-y-0.5 ps-5 text-xs">
                                        @foreach (__('sender_domain.guide.spf.includes') as $provider => $include)
                                            <li><span class="font-medium">{{ $provider }}:</span> <code class="font-mono">{{ $include }}</code></li>
                                        @endforeach
                                    </ul>
                                @endif

                                <p class="text-xs">{{ __('sender_domain.guide.'.$recordType.'.notes') }}</p>
                            </div>
                        </details>
                    @endforeach

                    <p class="text-xs">{{ __('sender_domain.guide.dns_delay') }}</p>
                </div>
            </div>
        </x-card>
    @endif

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
