<?php

use App\Enums\Permission;
use App\Http\Controllers\BounceWebhookController;
use App\Http\Controllers\CampaignArchiveController;
use App\Http\Controllers\CampaignClickTrackingController;
use App\Http\Controllers\CampaignOpenTrackingController;
use App\Http\Controllers\CampaignWebViewController;
use App\Http\Controllers\InvitationController;
use App\Http\Controllers\SubscriberDataExportController;
use App\Http\Controllers\SubscriberExportController;
use App\Http\Controllers\SubscriberPreferencesController;
use App\Http\Controllers\SubscriptionConfirmationController;
use App\Http\Controllers\SubscriptionFormController;
use App\Http\Controllers\UnsubscribeController;
use App\Http\Middleware\BlockCompletedSetup;
use App\Http\Middleware\RequireSetupToken;
use App\Http\Middleware\SetPublicPageSecurityHeaders;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/dashboard')->name('home');

// The first-run setup wizard: it creates the super admin and the settings, and is gone once the setup is completed.
// It only opens from the address with the setup token, which `php artisan mailbat:setup-url` prints.
Route::livewire('/setup', 'pages::setup.wizard-page')
    ->middleware([BlockCompletedSetup::class, 'throttle:20,1', RequireSetupToken::class])
    ->name('setup');

// Public: the double opt-in mail links here. The signature is checked in the controller to show a friendly page.
// Bindings are not scoped, so a subscriber no longer on the list gets the "invalid link" page instead of a 404.
Route::middleware(['throttle:20,1', SetPublicPageSecurityHeaders::class])->withoutScopedBindings()->group(function () {
    Route::get('/subscriptions/{subscriber:uuid}/{mailingList:uuid}/confirm', [SubscriptionConfirmationController::class, 'show'])
        ->name('subscriptions.confirm');
    Route::post('/subscriptions/{subscriber:uuid}/{mailingList:uuid}/confirm', [SubscriptionConfirmationController::class, 'store'])
        ->name('subscriptions.confirm.store');

    // The unsubscribe link of the campaign emails. The POST is also the one-click unsubscribe of mail clients,
    // so it is excluded from CSRF protection in bootstrap/app.php.
    Route::get('/unsubscribe/{subscriber:uuid}', [UnsubscribeController::class, 'show'])->name('subscriptions.unsubscribe');
    Route::post('/unsubscribe/{subscriber:uuid}', [UnsubscribeController::class, 'store'])->name('subscriptions.unsubscribe.store');
    Route::post('/unsubscribe/{subscriber:uuid}/reason', [UnsubscribeController::class, 'reason'])->name('subscriptions.unsubscribe.reason');

    // The subscriber's own preferences page, linked from the footer of the campaign emails. The download of their data
    // is the export the users of the application get (signed link instead of a permission).
    Route::get('/preferences/{subscriber:uuid}', [SubscriberPreferencesController::class, 'show'])->name('subscriptions.preferences');
    Route::post('/preferences/{subscriber:uuid}', [SubscriberPreferencesController::class, 'update'])->name('subscriptions.preferences.update');
    Route::get('/preferences/{subscriber:uuid}/data', SubscriberDataExportController::class)->middleware('signed')->name('subscriptions.preferences.export');
    Route::get('/preferences/{subscriber:uuid}/delete', [SubscriberPreferencesController::class, 'confirmDeletion'])->name('subscriptions.preferences.delete');
    Route::post('/preferences/{subscriber:uuid}/delete', [SubscriberPreferencesController::class, 'destroy'])->name('subscriptions.preferences.destroy');
});

// Public: the invitation mail links here. The signature is checked in the controller to show a friendly page, and the
// form posts back to the same signed address.
Route::middleware(['throttle:20,1', SetPublicPageSecurityHeaders::class])->group(function () {
    Route::get('/invitations/{user}', [InvitationController::class, 'show'])->name('invitations.show');
    Route::post('/invitations/{user}', [InvitationController::class, 'store'])->name('invitations.store');
});

// Public: the subscription forms. The hosted page shows the form, and it is also where the visitors of an embedded form
// are sent to correct their input. Both kinds of form post to the same address, which is excluded from CSRF protection
// in bootstrap/app.php, as the embedded ones post from other websites.
Route::get('/subscribe/{subscriptionForm:uuid}', [SubscriptionFormController::class, 'show'])
    ->middleware(['throttle:60,1', SetPublicPageSecurityHeaders::class])
    ->name('subscription-forms.show');
Route::get('/subscribe/{subscriptionForm:uuid}/challenge', [SubscriptionFormController::class, 'challenge'])
    ->middleware('throttle:60,1')
    ->name('subscription-forms.challenge');
Route::post('/subscribe/{subscriptionForm:uuid}', [SubscriptionFormController::class, 'store'])
    ->middleware(['throttle:subscription-forms', SetPublicPageSecurityHeaders::class])
    ->name('subscription-forms.store');

// Public: the bounce and spam complaint notifications of the mail providers. The secret token of the address (and the
// provider's signature, where there is one) is checked in the controller; excluded from CSRF protection in bootstrap/app.php.
Route::post('/webhooks/bounces/{provider}/{token}', BounceWebhookController::class)->name('bounces.webhook');

// Public: the tracking pixel and the tracked links of the campaign emails. Not throttled, as mail providers load the images of many
// recipients from the same proxy addresses; the signature is checked in the controller.
Route::get('/t/open/{recipient}/{email}', CampaignOpenTrackingController::class)
    ->whereNumber(['recipient', 'email'])
    ->name('campaigns.track.open');
Route::get('/t/click/{recipient}/{email}', CampaignClickTrackingController::class)
    ->whereNumber(['recipient', 'email'])
    ->name('campaigns.track.click');

// Public: the campaign email of a recipient in the browser, the link at the top of the email. The signature is checked
// in the controller.
Route::get('/v/{recipient}/{email}', CampaignWebViewController::class)
    ->middleware('throttle:60,1')
    ->whereNumber(['recipient', 'email'])
    ->name('campaigns.web-view');

// Public: the archive of the sent broadcasts that were put in it, one page for each email.
Route::middleware('throttle:60,1')->group(function () {
    Route::get('/archive', [CampaignArchiveController::class, 'index'])
        ->middleware(SetPublicPageSecurityHeaders::class)
        ->name('archive.index');
    Route::get('/archive/{campaign:uuid}/{email}', [CampaignArchiveController::class, 'show'])
        ->whereNumber('email')
        ->name('archive.show');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::livewire('/dashboard', 'pages::dashboard-page')->name('dashboard');

    Route::livewire('/subscribers', 'pages::subscribers.index-page')->name('subscribers.index')
        ->can(Permission::SubscribersView->value);
    Route::get('/subscribers/export', [SubscriberExportController::class, 'subscribers'])->name('subscribers.export')
        ->can(Permission::SubscribersExport->value);
    Route::get('/subscribers/{subscriber:uuid}/data', SubscriberDataExportController::class)->name('subscribers.data-export')
        ->can(Permission::SubscribersExport->value);
    Route::livewire('/subscribers/import', 'pages::subscribers.import-page')->name('subscribers.import')
        ->can(Permission::SubscribersCreate->value);
    Route::livewire('/subscribers/create', 'pages::subscribers.form-page')->name('subscribers.create')
        ->can(Permission::SubscribersCreate->value);
    Route::livewire('/subscribers/{subscriber:uuid}/edit', 'pages::subscribers.form-page')->name('subscribers.edit')
        ->can(Permission::SubscribersUpdate->value);

    Route::livewire('/fields', 'pages::custom-fields.index-page')->name('fields.index')
        ->can(Permission::FieldsView->value);
    Route::livewire('/blocklist', 'pages::blocklist.index-page')->name('blocklist.index')
        ->can(Permission::SubscribersView->value);

    Route::livewire('/fields/create', 'pages::custom-fields.form-page')->name('fields.create')
        ->can(Permission::FieldsCreate->value);
    Route::livewire('/fields/{customField:uuid}/edit', 'pages::custom-fields.form-page')->name('fields.edit')
        ->can(Permission::FieldsUpdate->value);

    Route::livewire('/api-tokens', 'pages::api-tokens.index-page')->name('api-tokens.index')
        ->can(Permission::ApiTokensView->value);

    Route::livewire('/ai-apps', 'pages::ai-apps.index-page')->name('ai-apps.index')
        ->can(Permission::AiAppsView->value);

    Route::livewire('/webhooks', 'pages::webhooks.index-page')->name('webhooks.index')
        ->can(Permission::WebhooksView->value);
    Route::livewire('/webhooks/create', 'pages::webhooks.form-page')->name('webhooks.create')
        ->can(Permission::WebhooksCreate->value);
    Route::livewire('/webhooks/{webhook:uuid}/edit', 'pages::webhooks.form-page')->name('webhooks.edit')
        ->can(Permission::WebhooksUpdate->value);

    Route::livewire('/lists', 'pages::mailing-lists.index-page')->name('lists.index')
        ->can(Permission::ListsView->value);
    Route::livewire('/lists/{mailingList:uuid}/subscribers', 'pages::mailing-lists.subscribers-page')->name('lists.subscribers')
        ->can(Permission::ListsView->value);
    Route::get('/lists/{mailingList:uuid}/export', [SubscriberExportController::class, 'mailingList'])->name('lists.export')
        ->middleware(['can:'.Permission::ListsView->value, 'can:'.Permission::SubscribersExport->value]);
    Route::livewire('/lists/create', 'pages::mailing-lists.form-page')->name('lists.create')
        ->can(Permission::ListsCreate->value);
    Route::livewire('/lists/{mailingList:uuid}/edit', 'pages::mailing-lists.form-page')->name('lists.edit')
        ->can(Permission::ListsUpdate->value);

    Route::livewire('/segments', 'pages::segments.index-page')->name('segments.index')
        ->can(Permission::SegmentsView->value);
    Route::livewire('/segments/create', 'pages::segments.form-page')->name('segments.create')
        ->can(Permission::SegmentsCreate->value);
    Route::livewire('/segments/{segment:uuid}/edit', 'pages::segments.form-page')->name('segments.edit')
        ->can(Permission::SegmentsUpdate->value);

    Route::livewire('/forms', 'pages::subscription-forms.index-page')->name('forms.index')
        ->can(Permission::FormsView->value);
    Route::livewire('/forms/create', 'pages::subscription-forms.form-page')->name('forms.create')
        ->can(Permission::FormsCreate->value);
    Route::livewire('/forms/{subscriptionForm:uuid}/edit', 'pages::subscription-forms.form-page')->name('forms.edit')
        ->can(Permission::FormsUpdate->value);

    Route::livewire('/campaigns', 'pages::campaigns.index-page')->name('campaigns.index')
        ->can(Permission::CampaignsView->value);
    Route::livewire('/campaigns/create', 'pages::campaigns.form-page')->name('campaigns.create')
        ->can(Permission::CampaignsCreate->value);
    Route::livewire('/campaigns/{campaign:uuid}', 'pages::campaigns.sequence-page')->name('campaigns.show')
        ->can(Permission::CampaignsView->value);
    Route::livewire('/images', 'pages::images.index-page')->name('images.index')
        ->can(Permission::CampaignsView->value);

    Route::livewire('/templates', 'pages::email-templates.index-page')->name('email-templates.index')
        ->can(Permission::CampaignsView->value);
    Route::livewire('/templates/{emailTemplate:uuid}', 'pages::email-templates.editor-page')->name('email-templates.edit')
        ->can(Permission::CampaignsView->value);
    Route::livewire('/reusable-blocks', 'pages::reusable-blocks.index-page')->name('reusable-blocks.index')
        ->can(Permission::CampaignsView->value);
    Route::livewire('/reusable-blocks/{reusableBlock:uuid}', 'pages::reusable-blocks.editor-page')->name('reusable-blocks.edit')
        ->can(Permission::CampaignsView->value);
    Route::livewire('/layouts', 'pages::email-layouts.index-page')->name('email-layouts.index')
        ->can(Permission::CampaignsView->value);
    Route::livewire('/layouts/create', 'pages::email-layouts.form-page')->name('email-layouts.create')
        ->can(Permission::CampaignsUpdate->value);
    Route::livewire('/layouts/{emailLayout:uuid}', 'pages::email-layouts.form-page')->name('email-layouts.edit')
        ->can(Permission::CampaignsView->value);

    Route::livewire('/campaigns/{campaign:uuid}/emails/{email}', 'pages::campaigns.email-editor-page')->name('campaigns.emails.edit')
        ->whereNumber('email')
        ->can(Permission::CampaignsView->value);
    Route::livewire('/campaigns/{campaign:uuid}/stats', 'pages::campaigns.stats-page')->name('campaigns.stats')
        ->can(Permission::CampaignsView->value);
    Route::livewire('/campaigns/{campaign:uuid}/edit', 'pages::campaigns.form-page')->name('campaigns.edit')
        ->can(Permission::CampaignsUpdate->value);

    Route::livewire('/users', 'pages::users.index-page')->name('users.index')
        ->can(Permission::UsersView->value);
    Route::livewire('/users/invite', 'pages::users.invite-page')->name('users.invite')
        ->can(Permission::UsersCreate->value);
    Route::livewire('/users/{user}/roles', 'pages::users.roles-page')->name('users.roles')
        ->can(Permission::UsersUpdate->value);

    Route::livewire('/roles', 'pages::roles.index-page')->name('roles.index')
        ->can(Permission::RolesView->value);
    Route::livewire('/roles/create', 'pages::roles.form-page')->name('roles.create')
        ->can(Permission::RolesCreate->value);
    Route::livewire('/roles/{role}/edit', 'pages::roles.form-page')->name('roles.edit')
        ->can(Permission::RolesUpdate->value);

    Route::livewire('/failed-jobs', 'pages::failed-jobs.index-page')->name('failed-jobs.index')
        ->can(Permission::SettingsView->value);

    Route::livewire('/system-settings', 'pages::system-settings.index-page')->name('system-settings.edit')
        ->can(Permission::SettingsView->value);

    Route::livewire('/senders', 'pages::senders.index-page')->name('senders.index')
        ->can(Permission::SettingsView->value);
    Route::livewire('/senders/create', 'pages::senders.form-page')->name('senders.create')
        ->can(Permission::SettingsUpdate->value);
    Route::livewire('/senders/{sender:uuid}/edit', 'pages::senders.form-page')->name('senders.edit')
        ->can(Permission::SettingsView->value);
});

require __DIR__.'/settings.php';
