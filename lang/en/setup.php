<?php

return [
    'locked' => [
        'title' => 'Setup locked',
        'heading' => 'The setup needs its secret address',
        'body' => 'So that nobody else can take over a new installation, the setup wizard only opens from the address printed on the server.',
        'server' => 'On the server, run this in the application folder to print the address:',
        'docker' => 'With Docker the address is also in the output of the app container (docker compose logs app), or print it with:',
    ],
    'meta' => [
        'title' => 'First-time setup',
    ],
    'heading' => 'Welcome to Mailbat!',
    'subheading' => 'In a few steps we set up the application: we create the first administrator and enter the details needed for stable operation. Everything can be changed later in the System settings.',
    'progress' => 'Step :current of :total',
    'steps' => [
        'account' => 'Admin account',
        'site' => 'Site',
        'mail' => 'Mail',
        'sending' => 'Sending',
        'summary' => 'Summary',
    ],
    'account' => [
        'heading' => 'The first administrator',
        'description' => 'This user gets every permission (super admin) and can invite the others later.',
        'name' => 'Name',
        'email' => 'Email address',
        'password' => 'Password',
        'password_confirmation' => 'Confirm password',
    ],
    'site' => [
        'heading' => 'Site details',
        'description' => 'These appear on the emails and on the public pages. The site address (URL) matters because the unsubscribe, confirmation and tracking links are built from it.',
    ],
    'mail' => [
        'heading' => 'Mail',
        'description' => 'The SMTP server used to send emails, and the sender. You can skip the SMTP server if you have already set it in the .env file: that configuration then stays in force.',
        'host_help' => 'e.g. smtp.example.com. If left empty, the mail settings of the .env file stay in force.',
    ],
    'sending' => [
        'heading' => 'Sending and footer',
        'description' => 'These are optional, but worth filling in before your campaigns.',
    ],
    'summary' => [
        'heading' => 'Everything is ready',
        'description' => 'Check the details. When you click Finish, we create the admin account, the permissions and the settings, and sign you in.',
        'admin' => 'Admin account',
        'not_set' => 'Not set',
        'env_mail' => 'The settings of the .env file',
        'once' => 'This page will no longer be available once the setup is finished.',
    ],
    'next' => 'Next',
    'back' => 'Back',
    'finish' => 'Finish',
    'finished' => 'The setup is complete, welcome to Mailbat!',
];
