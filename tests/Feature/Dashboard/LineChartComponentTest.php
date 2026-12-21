<?php

$series = [
    'opened' => ['label' => 'Opens', 'color' => 'text-blue-600'],
    'clicked' => ['label' => 'Clicks', 'color' => 'text-orange-600'],
];

test('the lines are scaled to a round axis maximum above the highest value', function () use ($series) {
    $view = $this->blade('<x-chart.line label="Engagement" :series="$series" :points="$points" empty="Nothing" />', [
        'series' => $series,
        'points' => [
            ['label' => 'Mon', 'values' => ['opened' => 7, 'clicked' => 2]],
            ['label' => 'Tue', 'values' => ['opened' => 0]],
            ['label' => 'Wed', 'values' => ['opened' => 4, 'clicked' => 1]],
        ],
    ]);

    // The highest value is 7: four steps of 2 make an axis of 0 to 8.
    $view->assertSee('aria-label="Engagement"', false)
        ->assertSeeInOrder(['8', '6', '4', '2', '0'])
        ->assertSee('points="0,12.5 50,100 100,50"', false)
        ->assertSee('points="0,75 50,100 100,87.5"', false)
        ->assertDontSee('Nothing');
});

test('each point has a tooltip and a table row with every series value', function () use ($series) {
    $view = $this->blade('<x-chart.line :series="$series" :points="$points" />', [
        'series' => $series,
        'points' => [
            ['label' => '12.20', 'title' => 'Dec 20.', 'values' => ['opened' => 1234, 'clicked' => 56]],
        ],
    ]);

    $view->assertSeeInOrder(['Dec 20.', '1 234', 'Opens', '56', 'Clicks'])
        ->assertSeeInOrder(['<th scope="row">Dec 20.</th>', '<td>1234</td>', '<td>56</td>'], false);
});

test('only some point labels are shown when there are many points', function () use ($series) {
    $points = array_map(fn (int $day): array => ['label' => sprintf('day-%02d', $day), 'values' => ['opened' => 1]], range(1, 30));

    $view = $this->blade('<x-chart.line :series="$series" :points="$points" :labels="5" />', ['series' => $series, 'points' => $points]);

    // Every 6th label from the first, and the last one, which is far enough from the 25th.
    $view->assertSeeInOrder(['>day-01</span>', '>day-07</span>', '>day-13</span>', '>day-19</span>', '>day-25</span>', '>day-30</span>'], false)
        ->assertDontSee('>day-02</span>', false);
});

test('the empty text is shown when every value is zero', function () use ($series) {
    $view = $this->blade('<x-chart.line :series="$series" :points="$points" empty="Nothing" />', [
        'series' => $series,
        'points' => [['label' => 'Mon', 'values' => ['opened' => 0, 'clicked' => 0]]],
    ]);

    $view->assertSee('Nothing')->assertDontSee('<svg', false);
});

test('the legend lists the series with their colors', function () use ($series) {
    $view = $this->blade('<x-chart.line.legend :series="$series" />', ['series' => $series]);

    $view->assertSeeInOrder(['text-blue-600', 'Opens', 'text-orange-600', 'Clicks'], false);
});
