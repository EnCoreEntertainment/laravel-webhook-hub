<?php

declare(strict_types=1);

use App\Http\Controllers\MetricsController;
use App\Http\Controllers\WebhookController;
use Illuminate\Support\Facades\Route;

Route::view('/', 'welcome')->name('home');

Route::get('/metrics', MetricsController::class)->name('metrics');

Route::post('/webhooks/{source}', WebhookController::class)
    ->middleware(['webhook.verify', 'webhook.throttle'])
    ->name('webhooks.inbound');
