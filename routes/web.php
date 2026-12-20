<?php

use App\Enums\Permission;
use App\Http\Controllers\SubscriptionConfirmationController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/dashboard')->name('home');

// Public: the double opt-in mail links here. The signature is checked in the controller to show a friendly page.
// Bindings are not scoped, so a subscriber no longer on the list gets the "invalid link" page instead of a 404.
Route::middleware('throttle:20,1')->withoutScopedBindings()->group(function () {
    Route::get('/subscriptions/{subscriber:uuid}/{mailingList:uuid}/confirm', [SubscriptionConfirmationController::class, 'show'])
        ->name('subscriptions.confirm');
    Route::post('/subscriptions/{subscriber:uuid}/{mailingList:uuid}/confirm', [SubscriptionConfirmationController::class, 'store'])
        ->name('subscriptions.confirm.store');
});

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

    Route::livewire('/campaigns', 'pages::campaigns.index-page')->name('campaigns.index')
        ->can(Permission::CampaignsView->value);
    Route::livewire('/campaigns/create', 'pages::campaigns.form-page')->name('campaigns.create')
        ->can(Permission::CampaignsCreate->value);
    Route::livewire('/campaigns/{campaign:uuid}', 'pages::campaigns.sequence-page')->name('campaigns.show')
        ->can(Permission::CampaignsView->value);
    Route::livewire('/campaigns/{campaign:uuid}/edit', 'pages::campaigns.form-page')->name('campaigns.edit')
        ->can(Permission::CampaignsUpdate->value);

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
