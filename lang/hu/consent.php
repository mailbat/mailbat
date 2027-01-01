<?php

return [
    'heading' => 'Hozzájárulás naplója',
    'description' => 'Mikor, honnan és milyen forrásból került a feliratkozó az egyes listákra, és mikor erősítette meg a címét.',
    'columns' => [
        'list' => 'Lista',
        'subscribed' => 'Feliratkozás',
        'source' => 'Forrás',
        'confirmed' => 'Megerősítés',
    ],
    'sources' => [
        'form' => 'Feliratkozási űrlap',
        'import' => 'Importálás',
        'admin' => 'Felhasználó vette fel',
        'api' => 'API (külső rendszer)',
        'preferences' => 'Beállítóoldal',
    ],
    'unknown_source' => 'Ismeretlen',
    'not_confirmed' => 'Még nem erősítette meg',
    'no_confirmation_needed' => 'Nem szükséges',
];
