<?php

return [
    'meta' => ['title' => 'API tokens'],
    'heading' => 'API tokens',
    'subheading' => 'External systems (a web shop, a CRM) use a token to add subscribers through the REST API. Send it in the "Authorization: Bearer <token>" header to the /api/v1 endpoints.',
    'create' => 'New token',
    'empty' => 'There are no API tokens yet.',
    'never_used' => 'Never',
    'no_expiry' => 'Does not expire',
    'expired' => 'Expired',
    'columns' => [
        'name' => 'Name',
        'token' => 'Token',
        'abilities' => 'Abilities',
        'last_used' => 'Last used',
        'expires' => 'Expires',
        'actions' => 'Actions',
    ],
    'abilities' => [
        'subscribers_read' => 'Read subscribers',
        'subscribers_write' => 'Add and change subscribers, and their list memberships',
        'subscribers_delete' => 'Delete subscribers',
        'lists_read' => 'Read mailing lists',
    ],
    'form' => [
        'name' => 'Name',
        'name_placeholder' => 'e.g. Web shop',
        'abilities' => 'Abilities',
        'expires' => 'Expires',
        'days' => ':days days',
        'create' => 'Create token',
    ],
    'new_token' => [
        'heading' => 'Your new token',
        'description' => 'Copy it now: for your security it is shown only once and cannot be read again.',
        'copy' => 'Copy',
        'copied' => 'Copied',
        'dismiss' => 'I have copied it',
    ],
    'actions' => ['revoke' => 'Revoke'],
    'revoke' => [
        'heading' => 'Revoke the token?',
        'message' => 'The ":name" token stops working at once: the system that uses it can no longer call the API.',
        'confirm' => 'Revoke',
    ],
    'messages' => [
        'created' => 'The token was created.',
        'revoked' => 'You revoked the ":name" token.',
    ],
    'errors' => [
        'unauthenticated' => 'The API token is missing, wrong or expired.',
        'forbidden' => 'The API token does not have the ":ability" ability.',
        'list_archived' => 'The mailing list is archived.',
        'invalid_attribute_value' => 'The value has to be a text, a number or a boolean of at most 1000 characters.',
        'invalid_attribute_key' => 'The key may only contain letters, numbers, spaces, underscores and hyphens (at most 64 characters).',
    ],
];
