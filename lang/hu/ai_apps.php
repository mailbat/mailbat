<?php

return [
    'meta' => [
        'title' => 'AI alkalmazások',
    ],
    'heading' => 'AI alkalmazások',
    'subheading' => 'Az AI alkalmazások (Claude, ChatGPT és más MCP kliensek), amelyeket a felhasználók a Mailbathoz kapcsoltak. Az alkalmazás a felhasználója nevében, a szerepköre jogosultságaival dolgozik. Visszavonás után a következő hívását elutasítjuk; a felhasználó újra összekapcsolhatja.',
    'server' => 'Az MCP szerver címe: :url',
    'restriction' => 'Hogy mely alkalmazások csatlakozhatnak, a Rendszerbeállítások → AI alkalmazások alatt állítható.',
    'columns' => [
        'app' => 'Alkalmazás',
        'user' => 'Felhasználó',
        'connected_at' => 'Összekapcsolva',
        'actions' => 'Műveletek',
    ],
    'verified' => 'Azonosítva: :host',
    'unverified' => 'Magát nevezte meg',
    'empty' => 'Még egy felhasználó sem kapcsolt össze AI alkalmazást.',
    'revoke' => [
        'button' => 'Hozzáférés visszavonása',
        'heading' => 'Visszavonod a hozzáférést?',
        'message' => 'A(z) :name többé nem használhatja a Mailbatot :user nevében. A felhasználó újra összekapcsolhatja.',
        'confirm' => 'Visszavonás',
    ],
    'revoked' => 'A(z) :name hozzáférése (:user) visszavonva.',
];
