<?php

return [
    'authorize' => [
        'title' => ':name összekapcsolása',
        'heading' => 'Összekapcsolod a(z) :name alkalmazást a Mailbattal?',
        'description' => 'A(z) :name a nevedben használhatja a Mailbatot: olvashatja és kezelheti a listáidat, feliratkozóidat és kampányaidat, amennyire a szerepköröd engedi.',
        'verified' => 'Azonosítva: :host – az alkalmazás ott tette közzé a nevét és a visszatérési címét.',
        'unverified' => 'Ezt a nevet az alkalmazás maga adta meg. Csak akkor engedélyezd, ha te kapcsoltad össze.',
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
