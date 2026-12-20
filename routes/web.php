<?php

use App\Enums\Permission;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/dashboard')->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::livewire('/dashboard', 'pages::dashboard-page')->name('dashboard');

    Route::livewire('/subscribers', 'pages::subscribers.index-page')->name('subscribers.index')
        ->can(Permission::SubscribersView->value);
    Route::livewire('/subscribers/create', 'pages::subscribers.form-page')->name('subscribers.create')
        ->can(Permission::SubscribersCreate->value);
    Route::livewire('/subscribers/{subscriber:uuid}/edit', 'pages::subscribers.form-page')->name('subscribers.edit')
        ->can(Permission::SubscribersUpdate->value);

    Route::livewire('/lists', 'pages::mailing-lists.index-page')->name('lists.index')
        ->can(Permission::ListsView->value);
    Route::livewire('/lists/{mailingList:uuid}/subscribers', 'pages::mailing-lists.subscribers-page')->name('lists.subscribers')
        ->can(Permission::ListsView->value);
    Route::livewire('/lists/create', 'pages::mailing-lists.form-page')->name('lists.create')
        ->can(Permission::ListsCreate->value);
    Route::livewire('/lists/{mailingList:uuid}/edit', 'pages::mailing-lists.form-page')->name('lists.edit')
        ->can(Permission::ListsUpdate->value);

    Route::livewire('/users', 'pages::users.index-page')->name('users.index')
        ->can(Permission::UsersView->value);
    Route::livewire('/users/{user}/roles', 'pages::users.roles-page')->name('users.roles')
        ->can(Permission::UsersUpdate->value);

    Route::livewire('/roles', 'pages::roles.index-page')->name('roles.index')
        ->can(Permission::RolesView->value);
    Route::livewire('/roles/create', 'pages::roles.form-page')->name('roles.create')
        ->can(Permission::RolesCreate->value);
    Route::livewire('/roles/{role}/edit', 'pages::roles.form-page')->name('roles.edit')
        ->can(Permission::RolesUpdate->value);

    Route::livewire('/system-settings', 'pages::system-settings.index-page')->name('system-settings.edit')
        ->can(Permission::SettingsView->value);
});

require __DIR__.'/settings.php';
