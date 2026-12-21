{{--
    A line chart drawn as an SVG, one line per series over the same points, with a value axis on the left, the labels
    of some points under the plot, and a crosshair with a tooltip on hover.

    <x-line-chart
        :label="__('Opens and clicks per day')"
        :series="[
            'opened' => ['label' => __('Opens'), 'color' => 'text-[#257de0] dark:text-[#338ced]'],
            'clicked' => ['label' => __('Clicks'), 'color' => 'text-[#f47230] dark:text-[#e76624]'],
        ]"
        :points="[
            ['key' => '2026-12-19', 'label' => '12.19', 'title' => 'Dec 19.', 'values' => ['opened' => 12, 'clicked' => 3]],
            ['key' => '2026-12-20', 'label' => '12.20', 'title' => 'Dec 20.', 'values' => ['opened' => 8, 'clicked' => 1]],
        ]"
        :empty="__('Nothing was opened.')"
    />

    "color" is a text color class written out in full, so Tailwind finds it; the lines and dots are drawn in currentColor.
    Keep the series in a fixed order (it is their color order) and to four at most. A point's "title" heads its tooltip,
    the label is used when it is missing; "key" keeps the points apart for Livewire. At most "labels" point labels are
    shown under the plot, spread evenly. When every value is 0, the "empty" text is shown.

    The legend goes wherever it fits, e.g. into a card's actions: <x-line-chart.legend :series="$series" />
--}}
@props([
    'series',
    'points',
    'label' => null,
    'empty' => null,
    'height' => 'h-56',
    'labels' => 8,
])

@php
    $valueOf = fn (array $point, string $seriesKey): int => (int) ($point['values'][$seriesKey] ?? 0);

    $highestValue = 0;
    foreach ($points as $point) {
        foreach (array_keys($series) as $seriesKey) {
            $highestValue = max($highestValue, $valueOf($point, $seriesKey));
        }
    }

    $hasValues = $highestValue > 0;

    // Four gridline steps of a round size (1, 2, 2.5 or 5 times a power of ten, whole numbers only) that reach the highest value.
    $tickCount = 4;
    $roughTickSize = max(1, $highestValue / $tickCount);
    $magnitude = 10 ** (int) floor(log10($roughTickSize));
    $tickSize = (int) collect([1, 2, 2.5, 5, 10])
        ->map(fn (float|int $factor): float => $factor * $magnitude)
        ->first(fn (float $size): bool => $size >= $roughTickSize && floor($size) === $size);
    $axisMaximum = $tickSize * $tickCount;
    $ticks = array_reverse(range(0, $axisMaximum, $tickSize));

    $pointCount = count($points);
    $xOf = fn (int $index): float => $pointCount === 1 ? 50.0 : round($index / ($pointCount - 1) * 100, 3);
    $yOf = fn (int $value): float => round(100 - $value / $axisMaximum * 100, 3);

    $labelEvery = max(1, (int) ceil($pointCount / max(1, $labels)));
    $formatNumber = fn (int $number): string => number_format($number, 0, ',', ' ');
@endphp

<div {{ $attributes }}>
    @if ($hasValues)
        <div class="flex gap-3">
            {{-- Value axis --}}
            <div class="flex {{ $height }} flex-col justify-between text-end text-[10px] tabular-nums text-neutral-400 dark:text-neutral-500" aria-hidden="true">
                @foreach ($ticks as $tick)
                    <span class="-my-1.5 leading-3">{{ $formatNumber($tick) }}</span>
                @endforeach
            </div>

            <div class="min-w-0 flex-1">
                <div
                    class="relative {{ $height }}"
                    x-data="{ activePoint: null }"
                    x-on:mouseleave="activePoint = null"
                    role="img"
                    @if ($label) aria-label="{{ $label }}" @endif
                >
                    {{-- Gridlines --}}
                    <div class="pointer-events-none absolute inset-0 flex flex-col justify-between" aria-hidden="true">
                        @foreach ($ticks as $tick)
                            <div class="h-px bg-neutral-200 dark:bg-neutral-800"></div>
                        @endforeach
                    </div>

                    {{-- Lines --}}
                    <svg class="absolute inset-0 size-full overflow-visible" viewBox="0 0 100 100" preserveAspectRatio="none" aria-hidden="true">
                        @foreach ($series as $seriesKey => $part)
                            <polyline
                                wire:key="line-{{ $seriesKey }}"
                                class="{{ $part['color'] }}"
                                fill="none"
                                stroke="currentColor"
                                stroke-width="2"
                                stroke-linejoin="round"
                                stroke-linecap="round"
                                vector-effect="non-scaling-stroke"
                                points="{{ collect($points)->map(fn (array $point, int $index): string => $xOf($index).','.$yOf($valueOf($point, $seriesKey)))->implode(' ') }}"
                            />
                        @endforeach
                    </svg>

                    {{-- Crosshair, the dots of the hovered point and its tooltip --}}
                    @foreach ($points as $index => $point)
                        @php
                            $x = $xOf($index);
                        @endphp

                        <div wire:key="point-{{ $point['key'] ?? $point['label'] }}" class="pointer-events-none absolute inset-y-0" style="left: {{ $x }}%" x-show="activePoint === {{ $index }}" x-cloak aria-hidden="true">
                            <div class="absolute inset-y-0 w-px -translate-x-1/2 bg-neutral-300 dark:bg-neutral-600"></div>

                            @foreach ($series as $seriesKey => $part)
                                <span class="absolute size-2.5 -translate-x-1/2 -translate-y-1/2 rounded-full bg-current ring-2 ring-white dark:ring-neutral-900 {{ $part['color'] }}" style="top: {{ $yOf($valueOf($point, $seriesKey)) }}%"></span>
                            @endforeach

                            <div @class([
                                'absolute top-0 z-10 w-max min-w-28 rounded-lg border border-neutral-200 bg-white px-3 py-2 text-xs shadow-md dark:border-neutral-700 dark:bg-neutral-900',
                                'start-2' => $x < 50,
                                'end-2' => $x >= 50,
                            ])>
                                <p class="mb-1 text-neutral-500 dark:text-neutral-400">{{ $point['title'] ?? $point['label'] }}</p>
                                @foreach ($series as $seriesKey => $part)
                                    <p class="flex items-center gap-2">
                                        <span class="h-0.5 w-3 rounded-full bg-current {{ $part['color'] }}"></span>
                                        <span class="font-semibold tabular-nums text-neutral-900 dark:text-neutral-100">{{ $formatNumber($valueOf($point, $seriesKey)) }}</span>
                                        <span class="text-neutral-500 dark:text-neutral-400">{{ $part['label'] }}</span>
                                    </p>
                                @endforeach
                            </div>
                        </div>
                    @endforeach

                    {{-- Hover targets: one band per point, so the crosshair snaps to the nearest one --}}
                    <div class="absolute inset-y-0 flex" style="left: {{ $pointCount === 1 ? 0 : -50 / ($pointCount - 1) }}%; right: {{ $pointCount === 1 ? 0 : -50 / ($pointCount - 1) }}%">
                        @foreach ($points as $index => $point)
                            <div wire:key="point-target-{{ $point['key'] ?? $point['label'] }}" class="h-full flex-1" x-on:mouseenter="activePoint = {{ $index }}"></div>
                        @endforeach
                    </div>
                </div>

                {{-- Point labels --}}
                <div class="relative mt-2 h-4 text-[10px] text-neutral-400 dark:text-neutral-500" aria-hidden="true">
                    @foreach ($points as $index => $point)
                        @if ($index % $labelEvery === 0 || ($index === $pointCount - 1 && $index % $labelEvery >= $labelEvery / 2))
                            <span wire:key="point-label-{{ $point['key'] ?? $point['label'] }}" @class([
                                'absolute whitespace-nowrap',
                                '-translate-x-1/2' => $index > 0 && $index < $pointCount - 1,
                                '-translate-x-full' => $index === $pointCount - 1 && $pointCount > 1,
                            ]) style="left: {{ $xOf($index) }}%">{{ $point['label'] }}</span>
                        @endif
                    @endforeach
                </div>
            </div>
        </div>

        {{-- The same data as a table, for screen readers. A table ignores the 1px height of sr-only, so a
            wrapper hides it: otherwise its rows stretch the page. --}}
        <div class="sr-only">
            <table>
                @if ($label)
                    <caption>{{ $label }}</caption>
                @endif
                <thead>
                    <tr>
                        <th scope="col"><span class="sr-only">{{ $label }}</span></th>
                        @foreach ($series as $part)
                            <th scope="col">{{ $part['label'] }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($points as $point)
                        <tr wire:key="point-row-{{ $point['key'] ?? $point['label'] }}">
                            <th scope="row">{{ $point['title'] ?? $point['label'] }}</th>
                            @foreach (array_keys($series) as $seriesKey)
                                <td>{{ $valueOf($point, $seriesKey) }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @elseif (! is_null($empty))
        <p class="py-10 text-center text-sm text-neutral-500 dark:text-neutral-400">{{ $empty }}</p>
    @endif
</div>
