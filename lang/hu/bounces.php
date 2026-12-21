<?php

return [
    'types' => [
        'hard' => 'Végleges',
        'soft' => 'Átmeneti',
        'complaint' => 'Spam-panasz',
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
