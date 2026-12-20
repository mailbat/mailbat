<?php

return [
    'meta' => [
        'title' => 'Rendszerbeállítások',
    ],
    'heading' => 'Rendszerbeállítások',
    'subheading' => 'Az alkalmazás egészére vonatkozó beállítások.',
    'groups' => [
        'site' => [
            'label' => 'Oldal',
            'description' => 'Az oldal alapadatai.',
        ],
        'mail' => [
            'label' => 'Levelezés',
            'description' => 'A levelek küldéséhez használt SMTP szerver adatai.',
        ],
    ],
    'fields' => [
        'site' => [
            'name' => ['label' => 'Oldal neve'],
            'url' => ['label' => 'Oldal címe (URL)'],
            'contact_email' => ['label' => 'Kapcsolattartási e-mail-cím'],
        ],
        'mail' => [
            'host' => ['label' => 'SMTP szerver', 'help' => 'pl. smtp.example.com'],
            'port' => ['label' => 'Port'],
            'encryption' => ['label' => 'Titkosítás'],
            'username' => ['label' => 'Felhasználónév'],
            'password' => ['label' => 'Jelszó'],
            'from_address' => ['label' => 'Feladó e-mail-címe'],
            'from_name' => ['label' => 'Feladó neve'],
        ],
    ],
    'options' => [
        'none' => 'Nincs',
    ],
    'secret' => [
        'placeholder_set' => 'Beállítva – hagyd üresen, ha nem változik',
        'placeholder_unset' => 'Nincs beállítva',
        'clear' => 'Törlés',
        'cleared' => 'Mentéskor törlődik',
        'undo' => 'Mégse',
    ],
    'test_mail' => [
        'heading' => 'Tesztlevél',
        'description' => 'Küldj egy tesztlevelet, hogy ellenőrizd a levelezési beállításokat. A levél a mentett beállításokkal megy ki, ezért előbb mentsd el a módosításokat.',
        'recipient' => 'Címzett',
        'send' => 'Tesztlevél küldése',
        'sending' => 'Küldés…',
        'sent' => 'A tesztlevelet elküldtük ide: :email',
        'failed' => 'Nem sikerült elküldeni a levelet: :error',
        'mail' => [
            'subject' => 'Tesztlevél – :site',
            'heading' => 'Működik a levélküldés!',
            'body' => 'Ezt a levelet a(z) :site rendszerbeállításaiból küldték, hogy ellenőrizzék a levelezési beállításokat. Ha megkaptad, minden rendben van.',
            'details' => 'Küldte: :user, :time',
        ],
    ],
    'save' => 'Mentés',
    'saved' => 'A beállítások mentve.',
    'read_only' => 'A beállításokat csak megtekintheted, módosításukhoz nincs jogosultságod.',
];
