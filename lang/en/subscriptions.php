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
            'preferences' => 'Or choose which of our emails you want to receive',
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
        'reason' => [
            'question' => 'Would you tell us why you unsubscribed? (optional)',
            'button' => 'Send',
            'thanks_heading' => 'Thank you for telling us',
            'thanks_body' => 'Your answer helps us write better emails. You are unsubscribed, there is nothing more to do.',
        ],
        'reasons' => [
            'too_many' => 'I get too many emails',
            'not_relevant' => 'The emails are not relevant to me',
            'no_longer_interested' => 'I am no longer interested',
            'never_signed_up' => 'I never signed up',
            'other' => 'Other reason',
        ],
        'no_reason' => 'No reason given',
    ],
    'preferences' => [
        'mail' => [
            'link' => 'Manage your subscription',
        ],
        'form' => [
            'heading' => 'Your subscription',
            'body' => 'The settings of :email.',
            'saved' => 'Your settings have been saved.',
            'name_heading' => 'Your name',
            'lists_heading' => 'The emails you receive',
            'lists_body' => 'Untick a list to stop receiving its emails. If you untick every list, you are unsubscribed from all our emails.',
            'no_lists' => 'You are not on any of our lists.',
            'awaiting_confirmation' => 'Waiting for your confirmation',
            'bounced' => 'Our emails could not be delivered to this address, so it does not receive any. Your lists cannot be changed here.',
            'unsubscribed' => 'You are unsubscribed from all our emails. Tick a list to receive its emails again.',
            'save' => 'Save',
            'data_heading' => 'Your data',
            'data_body' => 'Download everything we keep about you, or delete it for good.',
            'export' => 'Download my data',
            'delete' => 'Delete my data',
        ],
        'deletion' => [
            'heading' => 'Delete your data',
            'body' => 'Everything we keep about :email will be deleted for good: your name, your lists and the record of your emails. You will not receive any more emails from us. This cannot be undone.',
            'button' => 'Delete my data for good',
            'cancel' => 'Back to my settings',
        ],
        'deleted' => [
            'heading' => 'Your data has been deleted',
            'body' => 'We no longer keep any data about :email, and you will not receive any more emails from us.',
        ],
        'invalid' => [
            'heading' => 'Invalid link',
            'body' => 'This link is invalid. Use the link at the bottom of our latest email.',
        ],
    ],
];
