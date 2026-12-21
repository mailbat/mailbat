{{--
    The legend of an <x-chart.line>, taking the same series: <x-chart.line.legend :series="$series" />
--}}
@props([
    'series',
])

<div {{ $attributes->class('flex items-center gap-3 text-xs text-neutral-500 dark:text-neutral-400') }}>
    @foreach ($series as $part)
        <span class="inline-flex items-center gap-1.5">
            <span class="h-0.5 w-3 rounded-full bg-current {{ $part['color'] }}"></span>
            {{ $part['label'] }}
        </span>
    @endforeach
</div>
