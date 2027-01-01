<?php

return [
    'types' => [
        'hard' => 'Végleges',
        'soft' => 'Átmeneti',
        'complaint' => 'Spam-panasz',
    ],
    'mailbox' => [
        'provider' => 'Bounce-postafiók',
        'heading' => 'Bounce-postafiók',
        'description' => 'Ha sima SMTP-szerveren keresztül küldesz, a visszapattanó levelek e-mailként érkeznek vissza. Fent állítsd a Return-Path címet egy postafiókra, és add meg az IMAP- vagy POP3-hozzáférését: a benne lévő bounce-okat és spampanaszokat rögzítjük, a leveleket töröljük. A többi levél a postafiókban marad.',
        'not_configured' => 'Nincs beállítva postafiók: fent válaszd az IMAP-ot vagy a POP3-at, és add meg a szervert és a felhasználónevet.',
        'never' => 'A postafiókot még nem ellenőriztük.',
        'last_check' => 'Utolsó ellenőrzés: :date. :messages levél beolvasva, :bounces bounce és panasz rögzítve.',
        'last_error' => 'Az ellenőrzés nem sikerült: :error',
        'schedule' => 'Ötpercenként ellenőrizzük.',
        'check_now' => 'Ellenőrzés most',
        'checked' => 'A postafiók ellenőrizve: :messages levél beolvasva, :bounces bounce és panasz rögzítve.',
        'failed' => 'A postafiókot nem sikerült ellenőrizni. A hibát a Bounce-postafiók kártyán látod.',
    ],
    'webhooks' => [
        'heading' => 'Webhook-címek',
        'description' => 'Add meg a küldő szolgáltatódnál a hozzá tartozó címet, hogy jelezze a visszapattanó leveleket és a spam-panaszokat. A címek titkos tokent tartalmaznak: ne oszd meg őket.',
        'url' => ':provider webhook-címe',
        'copy' => 'Másolás',
        'copied' => 'Másolva!',
        'setup' => [
            'ses' => 'SNS-téma: Bounce és Complaint értesítések, HTTPS-feliratkozás erre a címre, a „Raw message delivery” legyen kikapcsolva. A feliratkozást automatikusan megerősítjük.',
            'postmark' => 'Server → Webhooks → Add webhook: Bounce és Spam Complaint események.',
            'mailgun' => 'Sending → Webhooks: Permanent failure, Temporary failure és Spam complaints események.',
            'sendgrid' => 'Settings → Mail Settings → Event Webhook: Bounced, Dropped és Spam Reports események.',
        ],
        'rules' => 'Végleges visszapattanás → kézbesíthetetlen; :limit átmeneti egymás után (megnyitás nélkül) → kézbesíthetetlen; spam-panasz → leiratkozott.',
        'regenerate' => 'Új token',
        'regenerate_heading' => 'Új tokent generálsz?',
        'regenerate_message' => 'A jelenlegi webhook-címek azonnal megszűnnek, ezért mindegyik szolgáltatónál frissítened kell őket.',
        'regenerated' => 'Új webhook-címek készültek. Frissítsd őket a szolgáltatóidnál.',
    ],
    'history' => [
        'heading' => 'Visszapattanások',
        'description' => 'A küldő szolgáltatók által jelzett visszapattanások és spam-panaszok.',
        'soft_count' => 'Átmeneti visszapattanások megnyitás nélkül: :count / :limit',
        'columns' => [
            'occurred_at' => 'Időpont',
            'type' => 'Típus',
            'provider' => 'Szolgáltató',
            'reason' => 'Ok',
        ],
    ],
];
