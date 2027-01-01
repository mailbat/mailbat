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
            'preferences' => 'Vagy válaszd ki, mely leveleinket kéred',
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
        'reason' => [
            'question' => 'Elárulod, miért iratkoztál le? (nem kötelező)',
            'button' => 'Elküldöm',
            'thanks_heading' => 'Köszönjük, hogy elmondtad',
            'thanks_body' => 'A válaszod segít jobb leveleket írni. Leiratkoztál, nincs több teendőd.',
        ],
        'reasons' => [
            'too_many' => 'Túl sok levelet kapok',
            'not_relevant' => 'A levelek nem nekem szólnak',
            'no_longer_interested' => 'Már nem érdekel a téma',
            'never_signed_up' => 'Nem is iratkoztam fel',
            'other' => 'Más okból',
        ],
        'no_reason' => 'Nem adott meg okot',
    ],
    'preferences' => [
        'mail' => [
            'link' => 'Feliratkozás beállításai',
        ],
        'form' => [
            'heading' => 'A feliratkozásod',
            'body' => 'A(z) :email beállításai.',
            'saved' => 'A beállításaidat elmentettük.',
            'name_heading' => 'A neved',
            'lists_heading' => 'A levelek, amelyeket kapsz',
            'lists_body' => 'Vedd ki a pipát egy lista mellől, ha nem kéred többé a leveleit. Ha mindegyik mellől kiveszed, minden levelünkről leiratkozol.',
            'no_lists' => 'Egyik listánkon sem vagy rajta.',
            'awaiting_confirmation' => 'A megerősítésedre vár',
            'bounced' => 'Erre a címre nem tudtuk kézbesíteni a leveleinket, ezért nem kap tőlünk levelet. A listáidat itt nem lehet módosítani.',
            'unsubscribed' => 'Minden levelünkről leiratkoztál. Pipálj be egy listát, ha újra kéred a leveleit.',
            'save' => 'Mentés',
            'data_heading' => 'Az adataid',
            'data_body' => 'Letöltheted mindazt, amit rólad tárolunk, vagy véglegesen törölheted.',
            'export' => 'Adataim letöltése',
            'delete' => 'Adataim törlése',
        ],
        'deletion' => [
            'heading' => 'Az adataid törlése',
            'body' => 'Véglegesen töröljük mindazt, amit a(z) :email címről tárolunk: a nevedet, a listáidat és a kapott leveleid nyilvántartását. Több levelet nem kapsz tőlünk. Ez nem vonható vissza.',
            'button' => 'Adataim végleges törlése',
            'cancel' => 'Vissza a beállításaimhoz',
        ],
        'deleted' => [
            'heading' => 'Az adataidat töröltük',
            'body' => 'A(z) :email címről már semmilyen adatot nem tárolunk, és több levelet nem kapsz tőlünk.',
        ],
        'invalid' => [
            'heading' => 'Érvénytelen link',
            'body' => 'Ez a link érvénytelen. Használd a legutóbbi levelünk alján található linket.',
        ],
    ],
];
