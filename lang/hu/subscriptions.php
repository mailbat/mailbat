<?php

return [
    'privacy_policy' => 'Adatkezelési tájékoztató',
    'mail' => [
        'subject' => 'Erősítsd meg a feliratkozásod – :list',
        'heading' => 'Erősítsd meg a feliratkozásod',
        'body' => 'Feliratkoztattak a(z) „:list” listára. Ahhoz, hogy leveleket kapj, kérjük, erősítsd meg, hogy tényleg szeretnél feliratkozni.',
        'button' => 'Feliratkozás megerősítése',
        'expiry' => 'A link :days napig érvényes.',
        'ignore' => 'Ha nem te iratkoztál fel, hagyd figyelmen kívül ezt a levelet: megerősítés nélkül nem küldünk neked több levelet.',
    ],
    'page' => [
        'pending' => [
            'heading' => 'Feliratkozás megerősítése',
            'body' => 'Erősítsd meg, hogy a(z) :email címre szeretnél leveleket kapni a(z) „:list” listáról.',
            'button' => 'Megerősítem a feliratkozást',
        ],
        'confirmed' => [
            'heading' => 'Köszönjük, megerősítetted a feliratkozásod!',
            'body' => 'A(z) :email cím mostantól megkapja a(z) „:list” lista leveleit.',
        ],
        'already_confirmed' => [
            'heading' => 'A feliratkozásod már meg van erősítve',
            'body' => 'A(z) :email cím már megkapja a(z) „:list” lista leveleit, nincs további teendőd.',
        ],
        'not_confirmable' => [
            'heading' => 'A feliratkozás nem erősíthető meg',
            'body' => 'Ez a cím időközben leiratkozott vagy nem kézbesíthető, ezért a feliratkozás nem erősíthető meg.',
        ],
        'invalid' => [
            'heading' => 'Érvénytelen vagy lejárt link',
            'body' => 'Ez a megerősítő link érvénytelen vagy lejárt. Kérj új meghívót attól, aki feliratkoztatott.',
        ],
    ],
    'unsubscribe' => [
        'mail' => [
            'reason' => 'Ezt a levelet azért kaptad, mert feliratkoztál a leveleinkre. Ha nem szeretnél több levelet kapni,',
            'link' => 'itt leiratkozhatsz.',
        ],
        'pending' => [
            'heading' => 'Leiratkozás',
            'body' => 'Biztosan leiratkozol? A(z) :email cím ezután nem kap tőlünk több levelet.',
            'button' => 'Leiratkozom',
        ],
        'unsubscribed' => [
            'heading' => 'Sikeresen leiratkoztál',
            'body' => 'A(z) :email cím mostantól nem kap tőlünk több levelet.',
        ],
        'already_unsubscribed' => [
            'heading' => 'Már leiratkoztál',
            'body' => 'A(z) :email cím már nem kap tőlünk leveleket, nincs további teendőd.',
        ],
        'invalid' => [
            'heading' => 'Érvénytelen link',
            'body' => 'Ez a leiratkozó link érvénytelen. Használd a legutóbbi levelünk alján található linket.',
        ],
    ],
];
