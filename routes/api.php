<?php


use App\Http\Controllers\Api\MikrotikHeartbeatController;
use App\Http\Controllers\Api\MikrotikCommandController;
use App\Http\Middleware\AuthenticateMikrotikRouter;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Payments\FastLipaWebhookController;

Route::post('/webhooks/fastlipa', [
    FastLipaWebhookController::class,
    'handle',
])->name('webhooks.fastlipa');

//Mikrotik Router
Route::middleware([
    AuthenticateMikrotikRouter::class,
    'throttle:120,1',
])->prefix('mikrotik')->name('mikrotik.')->group(function () {
    Route::post('/heartbeat', MikrotikHeartbeatController::class)
        ->name('heartbeat');

    Route::post('/commands/poll', [MikrotikCommandController::class, 'poll'])
        ->name('commands.poll');

    Route::post('/commands/ack', [MikrotikCommandController::class, 'acknowledge'])
        ->name('commands.ack');
});