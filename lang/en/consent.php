<?php

return [
    'heading' => 'Consent log',
    'description' => 'When, from where and through which source the subscriber joined each list, and when they confirmed their address.',
    'columns' => [
        'list' => 'List',
        'subscribed' => 'Subscribed',
        'source' => 'Source',
        'confirmed' => 'Confirmed',
    ],
    'sources' => [
        'form' => 'Subscription form',
        'import' => 'Import',
        'admin' => 'Added by a user',
        'api' => 'API (external system)',
        'preferences' => 'Preferences page',
    ],
    'unknown_source' => 'Unknown',
    'not_confirmed' => 'Not confirmed yet',
    'no_confirmation_needed' => 'Not required',
];
