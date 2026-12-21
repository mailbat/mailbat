<?php

return [
    'meta' => [
        'title' => 'Roles',
        'create_title' => 'New role',
        'edit_title' => 'Edit role',
    ],
    'heading' => 'Roles',
    'subheading' => 'The roles and the permissions assigned to them.',
    'create' => 'New role',
    'edit' => 'Edit',
    'back' => 'Back to roles',
    'columns' => [
        'name' => 'Name',
        'permissions' => 'Permissions',
        'users' => 'Users',
    ],
    'empty' => 'There are no roles yet.',
    'system' => 'System',
    'form' => [
        'create_subheading' => 'Name the role and choose its permissions.',
        'edit_subheading' => 'Change the name and permissions of the role.',
        'details' => 'Role details',
        'name' => 'Name',
        'name_placeholder' => 'e.g. Editor',
        'permissions' => 'Permissions',
        'select_all' => 'All',
        'save' => 'Save',
        'delete' => 'Delete role',
        'system_role_notice' => 'This is a system role: it cannot be renamed or deleted, and it always has every permission.',
        'delete_confirm_button' => 'Delete',
        'delete_confirm' => 'Are you sure you want to delete this role? It is also taken away from the users it is assigned to.',
    ],
    'messages' => [
        'created' => 'The role was created.',
        'updated' => 'The role was saved.',
        'deleted' => 'The role was deleted.',
    ],
];
