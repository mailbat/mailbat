<?php

return [
    'scheduler' => [
        'stopped' => 'Az ütemező :minutes perce nem futott (utoljára: :time).',
        'never' => 'Az ütemező az elmúlt :minutes percben nem futott.',
        'effect' => 'A kampánylevelek nem kerülnek sorba, és a bounce-postafiók, a mentések és a takarítás sem futnak.',
        'help' => 'Ellenőrizd, hogy a <code>php artisan schedule:run</code> percenként fut-e: a szerver cron-bejegyzését, Dockerrel az ütemező konténert.',
    ],
    'worker' => [
        'stopped' => 'A queue worker :minutes perce nem futott (utoljára: :time).',
        'never' => 'A queue worker az elmúlt :minutes percben nem futott.',
        'effect' => 'A sorba állított levelek, importok és webhookok várakoznak.',
        'help' => 'Ellenőrizd, hogy fut-e a <code>php artisan queue:work</code>: a szerver Supervisor-programját, Dockerrel a worker konténert.',
    ],
    'ask_admin' => 'Szólj a szerver rendszergazdájának.',
    'queued' => '{1} A kampány 1 levele vár a sorban a workerre.|[2,*] A kampány :count levele vár a sorban a workerre.',
];
