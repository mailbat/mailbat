<?php

return [
    'meta' => ['title' => 'API tokenek'],
    'heading' => 'API tokenek',
    'subheading' => 'A külső rendszerek (webshop, CRM) tokennel vehetnek fel feliratkozókat a REST API-n keresztül. A tokent az "Authorization: Bearer <token>" fejlécben küldd az /api/v1 végpontoknak.',
    'create' => 'Új token',
    'empty' => 'Még nincs API token.',
    'never_used' => 'Soha',
    'no_expiry' => 'Nem jár le',
    'expired' => 'Lejárt',
    'columns' => [
        'name' => 'Név',
        'token' => 'Token',
        'abilities' => 'Jogosultságok',
        'last_used' => 'Utoljára használva',
        'expires' => 'Lejárat',
        'actions' => 'Műveletek',
    ],
    'abilities' => [
        'subscribers_read' => 'Feliratkozók olvasása',
        'subscribers_write' => 'Feliratkozók felvétele és módosítása, listatagságok kezelése',
        'subscribers_delete' => 'Feliratkozók törlése',
        'lists_read' => 'Levelezőlisták olvasása',
    ],
    'form' => [
        'name' => 'Név',
        'name_placeholder' => 'pl. Webshop',
        'abilities' => 'Jogosultságok',
        'expires' => 'Lejárat',
        'days' => ':days nap',
        'create' => 'Token létrehozása',
    ],
    'new_token' => [
        'heading' => 'Az új token',
        'description' => 'Másold ki most: biztonsági okból csak egyszer látható, később nem olvasható vissza.',
        'copy' => 'Másolás',
        'copied' => 'Kimásolva',
        'dismiss' => 'Kimásoltam',
    ],
    'actions' => ['revoke' => 'Visszavonás'],
    'revoke' => [
        'heading' => 'Visszavonod a tokent?',
        'message' => 'A(z) ":name" token azonnal megszűnik működni: a használó rendszer többé nem hívhatja az API-t.',
        'confirm' => 'Visszavonás',
    ],
    'messages' => [
        'created' => 'A token létrejött.',
        'revoked' => 'Visszavontad a(z) ":name" tokent.',
    ],
    'errors' => [
        'unauthenticated' => 'Az API token hiányzik, hibás vagy lejárt.',
        'forbidden' => 'Az API tokennek nincs ":ability" jogosultsága.',
        'list_archived' => 'A levelezőlista archivált.',
        'invalid_attribute_value' => 'Az érték csak szöveg, szám vagy logikai érték lehet, legfeljebb 1000 karakter.',
        'invalid_attribute_key' => 'A kulcs csak betűt, számot, szóközt, aláhúzást és kötőjelet tartalmazhat (legfeljebb 64 karakter).',
    ],
];
