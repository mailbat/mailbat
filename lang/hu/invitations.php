<?php

return [
    'form' => [
        'meta' => [
            'title' => 'Felhasználó meghívása',
        ],
        'button' => 'Meghívás',
        'heading' => 'Felhasználó meghívása',
        'subheading' => 'A meghívott e-mailben kap egy linket, amellyel beállítja a jelszavát. A link :days napig érvényes.',
        'details' => 'Adatok',
        'name' => 'Név',
        'email' => 'E-mail-cím',
        'roles' => 'Szerepkörök',
        'roles_description' => 'A meghívott ezekből a szerepkörökből kapja a jogosultságait. Később is módosíthatod.',
        'submit' => 'Meghívó küldése',
        'sent' => 'A meghívót elküldtük ide: :email',
    ],
    'status' => [
        'invited' => 'Meghívva',
        'expired' => 'Lejárt meghívó',
        'invited_at' => 'Meghívó elküldve: :date',
    ],
    'resend' => 'Meghívó újraküldése',
    'resent' => 'Új meghívót küldtünk ide: :email. A korábbi link már nem működik.',
    'mail' => [
        'subject' => 'Meghívó a(z) :site felületére',
        'heading' => 'Meghívtak a(z) :site felületére',
        'body' => 'Szia :name! :inviter meghívott a(z) :site felületére. A gombra kattintva beállíthatod a jelszavadat, és rögtön be is léphetsz.',
        'button' => 'Jelszó beállítása',
        'expiry' => 'A link :days napig érvényes.',
        'ignore' => 'Ha nem számítottál erre a levélre, nyugodtan hagyd figyelmen kívül.',
    ],
    'page' => [
        'title' => 'Meghívó elfogadása',
        'heading' => 'Üdv a(z) :site felületén!',
        'description' => 'Állíts be egy jelszót a(z) :email címhez, és már be is léptetünk.',
        'submit' => 'Jelszó beállítása és belépés',
        'invalid_heading' => 'A meghívó nem érvényes',
        'invalid_description' => 'A link lejárt, már felhasználták, vagy újabb meghívó készült helyette. Kérj új meghívót attól, aki meghívott.',
        'login' => 'Tovább a belépéshez',
    ],
    'accepted' => 'A jelszavad beállítva, sikeresen beléptél.',
];
