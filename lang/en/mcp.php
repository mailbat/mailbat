<?php

return [
    'authorize' => [
        'title' => 'Connect :name',
        'heading' => 'Connect :name to Mailbat?',
        'description' => ':name will be able to use Mailbat in your name: read and manage your lists, subscribers and campaigns, as far as your role allows.',
        'verified' => 'Identified by :host: the app published its name and return address there.',
        'unverified' => 'The app gave this name itself. Only allow it if you connected it yourself.',
        'signed_in_as' => 'Signed in as',
        'revoke' => 'You can revoke the access at any time in your settings.',
        'redirect' => 'You will be redirected to :uri',
        'deny' => 'Cancel',
        'approve' => 'Allow',
    ],

    'subscriber_deleted' => 'The subscriber :email was deleted.',

    'errors' => [
        'email_mismatch' => 'The email address does not belong to this subscriber: nothing was deleted.',
        'not_found' => 'There is nothing with the id :id, or it was deleted.',
    ],
];
