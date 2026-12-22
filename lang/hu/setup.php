<?php

return [
    'locked' => [
        'title' => 'A beállítás zárolva van',
        'heading' => 'A beállításhoz a titkos cím kell',
        'body' => 'Hogy egy új telepítést senki más ne vehessen át, a beállító varázsló csak a szerveren kiírt címről nyílik meg.',
        'server' => 'A szerveren az alkalmazás mappájában futtasd ezt, és kiírja a címet:',
        'docker' => 'Dockernél a cím az app konténer kimenetében is ott van (docker compose logs app), vagy írasd ki ezzel:',
    ],
    'meta' => [
        'title' => 'Első beállítás',
    ],
    'heading' => 'Üdv a Mailbatben!',
    'subheading' => 'Néhány lépésben beállítjuk az alkalmazást: létrehozzuk az első adminisztrátort, és megadjuk a stabil működéshez szükséges adatokat. Minden később módosítható a Rendszerbeállításokban.',
    'progress' => 'Lépés :current / :total',
    'steps' => [
        'account' => 'Admin fiók',
        'site' => 'Oldal',
        'mail' => 'Levelezés',
        'sending' => 'Küldés',
        'summary' => 'Összegzés',
    ],
    'account' => [
        'heading' => 'Az első adminisztrátor',
        'description' => 'Ez a felhasználó megkapja az összes jogosultságot (super admin), és később ő hívhatja meg a többieket.',
        'name' => 'Név',
        'email' => 'E-mail-cím',
        'password' => 'Jelszó',
        'password_confirmation' => 'Jelszó megerősítése',
    ],
    'site' => [
        'heading' => 'Az oldal adatai',
        'description' => 'Ezek jelennek meg a leveleken és a nyilvános oldalakon. Az oldal címe (URL) azért fontos, mert a leiratkozó, megerősítő és követő linkek ebből készülnek.',
    ],
    'mail' => [
        'heading' => 'Levelezés',
        'description' => 'A levelek küldéséhez használt SMTP szerver és a feladó. Az SMTP szervert kihagyhatod, ha a .env fájlban már beállítottad: ilyenkor az marad érvényben.',
        'host_help' => 'pl. smtp.example.com. Üresen hagyva a .env fájl levelezési beállításai maradnak érvényben.',
    ],
    'sending' => [
        'heading' => 'Küldés és lábléc',
        'description' => 'Ezek nem kötelezők, de a kampányok előtt érdemes kitölteni őket.',
    ],
    'summary' => [
        'heading' => 'Minden készen áll',
        'description' => 'Ellenőrizd az adatokat. A Befejezés gombra kattintva létrehozzuk az admin fiókot, a jogosultságokat és a beállításokat, majd beléptetünk.',
        'admin' => 'Admin fiók',
        'not_set' => 'Nincs megadva',
        'env_mail' => 'A .env fájl beállításai',
        'once' => 'A befejezés után ez az oldal nem lesz többé elérhető.',
    ],
    'next' => 'Tovább',
    'back' => 'Vissza',
    'finish' => 'Befejezés',
    'finished' => 'A beállítás kész, üdv a Mailbatben!',
];
