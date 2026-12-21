<?php

$series = [
    'sent' => ['label' => 'Sent', 'color' => 'bg-accent'],
    'failed' => ['label' => 'Failed', 'color' => 'bg-red-500'],
];

test('the bars are sized relative to the highest total and titled with their values', function () use ($series) {
    $this->blade('<x-bar-chart label="Sends" :series="$series" :bars="$bars" empty="Nothing" />', [
        'series' => $series,
        'bars' => [
            ['label' => 'Mon', 'values' => ['sent' => 3, 'failed' => 1]],
            ['label' => 'Tue', 'values' => ['sent' => 2]],
            ['label' => 'Wed', 'values' => []],
        ],
    ])
        ->assertSee('aria-label="Sends"', false)
        ->assertSee('title="Mon: Sent 3, Failed 1"', false)
        ->assertSee('title="Tue: Sent 2, Failed 0"', false)
        ->assertSeeInOrder(['height: 100%', 'height: 50%', 'height: 0%'], false)
        ->assertSeeInOrder(['Mon', 'Tue', 'Wed'])
        ->assertDontSee('Nothing');
});

test('the empty text is shown when every value is zero', function () use ($series) {
    $this->blade('<x-bar-chart :series="$series" :bars="$bars" empty="Nothing" />', [
        'series' => $series,
        'bars' => [['label' => 'Mon', 'values' => ['sent' => 0]]],
    ])
        ->assertSee('Nothing')
        ->assertDontSee('role="img"', false);
});

test('the legend lists the series with their colors', function () use ($series) {
    $this->blade('<x-bar-chart.legend :series="$series" />', ['series' => $series])
        ->assertSeeInOrder(['bg-accent', 'Sent', 'bg-red-500', 'Failed'], false);
});
