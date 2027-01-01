<?php

use App\Actions\SubscriberTimeline\BuildSubscriberTimeline;
use App\Actions\SubscriberTimeline\TimelineEvent;
use App\Enums\CustomFieldType;
use App\Enums\Permission;
use App\Enums\SubscriberStatus;
use App\Livewire\Toast;
use App\Models\BounceEvent;
use App\Models\CustomField;
use App\Models\MailingList;
use App\Models\Subscriber;
use App\Rules\NotBlocked;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Laravel\Head\Facades\Head;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    /**
     * The edited subscriber, or null when creating a new one.
     */
    public ?Subscriber $subscriber = null;

    public string $email = '';

    public string $lastName = '';

    public string $firstName = '';

    public string $status = 'subscribed';

    /**
     * The values of the defined custom fields (Custom fields page) as text, by the key of the field.
     *
     * @var array<string, string>
     */
    public array $fieldValues = [];

    /**
     * The other custom attributes, which no defined field covers, as editable rows. Each row has a stable id for wire:key.
     *
     * @var list<array{id: string, key: string, value: string}>
     */
    public array $customAttributes = [];

    /**
     * How many events of the timeline are shown.
     */
    public int $timelineLimit = self::TIMELINE_PAGE;

    /**
     * The events of the timeline shown at first, and added by each "Show more".
     */
    private const int TIMELINE_PAGE = 25;

    /**
     * The most events of the timeline shown.
     */
    private const int TIMELINE_MAX = 1000;

    public function mount(?Subscriber $subscriber = null): void
    {
        $this->subscriber = $subscriber?->exists ? $subscriber : null;

        if ($this->subscriber) {
            $this->email = $this->subscriber->email;
            $this->lastName = (string) $this->subscriber->last_name;
            $this->firstName = (string) $this->subscriber->first_name;
            $this->status = $this->subscriber->status->value;

            foreach ($this->subscriber->attributes ?? [] as $key => $value) {
                if (in_array((string) $key, $this->definedFieldKeys(), true)) {
                    $this->fieldValues[(string) $key] = self::valueToString($value);

                    continue;
                }

                $this->customAttributes[] = ['id' => Str::random(8), 'key' => (string) $key, 'value' => self::valueToString($value)];
            }
        }

        Head::title($this->subscriber ? __('subscribers.form.edit_title') : __('subscribers.form.create_title'));
    }

    /**
     * The defined custom fields.
     *
     * @return Collection<int, CustomField>
     */
    #[Computed]
    public function definedFields(): Collection
    {
        return CustomField::query()->orderBy('label')->get();
    }

    /**
     * @return list<string>
     */
    private function definedFieldKeys(): array
    {
        return $this->definedFields->pluck('key')->map(fn (string $key): string => $key)->all();
    }

    /**
     * The latest bounces and complaints the mail providers reported about the subscriber.
     *
     * @return Collection<int, BounceEvent>
     */
    #[Computed]
    public function bounceEvents(): Collection
    {
        if (is_null($this->subscriber)) {
            return new Collection;
        }

        return $this->subscriber->bounceEvents()->latest('occurred_at')->latest('id')->limit(10)->get();
    }

    /**
     * The latest events of the subscriber.
     *
     * @return array{events: list<TimelineEvent>, hasMore: bool}
     */
    #[Computed]
    public function timeline(): array
    {
        if (is_null($this->subscriber)) {
            return ['events' => [], 'hasMore' => false];
        }

        return app(BuildSubscriberTimeline::class)($this->subscriber, min(max($this->timelineLimit, 1), self::TIMELINE_MAX));
    }

    public function showMoreTimeline(): void
    {
        $this->timelineLimit = min($this->timelineLimit + self::TIMELINE_PAGE, self::TIMELINE_MAX);
        unset($this->timeline);
    }

    /**
     * The lists the subscriber is on, with the record of their consent to each.
     *
     * @return Collection<int, MailingList>
     */
    #[Computed]
    public function consents(): Collection
    {
        if (is_null($this->subscriber)) {
            return new Collection;
        }

        return $this->subscriber->mailingLists()->orderBy('mailing_lists.name')->get();
    }

    public function addAttribute(): void
    {
        $this->customAttributes[] = ['id' => Str::random(8), 'key' => '', 'value' => ''];
    }

    public function removeAttribute(string $rowId): void
    {
        $this->customAttributes = array_values(array_filter(
            $this->customAttributes,
            fn (array $row): bool => $row['id'] !== $rowId,
        ));

        $this->resetValidation();
    }

    public function save(): void
    {
        $this->authorize($this->subscriber ? Permission::SubscribersUpdate->value : Permission::SubscribersCreate->value);

        $this->email = Str::lower(trim($this->email));
        $this->lastName = trim($this->lastName);
        $this->firstName = trim($this->firstName);
        $this->customAttributes = array_map(
            fn (array $row): array => [...$row, 'key' => trim($row['key']), 'value' => trim($row['value'])],
            $this->customAttributes,
        );

        $this->fieldValues = array_map(fn (mixed $value): string => trim((string) $value), $this->fieldValues);

        $fieldRules = [];
        $fieldNames = [];

        foreach ($this->definedFields as $field) {
            $fieldRules["fieldValues.{$field->key}"] = ['nullable', ...$field->type->valueRules()];
            $fieldNames["fieldValues.{$field->key}"] = $field->label;
        }

        $this->validate([
            ...$fieldRules,
            'email' => ['required', 'email', 'max:255', Rule::unique('subscribers', 'email')->ignore($this->subscriber?->id), new NotBlocked],
            'lastName' => ['nullable', 'string', 'max:255'],
            'firstName' => ['nullable', 'string', 'max:255'],
            'status' => ['required', Rule::enum(SubscriberStatus::class)],
            'customAttributes' => ['array'],
            'customAttributes.*.key' => ['required_with:customAttributes.*.value', 'nullable', 'string', 'max:100', 'distinct:ignore_case', Rule::notIn($this->definedFieldKeys())],
            'customAttributes.*.value' => ['nullable', 'string', 'max:1000'],
        ], attributes: [
            ...$fieldNames,
            'email' => __('subscribers.form.email'),
            'lastName' => __('subscribers.form.last_name'),
            'firstName' => __('subscribers.form.first_name'),
            'status' => __('subscribers.form.status'),
            'customAttributes.*.key' => __('subscribers.form.attribute_key'),
            'customAttributes.*.value' => __('subscribers.form.attribute_value'),
        ]);

        $isNewSubscriber = is_null($this->subscriber);

        $subscriber = $this->subscriber ?? new Subscriber;
        $wasUnsubscribed = $subscriber->exists && $subscriber->status === SubscriberStatus::Unsubscribed;
        $subscriber->fill([
            'email' => $this->email,
            'last_name' => $this->lastName === '' ? null : $this->lastName,
            'first_name' => $this->firstName === '' ? null : $this->firstName,
            'status' => $this->status,
            'attributes' => $this->attributesToStore($subscriber->attributes ?? []),
        ]);
        $subscriber->save();

        // Subscribed again by the user: every list the subscriber had unsubscribed from sends them mail again.
        if ($wasUnsubscribed && in_array($subscriber->status, [SubscriberStatus::Subscribed, SubscriberStatus::Unconfirmed], true)) {
            $subscriber->resumeMemberships();
        }

        Toast::success($isNewSubscriber ? __('subscribers.messages.created') : __('subscribers.messages.updated'));

        $this->redirectRoute('subscribers.index', navigate: true);
    }

    public function delete(): void
    {
        if (is_null($this->subscriber)) {
            return;
        }

        $this->authorize(Permission::SubscribersDelete->value);

        $this->subscriber->delete();

        Toast::success(__('subscribers.messages.deleted'));

        $this->redirectRoute('subscribers.index', navigate: true);
    }

    /**
     * Build the attributes from the rows, skipping empty ones. A value the user left unchanged keeps its original
     * type (e.g. a number or a list), since the inputs can only hold text.
     *
     * @param  array<string, mixed>  $originalAttributes
     * @return array<string, mixed>|null
     */
    private function attributesToStore(array $originalAttributes): ?array
    {
        $attributes = [];

        foreach ($this->customAttributes as $row) {
            if ($row['key'] === '') {
                continue;
            }

            $isUnchanged = array_key_exists($row['key'], $originalAttributes)
                && self::valueToString($originalAttributes[$row['key']]) === $row['value'];

            $attributes[$row['key']] = $isUnchanged ? $originalAttributes[$row['key']] : $row['value'];
        }

        foreach ($this->definedFields as $field) {
            $value = $this->fieldValues[$field->key] ?? '';

            if ($value === '') {
                continue;
            }

            $isUnchanged = array_key_exists($field->key, $originalAttributes)
                && self::valueToString($originalAttributes[$field->key]) === $value;

            $attributes[$field->key] = match (true) {
                $isUnchanged => $originalAttributes[$field->key],
                $field->type === CustomFieldType::Number => $value + 0,
                default => $value,
            };
        }

        return $attributes === [] ? null : $attributes;
    }

    /**
     * The text an attribute value is edited as.
     */
    private static function valueToString(mixed $value): string
    {
        return match (true) {
            is_null($value) => '',
            is_bool($value) => $value ? 'true' : 'false',
            is_scalar($value) => (string) $value,
            default => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        };
    }
};
?>

<div class="flex max-w-3xl flex-col gap-6">
    <div>
        <a href="{{ route('subscribers.index') }}" wire:navigate class="inline-flex items-center gap-1.5 text-sm text-neutral-500 transition-colors hover:text-neutral-900 dark:text-neutral-400 dark:hover:text-neutral-100">
            <x-icon.arrow-left class="size-4" />
            {{ __('subscribers.back') }}
        </a>

        <h1 class="mt-4 text-xl font-semibold text-neutral-900 dark:text-neutral-100">
            {{ $subscriber ? __('subscribers.form.edit_title') : __('subscribers.form.create_title') }}
        </h1>
        <p class="mt-1 text-sm text-neutral-500 dark:text-neutral-400">
            {{ $subscriber ? __('subscribers.form.edit_subheading') : __('subscribers.form.create_subheading') }}
        </p>
    </div>

    @if ($subscriber && \App\Models\BlockedAddress::isBlocked($subscriber->email))
        <div class="flex items-start gap-3 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800 dark:border-amber-500/20 dark:bg-amber-500/10 dark:text-amber-300" data-test="blocked-subscriber">
            <x-icon.exclamation-triangle class="mt-0.5 size-5 shrink-0" />
            <p>{{ __('blocklist.subscriber_notice') }} <a href="{{ route('blocklist.index') }}" wire:navigate class="underline">{{ __('blocklist.meta.title') }}</a></p>
        </div>
    @endif

    <form wire:submit="save" class="flex flex-col gap-6">
        <x-card :heading="__('subscribers.form.details')">
            <div class="grid gap-5 sm:grid-cols-2">
                <div class="space-y-2 sm:col-span-2">
                    <x-input name="email" type="email" wire:model="email" :label="__('subscribers.form.email')" required autofocus />

                    @error('email')
                        <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </div>

                <div class="space-y-2">
                    <x-input name="lastName" wire:model="lastName" :label="__('subscribers.form.last_name')" autocomplete="off" />

                    @error('lastName')
                        <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </div>

                <div class="space-y-2">
                    <x-input name="firstName" wire:model="firstName" :label="__('subscribers.form.first_name')" autocomplete="off" />

                    @error('firstName')
                        <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </div>

                <div class="space-y-2">
                    <x-select
                        name="status"
                        wire:model="status"
                        :label="__('subscribers.form.status')"
                        :options="collect(\App\Enums\SubscriberStatus::cases())->mapWithKeys(fn ($statusCase) => [$statusCase->value => $statusCase->label()])->all()"
                    />

                    @error('status')
                        <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                    @enderror
                </div>
            </div>
        </x-card>

        @if ($this->definedFields->isNotEmpty())
            <x-card :heading="__('custom_fields.subscriber_form.heading')" :description="__('custom_fields.subscriber_form.description')" data-test="defined-fields">
                <div class="grid gap-5 sm:grid-cols-2">
                    @foreach ($this->definedFields as $field)
                        <div wire:key="field-{{ $field->uuid }}" class="space-y-2">
                            <x-input
                                id="field-{{ $field->uuid }}"
                                name="fieldValues.{{ $field->key }}"
                                wire:model="fieldValues.{{ $field->key }}"
                                :type="$field->type->inputType()"
                                :step="$field->type === \App\Enums\CustomFieldType::Number ? 'any' : null"
                                :label="$field->label"
                            />

                            @error("fieldValues.{$field->key}")
                                <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                            @enderror
                        </div>
                    @endforeach
                </div>
            </x-card>
        @endif

        <x-card :heading="__('subscribers.form.attributes')" :description="__('subscribers.form.attributes_description')">
            <x-slot:actions>
                <x-button size="sm" variant="ghost" icon="plus" wire:click="addAttribute">
                    {{ __('subscribers.form.add_attribute') }}
                </x-button>
            </x-slot:actions>

            @if ($customAttributes === [])
                <p class="text-center text-sm text-neutral-500 dark:text-neutral-400">{{ __('subscribers.form.no_attributes') }}</p>
            @else
                <div class="flex flex-col gap-3">
                    <div class="hidden grid-cols-[1fr_2fr_auto] gap-3 text-sm font-medium text-neutral-900 sm:grid dark:text-neutral-100">
                        <span>{{ __('subscribers.form.attribute_key') }}</span>
                        <span>{{ __('subscribers.form.attribute_value') }}</span>
                        <span class="w-11"></span>
                    </div>

                    @foreach ($customAttributes as $index => $row)
                        <div wire:key="attribute-{{ $row['id'] }}" class="space-y-2">
                            <div class="grid gap-3 sm:grid-cols-[1fr_2fr_auto]">
                                <x-input
                                    id="attribute-key-{{ $row['id'] }}"
                                    name="customAttributes.{{ $index }}.key"
                                    wire:model="customAttributes.{{ $index }}.key"
                                    :aria-label="__('subscribers.form.attribute_key')"
                                    :placeholder="__('subscribers.form.attribute_key_placeholder')"
                                />
                                <x-input
                                    id="attribute-value-{{ $row['id'] }}"
                                    name="customAttributes.{{ $index }}.value"
                                    wire:model="customAttributes.{{ $index }}.value"
                                    :aria-label="__('subscribers.form.attribute_value')"
                                    :placeholder="__('subscribers.form.attribute_value_placeholder')"
                                />
                                <x-button
                                    variant="ghost"
                                    icon="trash"
                                    class="justify-self-end text-neutral-500!"
                                    wire:click="removeAttribute('{{ $row['id'] }}')"
                                    :aria-label="__('subscribers.form.remove_attribute')"
                                    :title="__('subscribers.form.remove_attribute')"
                                />
                            </div>

                            @error("customAttributes.{$index}.key")
                                <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                            @enderror
                            @error("customAttributes.{$index}.value")
                                <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                            @enderror
                        </div>
                    @endforeach
                </div>
            @endif
        </x-card>

        <div class="flex flex-col-reverse gap-3 sm:flex-row sm:items-center sm:justify-between">
            @if ($this->consents->isNotEmpty())
        <x-card icon="shield-check" :heading="__('consent.heading')" :description="__('consent.description')" flush data-test="consent-log">
            <table class="min-w-full divide-y divide-neutral-200 text-sm dark:divide-neutral-800">
                <thead>
                    <tr class="text-start text-xs font-medium text-neutral-500 dark:text-neutral-400">
                        <th scope="col" class="px-5 py-2.5 text-start font-medium">{{ __('consent.columns.list') }}</th>
                        <th scope="col" class="px-5 py-2.5 text-start font-medium">{{ __('consent.columns.subscribed') }}</th>
                        <th scope="col" class="px-5 py-2.5 text-start font-medium">{{ __('consent.columns.source') }}</th>
                        <th scope="col" class="px-5 py-2.5 text-start font-medium">{{ __('consent.columns.confirmed') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-neutral-200 dark:divide-neutral-800">
                    @foreach ($this->consents as $mailingList)
                        @php($consent = $mailingList->pivot)
                        <tr wire:key="consent-{{ $consent->id }}">
                            <td class="px-5 py-3 text-neutral-900 dark:text-neutral-100">{{ $mailingList->name }}</td>
                            <td class="px-5 py-3 whitespace-nowrap text-neutral-600 dark:text-neutral-400">
                                {{ $consent->created_at?->translatedFormat(__('formats.datetime')) ?? '–' }}
                                <span class="block font-mono text-xs">{{ $consent->ip_address ?? '–' }}</span>
                            </td>
                            <td class="px-5 py-3 text-neutral-600 dark:text-neutral-400">
                                {{ $consent->source?->label() ?? __('consent.unknown_source') }}
                                @if ($consent->source_name)
                                    <span class="block text-xs">{{ $consent->source_name }}</span>
                                @endif
                            </td>
                            <td class="px-5 py-3 whitespace-nowrap text-neutral-600 dark:text-neutral-400">
                                @if ($consent->confirmed_at)
                                    {{ $consent->confirmed_at->translatedFormat(__('formats.datetime')) }}
                                    <span class="block font-mono text-xs">{{ $consent->confirmed_ip_address ?? '–' }}</span>
                                @else
                                    {{ $consent->requires_confirmation ? __('consent.not_confirmed') : __('consent.no_confirmation_needed') }}
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </x-card>
    @endif

    @if ($subscriber && auth()->user()->can(\App\Enums\Permission::SubscribersDelete->value))
                <x-button
                    variant="ghost"
                    icon="trash"
                    class="text-red-600! hover:bg-red-50! dark:text-red-400! dark:hover:bg-red-500/10!"
                    x-on:click="$dispatch('open-modal', 'delete-subscriber')"
                >
                    {{ __('subscribers.delete.form_button') }}
                </x-button>
            @else
                <span></span>
            @endif

            <x-button type="submit" variant="primary">
                {{ __('subscribers.form.save') }}
            </x-button>
        </div>
    </form>

    @if ($subscriber)
        @php($canViewCampaigns = auth()->user()->can(\App\Enums\Permission::CampaignsView->value))
        <x-card icon="clock" :heading="__('subscribers.timeline.heading')" :description="__('subscribers.timeline.description')" data-test="timeline">
            @if ($this->timeline['events'] === [])
                <p class="text-sm text-neutral-500 dark:text-neutral-400">{{ __('subscribers.timeline.empty') }}</p>
            @else
                <ol class="flex flex-col">
                    @foreach ($this->timeline['events'] as $event)
                        <li wire:key="timeline-{{ $event->key }}" class="relative flex gap-3 pb-5 last:pb-0" data-test="timeline-event" data-type="{{ $event->type->value }}">
                            @unless ($loop->last)
                                <span class="absolute start-3.5 top-8 -bottom-0 w-px bg-neutral-200 dark:bg-neutral-800" aria-hidden="true"></span>
                            @endunless
                            <span @class([
                                'relative flex size-7 shrink-0 items-center justify-center rounded-full',
                                'bg-neutral-100 text-neutral-600 dark:bg-neutral-800 dark:text-neutral-300' => $event->type->color() === 'neutral',
                                'bg-green-50 text-green-700 dark:bg-green-500/10 dark:text-green-400' => $event->type->color() === 'green',
                                'bg-blue-50 text-blue-700 dark:bg-blue-500/10 dark:text-blue-400' => $event->type->color() === 'blue',
                                'bg-amber-50 text-amber-700 dark:bg-amber-500/10 dark:text-amber-400' => $event->type->color() === 'amber',
                                'bg-red-50 text-red-700 dark:bg-red-500/10 dark:text-red-400' => $event->type->color() === 'red',
                            ])>
                                <x-icon :name="$event->type->icon()" class="size-4" />
                            </span>
                            <div class="min-w-0 flex-1 pt-0.5">
                                <div class="flex flex-col gap-0.5 sm:flex-row sm:items-baseline sm:justify-between sm:gap-4">
                                    <p class="text-sm font-medium text-neutral-900 dark:text-neutral-100">
                                        @if ($event->campaignUuid && $canViewCampaigns)
                                            <a href="{{ route('campaigns.stats', $event->campaignUuid) }}" wire:navigate class="hover:underline" title="{{ __('subscribers.timeline.campaign_stats') }}">{{ $event->title }}</a>
                                        @else
                                            {{ $event->title }}
                                        @endif
                                    </p>
                                    <time datetime="{{ $event->occurredAt->toIso8601String() }}" class="shrink-0 text-xs whitespace-nowrap text-neutral-500 dark:text-neutral-400">{{ $event->occurredAt->translatedFormat(__('formats.datetime')) }}</time>
                                </div>
                                @if ($event->detail)
                                    <p class="mt-0.5 text-sm break-words text-neutral-600 dark:text-neutral-400">{{ $event->detail }}</p>
                                @endif
                            </div>
                        </li>
                    @endforeach
                </ol>
            @endif

            @if ($this->timeline['hasMore'])
                <x-slot:footer class="justify-start!">
                    <x-button variant="ghost" wire:click="showMoreTimeline" data-test="timeline-more">{{ __('subscribers.timeline.show_more') }}</x-button>
                </x-slot:footer>
            @endif
        </x-card>
    @endif

    @if ($this->bounceEvents->isNotEmpty())
        <x-card icon="arrow-uturn-left" :heading="__('bounces.history.heading')" :description="__('bounces.history.description')" flush data-test="bounce-history">
            <table class="min-w-full divide-y divide-neutral-200 text-sm dark:divide-neutral-800">
                <thead>
                    <tr class="text-start text-xs font-medium text-neutral-500 dark:text-neutral-400">
                        <th scope="col" class="px-5 py-2.5 text-start font-medium">{{ __('bounces.history.columns.occurred_at') }}</th>
                        <th scope="col" class="px-5 py-2.5 text-start font-medium">{{ __('bounces.history.columns.type') }}</th>
                        <th scope="col" class="px-5 py-2.5 text-start font-medium">{{ __('bounces.history.columns.provider') }}</th>
                        <th scope="col" class="px-5 py-2.5 text-start font-medium">{{ __('bounces.history.columns.reason') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-neutral-200 dark:divide-neutral-800">
                    @foreach ($this->bounceEvents as $bounceEvent)
                        <tr wire:key="bounce-{{ $bounceEvent->id }}">
                            <td class="px-5 py-3 whitespace-nowrap text-neutral-600 dark:text-neutral-400">{{ $bounceEvent->occurred_at->translatedFormat(__('formats.datetime')) }}</td>
                            <td class="px-5 py-3"><x-badge :color="$bounceEvent->type->color()">{{ $bounceEvent->type->label() }}</x-badge></td>
                            <td class="px-5 py-3 whitespace-nowrap text-neutral-600 dark:text-neutral-400">{{ $bounceEvent->provider->label() }}</td>
                            <td class="max-w-md px-5 py-3 break-words text-neutral-600 dark:text-neutral-400">{{ $bounceEvent->reason ?? '–' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>

            @if ($subscriber->soft_bounce_count > 0)
                <x-slot:footer class="justify-start!">
                    <p class="text-xs text-neutral-500 dark:text-neutral-400">{{ __('bounces.history.soft_count', ['count' => $subscriber->soft_bounce_count, 'limit' => \App\Models\Subscriber::SOFT_BOUNCE_LIMIT]) }}</p>
                </x-slot:footer>
            @endif
        </x-card>
    @endif

    @if ($subscriber && auth()->user()->can(\App\Enums\Permission::SubscribersExport->value))
        <x-card icon="arrow-down-tray" :heading="__('subscribers.data_export.heading')" :description="__('subscribers.data_export.description')" data-test="data-export-card">
            <x-button :href="route('subscribers.data-export', $subscriber)" icon="arrow-down-tray" data-test="data-export-button">
                {{ __('subscribers.data_export.button') }}
            </x-button>
        </x-card>
    @endif

    @if ($subscriber && auth()->user()->can(\App\Enums\Permission::SubscribersDelete->value))
        <x-modal.confirm
            name="delete-subscriber"
            action="delete"
            :heading="__('subscribers.delete.heading')"
            :confirm-label="__('subscribers.delete.confirm')"
        >
            {{ __('subscribers.delete.message', ['email' => $subscriber->email]) }}
        </x-modal.confirm>
    @endif
</div>
