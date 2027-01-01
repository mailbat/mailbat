<?php

return [
    'validation' => [
        'data_key' => 'The key ":key" of the data cannot be a merge tag: use letters, digits, _, - and dots.',
        'data_value' => 'The value of ":key" has to be text, a number, true, false or null.',
        'data_size' => 'The data may hold at most :max values.',
        'empty_template' => 'The template has no content.',
        'subject_required' => 'The template has no subject: give one in the call.',
        'attachments_size' => 'The attachments may be at most :max MB together.',
        'base64' => 'The content of the attachment has to be base64-encoded.',
    ],
];
