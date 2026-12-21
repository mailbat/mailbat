<?php

return [
    'privacy_policy' => 'Privacy policy',
    'mail' => [
        'subject' => 'Confirm your subscription – :list',
        'heading' => 'Confirm your subscription',
        'body' => 'You have been subscribed to the list “:list”. To receive emails, please confirm that you really want to subscribe.',
        'button' => 'Confirm subscription',
        'expiry' => 'The link is valid for :days days.',
        'ignore' => 'If you did not subscribe, ignore this email: we will not send you any more emails without your confirmation.',
    ],
    'page' => [
        'pending' => [
            'heading' => 'Confirm your subscription',
            'body' => 'Confirm that you want to receive emails at :email from the list “:list”.',
            'button' => 'I confirm my subscription',
        ],
        'confirmed' => [
            'heading' => 'Thank you, your subscription is confirmed!',
            'body' => 'From now on :email will receive the emails of the list “:list”.',
        ],
        'already_confirmed' => [
            'heading' => 'Your subscription is already confirmed',
            'body' => ':email already receives the emails of the list “:list”, there is nothing more to do.',
        ],
        'not_confirmable' => [
            'heading' => 'The subscription cannot be confirmed',
            'body' => 'This address has unsubscribed or become undeliverable in the meantime, so the subscription cannot be confirmed.',
        ],
        'invalid' => [
            'heading' => 'Invalid or expired link',
            'body' => 'This confirmation link is invalid or has expired. Ask the person who subscribed you for a new invitation.',
        ],
    ],
    'unsubscribe' => [
        'mail' => [
            'reason' => 'You received this email because you subscribed to our emails. If you do not want to receive more emails,',
            'link' => 'you can unsubscribe here.',
        ],
        'pending' => [
            'heading' => 'Unsubscribe',
            'body' => 'Are you sure you want to unsubscribe? :email will not receive any more emails from us.',
            'button' => 'Unsubscribe',
        ],
        'unsubscribed' => [
            'heading' => 'You have unsubscribed',
            'body' => 'From now on :email will not receive any more emails from us.',
        ],
        'already_unsubscribed' => [
            'heading' => 'You have already unsubscribed',
            'body' => ':email already does not receive emails from us, there is nothing more to do.',
        ],
        'invalid' => [
            'heading' => 'Invalid link',
            'body' => 'This unsubscribe link is invalid. Use the link at the bottom of our latest email.',
        ],
    ],
];
