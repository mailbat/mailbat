<?php

return [
    'meta' => [
        'title' => 'AI apps',
    ],
    'heading' => 'AI apps',
    'subheading' => 'The AI apps (Claude, ChatGPT and other MCP clients) the users connected to Mailbat. An app works in the name of its user, with the permissions of their role. Revoking it refuses its next call; the user can connect it again.',
    'server' => 'The address of the MCP server: :url',
    'restriction' => 'Which apps may connect is set under System settings → AI apps.',
    'columns' => [
        'app' => 'App',
        'user' => 'User',
        'connected_at' => 'Connected',
        'actions' => 'Actions',
    ],
    'verified' => 'Identified by :host',
    'unverified' => 'Named itself',
    'empty' => 'No user has connected an AI app yet.',
    'revoke' => [
        'button' => 'Revoke access',
        'heading' => 'Revoke access?',
        'message' => ':name will not be able to use Mailbat in the name of :user any more. They can connect it again.',
        'confirm' => 'Revoke',
    ],
    'revoked' => 'The access of :name for :user was revoked.',
];
