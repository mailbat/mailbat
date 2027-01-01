<?php

use App\Actions\ApplySegment;
use App\Enums\CampaignStatus;
use App\Enums\Permission;
use App\Enums\SegmentField;
use App\Enums\SegmentMatch;
use App\Enums\SegmentOperator;
use App\Enums\SubscriberStatus;
use App\Livewire\Toast;
use App\Models\Campaign;
use App\Models\MailingList;
use App\Models\Segment;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\Rule;
use Laravel\Head\Facades\Head;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component
{
    /**
     * The edited segment, or null when creating a new one.
     */
    public ?Segment $segment = null;

    public string $name = '';

    public string $match = 'all';

    /**
     * The rows of the form; the value of a list or campaign condition is the uuid of the list or campaign.
     *
     * @var list<array{field: string, key: string, operator: string, value: string}>
     */
    public array $conditions = [];

    public function mount(?Segment $segment = null): void
    {
        $this->segment = $segment?->exists ? $segment : null;

        if ($this->segment) {
            $this->name = $this->segment->name;
            $this->match = $this->segment->match->value;
            $this->conditions = array_map(fn (array $condition): array => [
                'field' => (string) ($condition['field'] ?? ''),
                'key' => (string) ($condition['key'] ?? ''),
                'operator' => (string) ($condition['operator'] ?? ''),
                'value' => (string) ($condition['value'] ?? ''),
            ], $this->segment->conditions);
        }

        if ($this->conditions === []) {
            $this->addCondition();
        }

        Head::title($this->segment ? __('segments.meta.edit_title') : __('segments.meta.create_title'));
    }

    public function addCondition(): void
    {
        $this->conditions[] = $this->blankCondition(SegmentField::Email);
    }

    public function removeCondition(int $index): void
    {
        unset($this->conditions[$index]);
        $this->conditions = array_values($this->conditions);

        if ($this->conditions === []) {
            $this->addCondition();
        }
    }

    /**
     * Changing the field of a row resets the rest of it: the operators and the kind of value depend on the field.
     */
    public function updatedConditions(mixed $value, string $name): void
    {
        [$index, $property] = array_pad(explode('.', $name, 2), 2, null);

        if (! isset($this->conditions[$index])) {
            return;
        }

        if ($property === 'field') {
            $this->conditions[$index] = $this->blankCondition(SegmentField::tryFrom((string) $value) ?? SegmentField::Email);

            return;
        }

        // A value of another kind (a date for a number of days, say) would only be an error.
        if ($property === 'operator') {
            $field = SegmentField::tryFrom((string) $this->conditions[$index]['field']);
            $operator = SegmentOperator::tryFrom((string) $value);

            if ($field && $operator && ! ApplySegment::valueFits($field, $operator, trim((string) ($this->conditions[$index]['value'] ?? '')))) {
                $this->conditions[$index]['value'] = '';
            }
        }
    }

    /**
     * The lists a condition can name, keyed by uuid.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function lists(): array
    {
        return MailingList::query()->orderBy('name')->pluck('name', 'uuid')->all();
    }

    /**
     * The campaigns a condition can name, keyed by uuid: only those that have started, as drafts have no readers yet.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function campaigns(): array
    {
        return Campaign::query()
            ->where('status', '!=', CampaignStatus::Draft)
            ->orderBy('name')
            ->pluck('name', 'uuid')
            ->all();
    }

    /**
     * The statuses a condition can name, keyed by value.
     *
     * @return array<string, string>
     */
    public function statuses(): array
    {
        return collect(SubscriberStatus::cases())->mapWithKeys(fn (SubscriberStatus $status): array => [$status->value => $status->label()])->all();
    }

    /**
     * The operators of a field, as options of a select.
     *
     * @return array<string, string>
     */
    public function operatorOptions(string $field): array
    {
        $operators = SegmentField::tryFrom($field)?->operators() ?? [];

        return collect($operators)->mapWithKeys(fn (SegmentOperator $operator): array => [$operator->value => $operator->label()])->all();
    }

    /**
     * The segment as the form stands now, unsaved, to preview who is in it.
     */
    private function draftSegment(): Segment
    {
        return new Segment([
            'match' => SegmentMatch::tryFrom($this->match) ?? SegmentMatch::All,
            'conditions' => $this->cleanConditions(),
        ]);
    }

    /**
     * How many subscribed subscribers match the form as it stands.
     */
    #[Computed]
    public function previewCount(): int
    {
        return $this->draftSegment()->subscribers()->count();
    }

    /**
     * A few of the subscribers who match the form as it stands.
     *
     * @return Collection<int, \App\Models\Subscriber>
     */
    #[Computed]
    public function previewSubscribers(): Collection
    {
        return $this->draftSegment()->subscribers()->orderBy('email')->limit(5)->get();
    }

    /**
     * The conditions as they are stored: the key only where the field has one, the value only where the operator needs one.
     *
     * @return list<array{field: string, key: string|null, operator: string, value: string|null}>
     */
    private function cleanConditions(): array
    {
        return array_values(array_map(function (array $condition): array {
            $field = SegmentField::tryFrom((string) ($condition['field'] ?? ''));
            $operator = SegmentOperator::tryFrom((string) ($condition['operator'] ?? ''));

            return [
                'field' => (string) ($condition['field'] ?? ''),
                'key' => $field?->hasKey() ? trim((string) ($condition['key'] ?? '')) : null,
                'operator' => (string) ($condition['operator'] ?? ''),
                'value' => $operator && ! $operator->isWithoutValue() ? trim((string) ($condition['value'] ?? '')) : null,
            ];
        }, $this->conditions));
    }

    /**
     * @return array{field: string, key: string, operator: string, value: string}
     */
    private function blankCondition(SegmentField $field): array
    {
        return [
            'field' => $field->value,
            'key' => '',
            'operator' => $field->operators()[0]->value,
            'value' => '',
        ];
    }

    public function save(): void
    {
        $this->authorize($this->segment ? Permission::SegmentsUpdate->value : Permission::SegmentsCreate->value);

        $this->name = trim($this->name);

        $this->validate($this->rules(), attributes: $this->validationAttributes());

        $isNewSegment = is_null($this->segment);

        ($this->segment ?? new Segment)->fill([
            'name' => $this->name,
            'match' => SegmentMatch::from($this->match),
            'conditions' => $this->cleanConditions(),
        ])->save();

        Toast::success($isNewSegment ? __('segments.form.created') : __('segments.form.updated'));

        $this->redirectRoute('segments.index', navigate: true);
    }

    /**
     * @return array<string, list<mixed>>
     */
    protected function rules(): array
    {
        $rules = [
            'name' => ['required', 'string', 'max:255', Rule::unique('segments', 'name')->ignore($this->segment?->id)],
            'match' => ['required', Rule::enum(SegmentMatch::class)],
            'conditions' => ['required', 'array', 'min:1', 'max:20'],
            'conditions.*.field' => ['required', Rule::enum(SegmentField::class)],
        ];

        foreach ($this->conditions as $index => $condition) {
            $field = SegmentField::tryFrom((string) ($condition['field'] ?? ''));
            $operator = SegmentOperator::tryFrom((string) ($condition['operator'] ?? ''));

            $rules["conditions.{$index}.operator"] = ['required', Rule::in(array_map(fn (SegmentOperator $operator): string => $operator->value, $field?->operators() ?? []))];

            if ($field?->hasKey()) {
                $rules["conditions.{$index}.key"] = ['required', 'string', 'regex:/^[\p{L}\p{N} _-]{1,64}$/u'];
            }

            if (is_null($field) || ($operator && $operator->isWithoutValue())) {
                continue;
            }

            $rules["conditions.{$index}.value"] = match (true) {
                $field === SegmentField::List => ['required', 'string', Rule::exists('mailing_lists', 'uuid')],
                $field === SegmentField::Campaign => ['required', 'string', Rule::exists('campaigns', 'uuid')],
                $field === SegmentField::Status => ['required', Rule::enum(SubscriberStatus::class)],
                (bool) $operator?->takesDays() => ['required', 'integer', 'min:1', 'max:'.ApplySegment::MAX_DAYS],
                (bool) $operator?->takesNumber() => ['required', 'numeric'],
                (bool) $operator?->takesDate() => ['required', 'date_format:Y-m-d'],
                default => ['required', 'string', 'max:255'],
            };
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    protected function validationAttributes(): array
    {
        $attributes = [
            'name' => __('segments.form.name'),
            'match' => __('segments.form.match'),
            'conditions' => __('segments.form.conditions'),
            'conditions.*.field' => __('segments.form.field'),
        ];

        foreach (array_keys($this->conditions) as $index) {
            $attributes["conditions.{$index}.operator"] = __('segments.form.operator');
            $attributes["conditions.{$index}.key"] = __('segments.form.key');
            $attributes["conditions.{$index}.value"] = __('segments.form.value');
        }

        return $attributes;
    }
};
?>

<div class="flex max-w-4xl flex-col gap-6">
    <div>
        <a href="{{ route('segments.index') }}" wire:navigate class="inline-flex items-center gap-1.5 text-sm text-neutral-500 transition-colors hover:text-neutral-900 dark:text-neutral-400 dark:hover:text-neutral-100">
            <x-icon.arrow-left class="size-4" />
            {{ __('segments.back') }}
        </a>

        <h1 class="mt-4 text-xl font-semibold text-neutral-900 dark:text-neutral-100">
            {{ $segment ? __('segments.meta.edit_title') : __('segments.meta.create_title') }}
        </h1>
    </div>

    <form wire:submit="save" class="flex flex-col gap-6">
        <x-card :heading="__('segments.form.details')">
            <div class="space-y-2">
                <x-input
                    name="name"
                    wire:model="name"
                    :label="__('segments.form.name')"
                    :placeholder="__('segments.form.name_placeholder')"
                    required
                    autofocus
                />

                @error('name')
                    <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                @enderror
            </div>
        </x-card>

        <x-card icon="funnel" :heading="__('segments.form.conditions')" :description="__('segments.form.conditions_description')">
            <div class="flex flex-col gap-5">
                <div class="max-w-md">
                    <x-select
                        name="match"
                        wire:model.live="match"
                        :label="__('segments.form.match')"
                        :options="collect(\App\Enums\SegmentMatch::cases())->mapWithKeys(fn ($case) => [$case->value => $case->label()])->all()"
                    />
                </div>

                <div class="flex flex-col gap-4">
                    @foreach ($conditions as $index => $condition)
                        @php($field = \App\Enums\SegmentField::tryFrom($condition['field']))
                        @php($operator = \App\Enums\SegmentOperator::tryFrom($condition['operator']))

                        <div wire:key="condition-{{ $index }}" class="rounded-lg border border-neutral-200 p-4 dark:border-neutral-800" data-test="condition-row">
                            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-[1fr_1fr_1.4fr_1.4fr_auto] lg:items-start">
                                <div>
                                    <x-select
                                        name="conditions.{{ $index }}.field"
                                        wire:model.live="conditions.{{ $index }}.field"
                                        :aria-label="__('segments.form.field')"
                                        :options="collect(\App\Enums\SegmentField::cases())->mapWithKeys(fn ($case) => [$case->value => $case->label()])->all()"
                                    />
                                    @error("conditions.{$index}.field")
                                        <p class="mt-2 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                                    @enderror
                                </div>

                                @if ($field?->hasKey())
                                    <div>
                                        <x-input
                                            name="conditions.{{ $index }}.key"
                                            wire:model.blur="conditions.{{ $index }}.key"
                                            :aria-label="__('segments.form.key')"
                                            :placeholder="__('segments.form.key_placeholder')"
                                        />
                                        @error("conditions.{$index}.key")
                                            <p class="mt-2 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                                        @enderror
                                    </div>
                                @else
                                    <div class="hidden lg:block"></div>
                                @endif

                                <div>
                                    <x-select
                                        name="conditions.{{ $index }}.operator"
                                        wire:model.live="conditions.{{ $index }}.operator"
                                        :aria-label="__('segments.form.operator')"
                                        :options="$this->operatorOptions($condition['field'])"
                                    />
                                    @error("conditions.{$index}.operator")
                                        <p class="mt-2 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                                    @enderror
                                </div>

                                <div>
                                    @if ($operator && ! $operator->isWithoutValue())
                                        @if ($field === \App\Enums\SegmentField::List)
                                            <x-select
                                                name="conditions.{{ $index }}.value"
                                                wire:model.live="conditions.{{ $index }}.value"
                                                :aria-label="__('segments.form.value')"
                                                :placeholder="__('segments.form.choose_list')"
                                                :options="$this->lists"
                                            />
                                        @elseif ($field === \App\Enums\SegmentField::Campaign)
                                            <x-select
                                                name="conditions.{{ $index }}.value"
                                                wire:model.live="conditions.{{ $index }}.value"
                                                :aria-label="__('segments.form.value')"
                                                :placeholder="__('segments.form.choose_campaign')"
                                                :options="$this->campaigns"
                                            />
                                        @elseif ($field === \App\Enums\SegmentField::Status)
                                            <x-select
                                                name="conditions.{{ $index }}.value"
                                                wire:model.live="conditions.{{ $index }}.value"
                                                :aria-label="__('segments.form.value')"
                                                :placeholder="__('segments.form.choose_status')"
                                                :options="$this->statuses()"
                                            />
                                        @elseif ($operator->takesDate())
                                            <x-input
                                                type="date"
                                                name="conditions.{{ $index }}.value"
                                                wire:model.live="conditions.{{ $index }}.value"
                                                :aria-label="__('segments.form.value')"
                                            />
                                        @elseif ($operator->takesDays())
                                            <div class="flex items-center gap-2">
                                                <x-input
                                                    type="number"
                                                    min="1"
                                                    max="{{ \App\Actions\ApplySegment::MAX_DAYS }}"
                                                    name="conditions.{{ $index }}.value"
                                                    wire:model.blur="conditions.{{ $index }}.value"
                                                    :aria-label="__('segments.form.value')"
                                                    placeholder="30"
                                                />
                                                <span class="shrink-0 text-sm text-neutral-500 dark:text-neutral-400">{{ __('segments.form.days') }}</span>
                                            </div>
                                        @elseif ($operator->takesNumber())
                                            <x-input
                                                type="number"
                                                step="any"
                                                name="conditions.{{ $index }}.value"
                                                wire:model.blur="conditions.{{ $index }}.value"
                                                :aria-label="__('segments.form.value')"
                                            />
                                        @else
                                            <x-input
                                                name="conditions.{{ $index }}.value"
                                                wire:model.blur="conditions.{{ $index }}.value"
                                                :aria-label="__('segments.form.value')"
                                                :placeholder="__('segments.form.value_placeholder')"
                                            />
                                        @endif

                                        @error("conditions.{$index}.value")
                                            <p class="mt-2 text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                                        @enderror
                                    @endif
                                </div>

                                <x-button
                                    type="button"
                                    variant="ghost"
                                    icon="trash"
                                    class="text-red-600! hover:bg-red-50! dark:text-red-400! dark:hover:bg-red-500/10!"
                                    wire:click="removeCondition({{ $index }})"
                                    :aria-label="__('segments.form.remove_condition')"
                                    :title="__('segments.form.remove_condition')"
                                    data-test="remove-condition"
                                />
                            </div>

                            @if ($field === \App\Enums\SegmentField::Campaign)
                                <p class="mt-3 text-xs text-neutral-500 dark:text-neutral-400">{{ __('segments.form.behaviour_help') }}</p>
                            @elseif ($field === \App\Enums\SegmentField::Activity)
                                <p class="mt-3 text-xs text-neutral-500 dark:text-neutral-400">{{ __('segments.form.activity_help') }}</p>
                            @elseif ($field === \App\Enums\SegmentField::Status)
                                <p class="mt-3 text-xs text-neutral-500 dark:text-neutral-400">{{ __('segments.form.status_help') }}</p>
                            @elseif ($field === \App\Enums\SegmentField::Attribute && $operator && ($operator->takesNumber() || $operator->takesDate() || $operator->takesDays()))
                                <p class="mt-3 text-xs text-neutral-500 dark:text-neutral-400">{{ __('segments.form.attribute_comparison_help') }}</p>
                            @endif
                        </div>
                    @endforeach
                </div>

                @error('conditions')
                    <p class="text-sm text-red-600 dark:text-red-400">{{ $message }}</p>
                @enderror

                <div>
                    <x-button type="button" icon="plus" wire:click="addCondition" data-test="add-condition">
                        {{ __('segments.form.add_condition') }}
                    </x-button>
                </div>
            </div>
        </x-card>

        <x-card icon="eye" :heading="__('segments.form.preview')">
            <p class="text-sm text-neutral-900 dark:text-neutral-100" data-test="preview-count">
                {{ trans_choice('segments.form.preview_count', $this->previewCount, ['count' => number_format($this->previewCount, 0, ',', ' ')]) }}
            </p>

            @if ($this->previewSubscribers->isNotEmpty())
                <p class="mt-3 text-xs text-neutral-500 dark:text-neutral-400">{{ __('segments.form.preview_sample') }}</p>
                <ul class="mt-1 text-sm text-neutral-700 dark:text-neutral-300">
                    @foreach ($this->previewSubscribers as $subscriber)
                        <li wire:key="preview-{{ $subscriber->id }}">{{ $subscriber->email }}</li>
                    @endforeach
                </ul>
            @endif
        </x-card>

        <div class="flex justify-end">
            <x-button type="submit" variant="primary">
                {{ __('segments.form.save') }}
            </x-button>
        </div>
    </form>
</div>
