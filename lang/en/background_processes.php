<?php

return [
    'scheduler' => [
        'stopped' => 'The scheduler has not run for :minutes minutes (last at :time).',
        'never' => 'The scheduler has not run in the last :minutes minutes.',
        'effect' => 'Campaign emails are not queued, and the bounce mailbox, the backups and the cleanup do not run either.',
        'help' => 'Check that <code>php artisan schedule:run</code> runs every minute: the cron entry of the server, or the scheduler container with Docker.',
    ],
    'worker' => [
        'stopped' => 'The queue worker has not run for :minutes minutes (last at :time).',
        'never' => 'The queue worker has not run in the last :minutes minutes.',
        'effect' => 'Queued emails, imports and webhooks wait.',
        'help' => 'Check that <code>php artisan queue:work</code> runs: the Supervisor program of the server, or the worker container with Docker.',
    ],
    'ask_admin' => 'Tell the administrator of the server.',
    'queued' => '{1} 1 email of this campaign is in the queue, waiting for the worker.|[2,*] :count emails of this campaign are in the queue, waiting for the worker.',
];
