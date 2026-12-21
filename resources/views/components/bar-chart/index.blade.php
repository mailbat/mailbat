{{--
    A stacked bar chart drawn with plain elements, one bar per item, with the labels under the bars.

    <x-bar-chart
        :label="__('Sends per day')"
        :series="[
            'sent' => ['label' => __('Sent'), 'color' => 'bg-accent'],
            'failed' => ['label' => __('Failed'), 'color' => 'bg-red-500'],
        ]"
        :bars="[
            ['key' => '2026-12-19', 'label' => '12.19', 'values' => ['sent' => 12, 'failed' => 1]],
            ['key' => '2026-12-20', 'label' => '12.20', 'values' => ['sent' => 8, 'failed' => 0]],
        ]"
        :empty="__('Nothing was sent.')"
    />

    "series" lists the stacked parts from the bottom up; "color" is a background class written out in full, so Tailwind
    finds it. A bar may have a "title" (the hover text); by default it lists the values of the series. "key" keeps the
    bars apart for Livewire, the label is used when it is missing. When every value is 0, the "empty" text is shown.

    The legend goes wherever it fits, e.g. into a card's actions: <x-bar-chart.legend :series="$series" />
--}}
@props([
    'series',
    'bars',
    'label' => null,
    'empty' => null,
    'height' => 'h-48',
])

@php
    $totalOf = fn (array $bar): int => array_sum(array_map(fn (string $seriesKey): int => (int) ($bar['values'][$seriesKey] ?? 0), array_keys($series)));

    $highestTotal = max(1, ...array_map($totalOf, $bars ?: [[]]));
    $hasValues = collect($bars)->contains(fn (array $bar): bool => $totalOf($bar) > 0);
@endphp

<div {{ $attributes }}>
    @if ($hasValues)
        <div class="flex {{ $height }} items-end gap-1.5" role="img" @if ($label) aria-label="{{ $label }}" @endif>
            @foreach ($bars as $bar)
                @php
                    $barTotal = $totalOf($bar);
                    $barTitle = $bar['title'] ?? $bar['label'].': '.collect($series)
                        ->map(fn (array $part, string $seriesKey): string => $part['label'].' '.((int) ($bar['values'][$seriesKey] ?? 0)))
                        ->implode(', ');
                @endphp

                <div wire:key="bar-{{ $bar['key'] ?? $bar['label'] }}" class="group/bar flex h-full flex-1 flex-col items-center justify-end gap-1.5" title="{{ $barTitle }}">
                    <span class="text-[10px] tabular-nums text-neutral-500 opacity-0 transition-opacity group-hover/bar:opacity-100 dark:text-neutral-400">{{ $barTotal }}</span>

                    <div class="flex w-full max-w-10 flex-col-reverse overflow-hidden rounded-t-md" style="height: {{ $barTotal === 0 ? 0 : max(4, round($barTotal / $highestTotal * 100)) }}%">
                        @foreach ($series as $seriesKey => $part)
                            <div class="{{ $part['color'] }}" style="flex-grow: {{ (int) ($bar['values'][$seriesKey] ?? 0) }}"></div>
                        @endforeach
                    </div>
                </div>
            @endforeach
        </div>

        <div class="mt-2 flex gap-1.5 border-t border-neutral-200 pt-2 dark:border-neutral-800">
            @foreach ($bars as $bar)
                <span wire:key="bar-label-{{ $bar['key'] ?? $bar['label'] }}" class="flex-1 truncate text-center text-[10px] text-neutral-400 dark:text-neutral-500">{{ $bar['label'] }}</span>
            @endforeach
        </div>
    @elseif (! is_null($empty))
        <p class="py-10 text-center text-sm text-neutral-500 dark:text-neutral-400">{{ $empty }}</p>
    @endif
</div>
