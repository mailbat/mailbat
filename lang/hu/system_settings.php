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
        'footer' => [
            'label' => 'Lábléc',
            'description' => 'A feladó cégadatai és postai címe, amely minden kampánylevél alján megjelenik a leiratkozó link mellett. Kereskedelmi levélnél jogszabály (GDPR, CAN-SPAM) írja elő a feladó azonosítását és postai címét. Üresen hagyva nem jelenik meg semmi.',
        ],
        'sending' => [
            'label' => 'Küldés',
            'description' => 'A kampánylevelek küldési sebességének felső határa, hogy a levelezőszolgáltató ne tiltson le egy nagy kiküldésnél. Üresen hagyva nincs korlát. A korlát fölötti levelek nem vesznek el: a következő percekben mennek ki, a legrégebben esedékesek először.',
        ],
        'tracking' => [
            'label' => 'Követés',
            'description' => 'A nyitáskövetés egy láthatatlan kép a levél alján, amelynek betöltődése jelzi a megnyitást. Az Apple Mail adatvédelmi funkciója (MPP) előre betölti ezeket a képeket, ezért a nyitási adatok torzak, és adatvédelmi szempontból is kényesek. Kikapcsolva egyik kampány levelében sincs követőkép, a kattintáskövetés pedig működik tovább.',
        ],
        'bounces' => [
            'label' => 'Visszapattanások',
            'description' => 'A visszapattanások és spampanaszok a küldőszolgáltató webhookján érkeznek, vagy sima SMTP-szerver esetén egy bounce-postafiókból. A Mailgun és a SendGrid aláírja az értesítéseit; ha megadod a kulcsukat, csak az aláírt értesítéseket fogadjuk el. Nélküle a webhook-cím titkos tokenje véd.',
        ],
        'retention' => [
            'label' => 'Adatmegőrzés',
            'description' => 'A régi naplóadatok minden éjjel törlődnek, hogy az adatbázis ne nőjön korlátlanul. Add meg, hány napig maradjanak meg; ha üresen hagysz egy mezőt, azok az adatok örökre megmaradnak. A kampánystatisztika (kiküldött, megnyitott, kattintott levelek, legtöbbet kattintott linkek) sosem törlődik.',
        ],
        'backups' => [
            'label' => 'Mentések',
            'description' => 'Minden éjjel 02:30-kor (UTC) az adatbázis, a feltöltött képek és az APP_KEY egy fájlba mentődik, és a telepítők minden frissítés előtt is készítenek egyet. A mentések ezen a szerveren vannak: rendszeresen másold őket máshová is, mert ha maga a szerver vész el, ezek sem segítenek. Az APP_KEY-t is tartalmazzák, amellyel a tárolt SMTP-jelszó visszafejthető, ezért ugyanúgy vigyázz rájuk, mint a szerverre.',
        ],
    ],
    'fields' => [
        'site' => [
            'name' => ['label' => 'Oldal neve'],
            'url' => ['label' => 'Oldal címe (URL)'],
            'contact_email' => ['label' => 'Kapcsolattartási e-mail-cím'],
            'timezone' => ['label' => 'Időzóna', 'help' => 'Ebben az időzónában adod meg és látod a kampányok ütemezett indulását. Az időpontokat az alkalmazás UTC-ben tárolja.'],
            'privacy_policy_url' => ['label' => 'Adatkezelési tájékoztató linkje', 'help' => 'A feliratkozási, megerősítő és leiratkozási oldalakon, valamint a beágyazott űrlapokon jelenik meg. Üresen hagyva nincs link.'],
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
        'footer' => [
            'company_name' => ['label' => 'Cégnév', 'help' => 'pl. Példa Kft.'],
            'address' => ['label' => 'Postai cím', 'help' => 'Több sorba is írhatod, pl. irányítószám és város, majd az utca és házszám.'],
            'details' => ['label' => 'További cégadatok', 'help' => 'pl. cégjegyzékszám, adószám, székhely. Soronként jelenik meg.'],
        ],
        'sending' => [
            'per_minute' => ['label' => 'Legfeljebb ennyi levél percenként', 'help' => 'pl. 60'],
            'per_hour' => ['label' => 'Legfeljebb ennyi levél óránként', 'help' => 'A szolgáltatód óránkénti vagy napi limitje alapján, pl. 1000'],
        ],
        'tracking' => [
            'opens' => ['label' => 'Nyitáskövetés', 'help' => 'Kikapcsolva a nyitási statisztika üres marad, és a szegmensekben a megnyitás szerinti feltételek sem használhatók megbízhatóan.'],
            'machine_filter' => ['label' => 'Gépi megnyitások és kattintások kihagyása', 'help' => 'A céges levelezők biztonsági szkennerei a levél megérkezése után másodpercekkel minden linkre rákattintanak, az Apple Mail Privacy Protection pedig előre betölti a képeket. Bekapcsolva ezeket felismerjük (ismert szkennerek, a küldés utáni másodpercekben érkező vagy egyszerre több linkre jövő kattintások, az Apple képszerverei), és kihagyjuk a megnyitási és kattintási statisztikából, az A/B tesztből és a szegmensekből; a kampánystatisztika mutatja, hányat hagytunk ki.'],
        ],
        'bounces' => [
            'mailgun_signing_key' => ['label' => 'Mailgun – HTTP webhook signing key', 'help' => 'Mailgun: Sending → Webhooks → HTTP webhook signing key.'],
            'return_path' => ['label' => 'Return-Path cím', 'help' => 'Minden levél borítékfeladója: a levelezőszerverek ide küldik a visszapattanó leveleket, pl. bounces@example.com. Olyan domaint használj, amelyet az SPF-rekordod lefed. Ha üres, a feladó címe lesz az.'],
            'mailbox_protocol' => ['label' => 'Bounce-postafiók'],
            'mailbox_host' => ['label' => 'Postafiók szervere', 'help' => 'pl. imap.example.com'],
            'mailbox_port' => ['label' => 'Postafiók portja', 'help' => 'Üresen a szokásos port: IMAP 993 (SSL) vagy 143, POP3 995 (SSL) vagy 110.'],
            'mailbox_encryption' => ['label' => 'Postafiók titkosítása'],
            'mailbox_username' => ['label' => 'Postafiók felhasználóneve'],
            'mailbox_password' => ['label' => 'Postafiók jelszava'],
            'sendgrid_verification_key' => ['label' => 'SendGrid – Verification key', 'help' => 'SendGrid: Settings → Mail Settings → Event Webhook → Signed Event Webhook (a nyilvános kulcs).'],
        ],
        'retention' => [
            'webhook_deliveries' => ['label' => 'Webhook-napló (nap)', 'help' => 'A kimenő webhookok lezárult hívásai. Az újrapróbálásra váró hívások megmaradnak.'],
            'bounce_events' => ['label' => 'Visszapattanási események (nap)', 'help' => 'A levelezőszolgáltatók visszapattanási és panaszértesítései. A törlésük nem változtat a feliratkozók státuszán.'],
            'subscriber_imports' => ['label' => 'Importálási előzmények (nap)', 'help' => 'A befejezett és a sikertelen CSV-importok, a befejezésüktől számítva. Az importált feliratkozók megmaradnak.'],
            'transactional_messages' => ['label' => 'Tranzakciós levelek (nap)', 'help' => 'Az API-n küldött tranzakciós levelek naplója. Az adataik és a mellékleteik a küldés után azonnal törlődnek.'],
            'failed_jobs' => ['label' => 'Sikertelen jobok (nap)', 'help' => 'A sikertelen háttérfeladatok. Törlés után már nem indíthatók újra.'],
        ],
        'backups' => [
            'daily' => ['label' => 'Napi mentés'],
            'keep' => ['label' => 'Megtartott mentések száma', 'help' => 'Minden mentés után a régebbiek közül az e fölöttiek törlődnek.'],
        ],
    ],
    'options' => [
        'enabled' => 'Bekapcsolva',
        'disabled' => 'Kikapcsolva',
        'none' => 'Nincs',
    ],
    'logo' => [
        'heading' => 'Logó',
        'description' => 'A levelekben használt logó. Az elrendezésekben, a sablonokban és a levelekben a {{ logo }} változóval éred el, ugyanúgy, mint pl. a {{ first_name }}-t.',
        'variants' => [
            'light' => [
                'label' => 'Világos mód',
                'description' => 'Világos háttéren jelenik meg; ez a levelek alap logója.',
            ],
            'dark' => [
                'label' => 'Sötét mód',
                'description' => 'Azokban a levelezőkben, amelyek sötét módot kérnek. Ha nincs, a világos logó látszik helyette.',
            ],
        ],
        'none' => 'Nincs feltöltve',
        'upload' => 'Feltöltés',
        'replace' => 'Csere',
        'remove' => 'Eltávolítás',
        'uploading' => 'Feltöltés…',
        'tag_help' => 'Változó:',
        'usage_help' => 'A változó a logó címét adja, pl. <img src="{{ logo }}">, a blokkszerkesztő képblokkjában pedig a „Logó” gombbal teheted be. Formátum: :types, legfeljebb :size MB.',
        'messages' => [
            'uploaded' => 'Logó feltöltve.',
            'removed' => 'Logó eltávolítva.',
        ],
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
    'backups' => [
        'heading' => 'Mentések ezen a szerveren',
        'description' => 'A fájlok a telepítés backups mappájában vannak: Dockerrel az /opt/mailbat/backups, egyébként a storage/backups mappában.',
        'columns' => ['name' => 'Fájl', 'created_at' => 'Készült', 'size' => 'Méret'],
        'empty' => 'Még nincs mentés. Az első ma éjjel készül el, vagy futtasd: php artisan mailbat:backup',
        'restore_help' => 'Visszaállításhoz futtasd a szerveren: sudo bash /opt/mailbat/install.sh restore <fájl> (Docker), vagy sudo bash /var/www/mailbat/install-native.sh restore <fájl>. A jelenlegi adatokról előbb mentés készül.',
    ],
    'save' => 'Mentés',
    'saved' => 'A beállítások mentve.',
    'read_only' => 'A beállításokat csak megtekintheted, módosításukhoz nincs jogosultságod.',
];
