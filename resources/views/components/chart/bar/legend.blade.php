{{--
    The legend of an <x-chart.bar>, taking the same series: <x-chart.bar.legend :series="$series" />
--}}
@props([
    'series',
])

<div {{ $attributes->class('flex items-center gap-3 text-xs text-neutral-500 dark:text-neutral-400') }}>
    @foreach ($series as $part)
        <span class="inline-flex items-center gap-1.5">
            <span class="size-2.5 rounded-sm {{ $part['color'] }}"></span>
            {{ $part['label'] }}
        </span>
    @endforeach
</div>
