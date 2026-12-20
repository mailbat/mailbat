<?php

return [
    'meta' => [
        'title' => 'Felhasználók',
    ],
    'heading' => 'Felhasználók',
    'subheading' => 'A rendszerben regisztrált felhasználók listája.',
    'search' => 'Keresés név vagy e-mail-cím alapján',
    'columns' => [
        'name' => 'Név',
        'email' => 'E-mail-cím',
        'roles' => 'Szerepkörök',
        'status' => 'Állapot',
        'created_at' => 'Regisztráció',
    ],
    'status' => [
        'verified' => 'Megerősítve',
        'unverified' => 'Nincs megerősítve',
    ],
    'empty' => 'Nincs a keresésnek megfelelő felhasználó.',
    'actions' => [
        'roles' => 'Szerepkörök',
    ],
    'roles' => [
        'meta' => [
            'title' => 'Felhasználó szerepkörei',
        ],
        'back' => 'Vissza a felhasználókhoz',
        'heading' => 'Szerepkörök hozzárendelése',
        'subheading' => 'Válaszd ki, milyen szerepkörei legyenek a felhasználónak. A jogosultságait a szerepköreiből kapja.',
        'label' => 'Szerepkörök',
        'permission_count' => ':count jogosultság',
        'empty' => 'Még nincs szerepkör.',
        'create_role' => 'Szerepkör létrehozása',
        'save' => 'Mentés',
        'saved' => 'A felhasználó szerepkörei mentve.',
        'super_admin_only' => 'A super-admin szerepkört csak super-admin adhatja meg vagy veheti el.',
        'last_super_admin' => 'Ő az egyetlen super-admin, ezért ez a szerepkör nem vehető el tőle.',
    ],
];
