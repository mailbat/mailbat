{{--
    The spam complaint and the hard bounce rate side by side, coloured by how they stand against the limits of the big
    mailbox providers (see MeasureDeliverability).

    Usage:
    <x-deliverability-rates :rates="app(MeasureDeliverability::class)->forCampaign($campaign)" />
--}}
@props([
    'rates',
])

@php
    $levelClasses = [
        'ok' => 'text-neutral-900 dark:text-neutral-100',
        'warning' => 'text-amber-600 dark:text-amber-400',
        'danger' => 'text-red-600 dark:text-red-400',
    ];

    $figures = [
        [
            'key' => 'complaints',
            'label' => __('campaigns.deliverability.complaint_rate'),
            'rate' => $rates['complaint_rate'],
            'level' => $rates['complaint_level'],
            'note' => trans_choice('campaigns.deliverability.complaints', $rates['complaints'], ['count' => number_format($rates['complaints'], 0, ',', ' ')]),
            'limits' => __('campaigns.deliverability.limits', ['target' => \App\Actions\MeasureDeliverability::format(\App\Actions\MeasureDeliverability::COMPLAINT_TARGET), 'limit' => \App\Actions\MeasureDeliverability::format(\App\Actions\MeasureDeliverability::COMPLAINT_LIMIT)]),
        ],
        [
            'key' => 'bounces',
            'label' => __('campaigns.deliverability.bounce_rate'),
            'rate' => $rates['bounce_rate'],
            'level' => $rates['bounce_level'],
            'note' => __('campaigns.deliverability.bounces', ['hard' => number_format($rates['hard_bounces'], 0, ',', ' '), 'soft' => number_format($rates['soft_bounces'], 0, ',', ' ')]),
            'limits' => __('campaigns.deliverability.limits', ['target' => \App\Actions\MeasureDeliverability::format(\App\Actions\MeasureDeliverability::BOUNCE_TARGET), 'limit' => \App\Actions\MeasureDeliverability::format(\App\Actions\MeasureDeliverability::BOUNCE_LIMIT)]),
        ],
    ];
@endphp

<div {{ $attributes->class('grid gap-4 sm:grid-cols-2') }}>
    @foreach ($figures as $figure)
        <div data-test="deliverability-{{ $figure['key'] }}" data-level="{{ $figure['level'] }}">
            <p class="text-sm text-neutral-500 dark:text-neutral-400">{{ $figure['label'] }}</p>
            <p @class(['mt-1 text-2xl font-semibold tabular-nums', $levelClasses[$figure['level']]])>{{ \App\Actions\MeasureDeliverability::format($figure['rate']) }}</p>
            <p class="mt-1 text-xs text-neutral-500 dark:text-neutral-400">{{ $figure['note'] }} · {{ $figure['limits'] }}</p>
        </div>
    @endforeach
</div>

@if ($rates['sent'] > 0 && $rates['sent'] < \App\Actions\MeasureDeliverability::MIN_SENT_FOR_WARNING)
    <p class="mt-4 text-xs text-neutral-500 dark:text-neutral-400">{{ __('campaigns.deliverability.too_few', ['count' => \App\Actions\MeasureDeliverability::MIN_SENT_FOR_WARNING]) }}</p>
@endif
