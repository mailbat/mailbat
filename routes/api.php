<?php

use App\Enums\ApiAbility;
use App\Http\Controllers\Api\V1\CampaignController;
use App\Http\Controllers\Api\V1\MailingListController;
use App\Http\Controllers\Api\V1\OpenApiController;
use App\Http\Controllers\Api\V1\SegmentController;
use App\Http\Controllers\Api\V1\SubscriberController;
use App\Http\Controllers\Api\V1\TransactionalMessageController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| REST API (version 1)
|--------------------------------------------------------------------------
|
| Every call needs an API token ("Authorization: Bearer ...") with the ability of the endpoint, except the OpenAPI
| description (/api/v1/openapi.json). Resources are addressed by their uuid.
|
*/

Route::prefix('v1')->name('api.v1.')->middleware('throttle:api')->group(function () {
    // The description of the API (see BuildOpenApiDocument): public, no token needed.
    Route::get('/openapi.json', OpenApiController::class)->name('openapi');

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

    Route::middleware('api.token:'.ApiAbility::CampaignsRead->value)->group(function () {
        Route::get('/campaigns', [CampaignController::class, 'index'])->name('campaigns.index');
        Route::get('/campaigns/{campaign:uuid}', [CampaignController::class, 'show'])->name('campaigns.show');
        Route::get('/segments', [SegmentController::class, 'index'])->name('segments.index');
    });

    Route::post('/campaigns', [CampaignController::class, 'store'])->name('campaigns.store')
        ->middleware('api.token:'.ApiAbility::CampaignsWrite->value);

    Route::middleware('api.token:'.ApiAbility::CampaignsSend->value)->group(function () {
        Route::post('/campaigns/{campaign:uuid}/start', [CampaignController::class, 'start'])->name('campaigns.start');
        Route::post('/campaigns/{campaign:uuid}/pause', [CampaignController::class, 'pause'])->name('campaigns.pause');
        Route::post('/campaigns/{campaign:uuid}/resume', [CampaignController::class, 'resume'])->name('campaigns.resume');
        Route::post('/campaigns/{campaign:uuid}/stop', [CampaignController::class, 'stop'])->name('campaigns.stop');
    });

    Route::get('/campaigns/{campaign:uuid}/stats', [CampaignController::class, 'stats'])->name('campaigns.stats')
        ->middleware('api.token:'.ApiAbility::StatsRead->value);

    Route::middleware('api.token:'.ApiAbility::TransactionalSend->value)->group(function () {
        Route::post('/tx', [TransactionalMessageController::class, 'store'])->name('tx.store');
        Route::get('/tx/{transactionalMessage:uuid}', [TransactionalMessageController::class, 'show'])->name('tx.show');
    });
});
