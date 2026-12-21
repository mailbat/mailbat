<?php

return [
    'meta' => [
        'title' => 'Users',
    ],
    'heading' => 'Users',
    'subheading' => 'The users registered in the system.',
    'search' => 'Search by name or email address',
    'columns' => [
        'name' => 'Name',
        'email' => 'Email address',
        'roles' => 'Roles',
        'status' => 'Status',
        'created_at' => 'Registered',
    ],
    'status' => [
        'verified' => 'Verified',
        'unverified' => 'Not verified',
    ],
    'empty' => 'No users match your search.',
    'actions' => [
        'roles' => 'Roles',
    ],
    'delete' => [
        'button' => 'Delete',
        'heading' => 'Delete the user?',
        'message' => ':name (:email) is permanently deleted and signed out of every device immediately. The images and imports they uploaded are kept. This cannot be undone.',
        'confirm' => 'Delete permanently',
        'deleted' => 'The user :name was deleted.',
        'blocked' => [
            'self' => 'You cannot delete yourself.',
            'last_super_admin' => 'They are the only super admin, so they cannot be deleted: give the super admin role to someone else first.',
            'super_admin_only' => 'Only a super admin can delete a super admin.',
        ],
    ],
    'roles' => [
        'meta' => [
            'title' => 'User roles',
        ],
        'back' => 'Back to users',
        'heading' => 'Assign roles',
        'subheading' => 'Choose the roles of the user. Their permissions come from their roles.',
        'label' => 'Roles',
        'permission_count' => ':count permissions',
        'empty' => 'There are no roles yet.',
        'create_role' => 'Create role',
        'save' => 'Save',
        'saved' => 'The user\'s roles were saved.',
        'super_admin_only' => 'Only a super admin can give or take away the super admin role.',
        'last_super_admin' => 'They are the only super admin, so this role cannot be taken away from them.',
    ],
];
