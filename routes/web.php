<?php

use Illuminate\Support\Facades\Route;

Route::redirect('/', '/dashboard')->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::livewire('/dashboard', 'pages::dashboard-page')->name('dashboard');
    Route::livewire('/users', 'pages::users.index-page')->name('users.index');
    Route::livewire('/users/{user}/roles', 'pages::users.roles-page')->name('users.roles');

    Route::livewire('/roles', 'pages::roles.index-page')->name('roles.index');
    Route::livewire('/roles/create', 'pages::roles.form-page')->name('roles.create');
    Route::livewire('/roles/{role}/edit', 'pages::roles.form-page')->name('roles.edit');
});

require __DIR__.'/settings.php';
