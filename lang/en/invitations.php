<?php

return [
    'form' => [
        'meta' => [
            'title' => 'Invite a user',
        ],
        'button' => 'Invite',
        'heading' => 'Invite a user',
        'subheading' => 'The invited person receives an email with a link where they set their password. The link is valid for :days days.',
        'details' => 'Details',
        'name' => 'Name',
        'email' => 'Email address',
        'roles' => 'Roles',
        'roles_description' => 'The invited person gets their permissions from these roles. You can change them later.',
        'submit' => 'Send invitation',
        'sent' => 'The invitation was sent to :email',
    ],
    'status' => [
        'invited' => 'Invited',
        'expired' => 'Invitation expired',
        'invited_at' => 'Invitation sent: :date',
    ],
    'resend' => 'Resend invitation',
    'resent' => 'We sent a new invitation to :email. The earlier link no longer works.',
    'mail' => [
        'subject' => 'Invitation to :site',
        'heading' => 'You have been invited to :site',
        'body' => 'Hi :name! :inviter invited you to :site. Click the button to set your password and sign in right away.',
        'button' => 'Set password',
        'expiry' => 'The link is valid for :days days.',
        'ignore' => 'If you were not expecting this email, you can safely ignore it.',
    ],
    'page' => [
        'title' => 'Accept invitation',
        'heading' => 'Welcome to :site!',
        'description' => 'Set a password for :email and we will sign you in.',
        'submit' => 'Set password and sign in',
        'invalid_heading' => 'The invitation is not valid',
        'invalid_description' => 'The link has expired, has already been used, or a newer invitation replaced it. Ask the person who invited you for a new one.',
        'login' => 'Continue to sign in',
    ],
    'accepted' => 'Your password is set and you are signed in.',
];
