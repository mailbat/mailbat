<?php

return [
    'meta' => [
        'title' => 'Vezérlőpult',
    ],
    'heading' => 'Vezérlőpult',
    'description' => 'Áttekintés a feliratkozókról és a kampányokról, az elmúlt :days nap adataival.',
    'period' => [
        'label' => 'Időszak',
        'option' => 'Elmúlt :days nap',
    ],
    'stats' => [
        'subscribers' => 'Aktív feliratkozók',
        'new_subscribers' => '+:count az elmúlt :days napban',
        'running_campaigns' => 'Futó kampányok',
        'paused_campaigns' => 'Szüneteltetve: :count',
        'sent' => 'Elküldött levelek (:days nap)',
        'failed' => 'Sikertelen: :count (:rate%)',
        'open_rate' => 'Megnyitási arány (:days nap)',
        'click_rate' => 'Kattintási arány: :rate%',
    ],
    'engagement' => [
        'heading' => 'Megnyitások és kattintások',
        'description' => 'Naponta, az összes kampány leveleiből, az elmúlt :days napban. Egy levél az első megnyitása és az első kattintása napján számít.',
        'opened' => 'Megnyitás',
        'clicked' => 'Kattintás',
        'empty' => 'Ebben az időszakban még nem nyitottak meg és nem kattintottak levelet.',
    ],
    'running' => [
        'heading' => 'Futó kampányok',
        'all' => 'Összes kampány',
        'empty' => 'Jelenleg nincs futó vagy szüneteltetett kampány.',
        'stats' => 'Statisztika',
        'columns' => [
            'name' => 'Név',
            'type' => 'Típus',
            'status' => 'Állapot',
            'in_progress' => 'Folyamatban',
            'sent' => 'Elküldve',
            'opened' => 'Megnyitás',
            'clicked' => 'Kattintás',
            'started_at' => 'Indítva',
        ],
    ],
    'deliverability' => [
        'heading' => 'Panaszok és visszapattanások',
        'description' => 'Az elmúlt :days nap spampanaszai és visszapattanásai az ezalatt kiküldött összes levélhez képest. A Gmail és a Yahoo :limit alatti panaszarányt vár.',
        'campaign_warning' => 'A(z) „:campaign” kampány átlépte a határt: :complaint_rate spampanasz, :bounce_rate végleges visszapattanás.',
        'view' => 'Statisztika megnyitása',
    ],
];
