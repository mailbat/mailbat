<?php

return [
    'meta' => [
        'title' => 'Dashboard',
    ],
    'heading' => 'Dashboard',
    'description' => 'An overview of your subscribers and campaigns, with the data of the last :days days.',
    'period' => [
        'label' => 'Period',
        'option' => 'Last :days days',
    ],
    'stats' => [
        'subscribers' => 'Active subscribers',
        'new_subscribers' => '+:count in the last :days days',
        'running_campaigns' => 'Running campaigns',
        'paused_campaigns' => 'Paused: :count',
        'sent' => 'Emails sent (:days days)',
        'failed' => 'Failed: :count (:rate%)',
        'open_rate' => 'Open rate (:days days)',
        'click_rate' => 'Click rate: :rate%',
    ],
    'engagement' => [
        'heading' => 'Opens and clicks',
        'description' => 'Per day, across the emails of all campaigns, over the last :days days. An email counts on the day of its first open and its first click.',
        'opened' => 'Opens',
        'clicked' => 'Clicks',
        'empty' => 'No emails were opened or clicked in this period yet.',
    ],
    'running' => [
        'heading' => 'Running campaigns',
        'all' => 'All campaigns',
        'empty' => 'There are no running or paused campaigns right now.',
        'stats' => 'Statistics',
        'columns' => [
            'name' => 'Name',
            'type' => 'Type',
            'status' => 'Status',
            'in_progress' => 'In progress',
            'sent' => 'Sent',
            'opened' => 'Opened',
            'clicked' => 'Clicked',
            'started_at' => 'Started',
        ],
    ],
    'deliverability' => [
        'heading' => 'Complaints and bounces',
        'description' => 'The spam complaints and bounces of the last :days days against all the emails sent in them. Gmail and Yahoo expect the complaints to stay under :limit.',
        'campaign_warning' => 'The campaign ":campaign" is over the limit: :complaint_rate spam complaints, :bounce_rate hard bounces.',
        'view' => 'View statistics',
    ],
];
