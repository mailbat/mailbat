<?php

use App\Enums\ApiAbility;
use App\Http\Controllers\Api\V1\MailingListController;
use App\Http\Controllers\Api\V1\SubscriberController;
use App\Http\Controllers\Api\V1\TransactionalMessageController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| REST API (version 1)
|--------------------------------------------------------------------------
|
| Every call needs an API token ("Authorization: Bearer ...") with the ability of the endpoint. Resources are addressed by
| their uuid.
|
*/

Route::prefix('v1')->name('api.v1.')->middleware('throttle:api')->group(function () {
    Route::get('/lists', [MailingListController::class, 'index'])->name('lists.index')
        ->middleware('api.token:'.ApiAbility::ListsRead->value);

    Route::middleware('api.token:'.ApiAbility::SubscribersRead->value)->group(function () {
        Route::get('/subscribers', [SubscriberController::class, 'index'])->name('subscribers.index');
        Route::get('/subscribers/{subscriber:uuid}', [SubscriberController::class, 'show'])->name('subscribers.show');
    });

    // The list is not looked up among the subscriber's lists: the call is what puts them on it.
    Route::middleware('api.token:'.ApiAbility::SubscribersWrite->value)->group(function () {
        Route::post('/subscribers', [SubscriberController::class, 'store'])->name('subscribers.store');
        Route::patch('/subscribers/{subscriber:uuid}', [SubscriberController::class, 'update'])->name('subscribers.update');
        Route::put('/subscribers/{subscriber:uuid}/lists/{mailingList:uuid}', [SubscriberController::class, 'addToList'])->name('subscribers.lists.add')->withoutScopedBindings();
        Route::delete('/subscribers/{subscriber:uuid}/lists/{mailingList:uuid}', [SubscriberController::class, 'removeFromList'])->name('subscribers.lists.remove')->withoutScopedBindings();
    });

    Route::delete('/subscribers/{subscriber:uuid}', [SubscriberController::class, 'destroy'])->name('subscribers.destroy')
        ->middleware('api.token:'.ApiAbility::SubscribersDelete->value);

    Route::middleware('api.token:'.ApiAbility::TransactionalSend->value)->group(function () {
        Route::post('/tx', [TransactionalMessageController::class, 'store'])->name('tx.store');
        Route::get('/tx/{transactionalMessage:uuid}', [TransactionalMessageController::class, 'show'])->name('tx.show');
    });
});
