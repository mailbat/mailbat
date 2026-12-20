<?php

use Illuminate\Support\Facades\Route;

Route::redirect('/', '/dashboard')->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::livewire('/dashboard', 'pages::dashboard-page')->name('dashboard');
    Route::livewire('/users', 'pages::users.index-page')->name('users.index');
});

require __DIR__.'/settings.php';
