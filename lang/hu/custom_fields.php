<?php

return [
    'meta' => [
        'title' => 'Egyedi mezők',
        'create_title' => 'Új egyedi mező',
        'edit_title' => 'Egyedi mező szerkesztése',
    ],
    'heading' => 'Egyedi mezők',
    'subheading' => 'A feliratkozók saját adatai (pl. város vagy cég). A mezők a feliratkozó szerkesztésénél külön kitölthetők, és merge tagként használhatók a levelekben.',
    'search' => 'Mezők keresése',
    'empty' => 'Még nincs egyedi mező.',
    'create' => 'Új mező',
    'back' => 'Vissza az egyedi mezőkhöz',
    'columns' => [
        'label' => 'Megnevezés',
        'key' => 'Kulcs',
        'type' => 'Típus',
        'subscribers' => 'Kitöltve',
        'actions' => 'Műveletek',
    ],
    'types' => [
        'text' => 'Szöveg',
        'number' => 'Szám',
        'date' => 'Dátum',
    ],
    'actions' => [
        'edit' => 'Szerkesztés',
        'delete' => 'Törlés',
    ],
    'delete' => [
        'heading' => 'Törlöd a mezőt?',
        'message' => 'A(z) „:label” mező definíciója törlődik. A feliratkozókhoz már mentett értékek megmaradnak, és „Egyéb adatok” között továbbra is szerkeszthetők.',
        'confirm' => 'Törlés',
        'deleted' => 'A(z) „:label” mezőt törölted.',
    ],
    'form' => [
        'details' => 'Részletek',
        'label' => 'Megnevezés',
        'label_placeholder' => 'pl. Város',
        'key' => 'Kulcs',
        'key_placeholder' => 'pl. city',
        'key_help' => 'Ez a merge tag neve (pl. :tag). Csak betűt, számot és aláhúzást tartalmazhat, és mentés után nem módosítható.',
        'key_locked' => 'A kulcs nem módosítható, mert a feliratkozók adatai ezen a néven vannak tárolva.',
        'type' => 'Típus',
        'save' => 'Mentés',
    ],
    'messages' => [
        'created' => 'Az egyedi mező létrejött.',
        'updated' => 'Az egyedi mező mentve.',
    ],
    'subscriber_form' => [
        'heading' => 'Egyedi mezők',
        'description' => 'Az Egyedi mezők menüpontban felvett adatok.',
    ],
];
