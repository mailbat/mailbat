<?php

return [
    'meta' => [
        'title' => 'Custom fields',
        'create_title' => 'New custom field',
        'edit_title' => 'Edit custom field',
    ],
    'heading' => 'Custom fields',
    'subheading' => 'Your own data about subscribers (e.g. city or company). The fields have their own inputs on the subscriber form and work as merge tags in your emails.',
    'search' => 'Search fields',
    'empty' => 'There are no custom fields yet.',
    'create' => 'New field',
    'back' => 'Back to custom fields',
    'columns' => [
        'label' => 'Label',
        'key' => 'Key',
        'type' => 'Type',
        'subscribers' => 'Filled in',
        'actions' => 'Actions',
    ],
    'types' => [
        'text' => 'Text',
        'number' => 'Number',
        'date' => 'Date',
    ],
    'actions' => [
        'edit' => 'Edit',
        'delete' => 'Delete',
    ],
    'delete' => [
        'heading' => 'Delete the field?',
        'message' => 'The definition of the ":label" field is deleted. The values already saved on subscribers are kept, and stay editable under "Other data".',
        'confirm' => 'Delete',
        'deleted' => 'You deleted the ":label" field.',
    ],
    'form' => [
        'details' => 'Details',
        'label' => 'Label',
        'label_placeholder' => 'e.g. City',
        'key' => 'Key',
        'key_placeholder' => 'e.g. city',
        'key_help' => 'The name of the merge tag (e.g. :tag). Letters, numbers and underscores only; it cannot be changed once saved.',
        'key_locked' => 'The key cannot be changed, as the subscribers\' data is stored under this name.',
        'type' => 'Type',
        'save' => 'Save',
    ],
    'messages' => [
        'created' => 'The custom field was created.',
        'updated' => 'The custom field was saved.',
    ],
    'subscriber_form' => [
        'heading' => 'Custom fields',
        'description' => 'The fields defined under Custom fields.',
    ],
];
