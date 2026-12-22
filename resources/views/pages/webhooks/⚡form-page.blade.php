<?php

use App\Actions\DispatchWebhooks;
use App\Enums\Permission;
use App\Enums\WebhookEvent;
use App\Livewire\Toast;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use Illuminate\Support\Collection;
use Laravel\Head\Facades\Head;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    /**
     * The edited webhook, or null when creating a new one.
     */
    public ?Webhook $webhook = null;

    public string $name = '';

    public string $url = '';

    /**
     * The WebhookEvent values the webhook is called for.
     *
     * @var list<string>
     */
    public array $events = [];

    public bool $isActive = true;

    public function mount(?Webhook $webhook = null): void
    {
        $this->webhook = $webhook?->exists ? $webhook : null;

        if ($this->webhook) {
            $this->name = $this->webhook->name;
            $this->url = $this->webhook->url;
            $this->events = $this->webhook->events;
            $this->isActive = $this->webhook->is_active;
        }

        Head::title($this->webhook ? __('webhooks.meta.edit_title') : __('webhooks.meta.create_title'));
    }

    /**
     * The latest calls of the webhook, newest first.
     *
     * @return Collection<int, WebhookDelivery>
     */
    #[Computed]
    public function deliveries(): Collection
    {
        return $this->webhook
            ? $this->webhook->deliveries()->latest('id')->limit(20)->get()
            : new Collection;
    }

    public function save(): void
    {
        $this->authorize($this->webhook ? Permission::WebhooksUpdate->value : Permission::WebhooksCreate->value);

        $this->name = trim($this->name);
        $this->url = trim($this->url);

        $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'url' => ['required', 'string', 'url:http,https', 'max:2048', function (string $attribute, mixed $value, Closure $fail): void {
                if (! Webhook::isUrlAllowed((string) $value)) {
                    $fail(__('webhooks.errors.url_not_allowed'));
                }
            }],
            'events' => ['required', 'array', 'min:1'],
            'events.*' => ['string', 'in:'.implode(',', WebhookEvent::subscribableValues())],
            'isActive' => ['boolean'],
        ], attributes: [
            'name' => __('webhooks.form.name'),
            'url' => __('webhooks.form.url'),
            'events' => __('webhooks.form.events'),
        ]);

        $isNewWebhook = is_null($this->webhook);

        $webhook = $this->webhook ?? new Webhook(['secret' => Webhook::generateSecret()]);
        $webhook->fill(['name' => $this->name, 'url' => $this->url, 'events' => array_values($this->events), 'is_active' => $this->isActive])->save();

        Toast::success($isNewWebhook ? __('webhooks.messages.created') : __('webhooks.messages.updated'));

        $this->redirectRoute('webhooks.edit', $webhook, navigate: true);
    }

    /**
     * Send the webhook a "ping" event, to try the address and the signature check.
     */
    public function sendTest(): void
    {
        abort_unless($this->webhook, 404);
        $this->authorize(Permission::WebhooksUpdate->value);

        app(DispatchWebhooks::class)->queueFor($this->webhook, WebhookEvent::Ping, ['message' => 'Hello from Mailbat']);
        unset($this->deliveries);

        Toast::success(__('webhooks.messages.test_queued'));
    }

    public function regenerateSecret(): void
    {
        abort_unless($this->webhook, 404);
        $this->authorize(Permission::WebhooksUpdate->value);

        $this->webhook->update(['secret' => Webhook::generateSecret()]);

        Toast::success(__('webhooks.messages.secret_regenerated'));
    }
};
?>

<div class="flex max-w-3xl flex-col gap-6">
    <div>
        <a href="{{ route('webhooks.index') }}" wire:navigate class="inline-flex items-center gap-1.5 text-sm text-neutral-500 transition-colors hover:text-neutral-900 dark:text-neutral-400 dark:hover:text-neutral-100">
            <x-icon.arrow-left class="size-4" />
            {{ __('webhooks.back') }}
        </a>

        <h1 class="mt-4 text-xl font-semibold text-neutral-900 dark:text-neutral-100">
            {{ $webhook ? __('webhooks.meta.edit_title') : __('webhooks.meta.create_title') }}
        </h1>
    </div>

    <form wire:submit="save" class="flex flex-col gap-6">
        <x-card :heading="__('webhooks.form.details')">
            <div class="flex flex-col gap-5">
                <div class="space-y-2">
                    <x-input name="name" wire:model="name" :label="__('webhooks.form.name')" :placeholder="__('webhooks.form.name_placeholder')" required autofocus />

                    @error('name')
                        <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </div>

                <div class="space-y-2">
                    <x-input type="url" name="url" wire:model="url" :label="__('webhooks.form.url')" placeholder="https://example.com/mailbat-webhook" class="font-mono" required />
                    <p class="text-xs text-neutral-500 dark:text-neutral-400">{{ __('webhooks.form.url_help') }}</p>

                    @error('url')
                        <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </div>

                <div class="space-y-1.5">
                    <x-checkbox id="is-active" name="isActive" wire:model="isActive" :label="__('webhooks.form.is_active')" />
                    <p class="ps-8 text-sm text-neutral-500 dark:text-neutral-400">{{ __('webhooks.form.is_active_help') }}</p>
                </div>
            </div>
        </x-card>

        <x-card :heading="__('webhooks.form.events')">
            <div class="flex flex-col gap-3">
                @foreach (\App\Enums\WebhookEvent::subscribable() as $event)
                    <div wire:key="event-{{ $event->value }}">
                        <x-checkbox
                            id="event-{{ $event->name }}"
                            name="events[]"
                            value="{{ $event->value }}"
                            wire:model="events"
                            :label="$event->label()"
                        />
                        <p class="ps-8 font-mono text-xs text-neutral-500 dark:text-neutral-400">{{ $event->value }}</p>
                    </div>
                @endforeach

                @error('events')
                    <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                @enderror
            </div>
        </x-card>

        <div class="flex justify-end">
            <x-button type="submit" variant="primary">{{ __('webhooks.form.save') }}</x-button>
        </div>
    </form>

    @if ($webhook)
        <x-card :heading="__('webhooks.secret.heading')">
            <div class="flex flex-col gap-3" x-data="{ copied: false, secret: @js($webhook->secret) }">
                <p class="text-sm text-neutral-600 dark:text-neutral-400">{{ __('webhooks.secret.description') }}</p>

                <div class="flex flex-col gap-2 sm:flex-row sm:items-center">
                    <div class="min-w-0 flex-1">
                        <x-input name="secret" :value="$webhook->secret" readonly x-on:focus="$el.select()" class="font-mono text-xs" :aria-label="__('webhooks.secret.heading')" />
                    </div>

                    <x-button size="sm" icon="document-duplicate" x-on:click="navigator.clipboard.writeText(secret).then(() => { copied = true; setTimeout(() => copied = false, 1500) })">
                        <span x-show="! copied">{{ __('webhooks.secret.copy') }}</span>
                        <span x-show="copied" x-cloak>{{ __('webhooks.secret.copied') }}</span>
                    </x-button>

                    @can(\App\Enums\Permission::WebhooksUpdate->value)
                        <x-button size="sm" wire:click="regenerateSecret" wire:confirm="{{ __('webhooks.secret.regenerate_confirm') }}" data-test="regenerate-secret">
                            {{ __('webhooks.secret.regenerate') }}
                        </x-button>
                    @endcan
                </div>
            </div>
        </x-card>

        <x-card :heading="__('webhooks.deliveries.heading')">
            <x-slot:actions>
                @can(\App\Enums\Permission::WebhooksUpdate->value)
                    <x-button size="sm" icon="paper-airplane" wire:click="sendTest" data-test="send-test-webhook">{{ __('webhooks.deliveries.send_test') }}</x-button>
                @endcan
            </x-slot:actions>

            @forelse ($this->deliveries as $delivery)
                <div wire:key="delivery-{{ $delivery->id }}" class="flex flex-col gap-1 border-b border-neutral-100 py-3 first:pt-0 last:border-b-0 last:pb-0 dark:border-neutral-800" data-test="webhook-delivery">
                    <div class="flex flex-wrap items-center gap-2">
                        <x-badge :color="$delivery->status->color()">{{ $delivery->status->label() }}</x-badge>
                        <code class="font-mono text-xs text-neutral-900 dark:text-neutral-100">{{ $delivery->event }}</code>
                        <span class="text-xs text-neutral-500 dark:text-neutral-400">{{ $delivery->created_at?->diffForHumans() }}</span>
                    </div>

                    <p class="text-xs text-neutral-500 dark:text-neutral-400">
                        {{ trans_choice('webhooks.deliveries.attempts', $delivery->attempts, ['count' => $delivery->attempts]) }}
                        @if ($delivery->response_status)
                            · HTTP {{ $delivery->response_status }}
                        @endif
                        @if ($delivery->error)
                            · {{ $delivery->error }}
                        @endif
                    </p>
                </div>
            @empty
                <p class="text-sm text-neutral-500 dark:text-neutral-400">{{ __('webhooks.deliveries.empty') }}</p>
            @endforelse
        </x-card>
    @endif
</div>
