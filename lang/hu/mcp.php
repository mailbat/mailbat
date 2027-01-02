<?php

return [
    'authorize' => [
        'title' => ':name összekapcsolása',
        'heading' => 'Összekapcsolod a(z) :name alkalmazást a Mailbattal?',
        'description' => 'A(z) :name a nevedben használhatja a Mailbatot: olvashatja és kezelheti a listáidat, feliratkozóidat és kampányaidat, amennyire a szerepköröd engedi.',
        'signed_in_as' => 'Bejelentkezve mint',
        'revoke' => 'A hozzáférést bármikor visszavonhatod a beállításaidban.',
        'redirect' => 'Átirányítás ide: :uri',
        'deny' => 'Mégse',
        'approve' => 'Engedélyezés',
    ],

    'subscriber_deleted' => 'A(z) :email feliratkozó törölve.',

    'errors' => [
        'email_mismatch' => 'Az e-mail cím nem ehhez a feliratkozóhoz tartozik, ezért semmi nem törlődött.',
        'not_found' => 'Nincs :id azonosítójú elem, vagy törölték.',
    ],
];
