<?php

declare(strict_types=1);

use App\Http\Controllers\Api\AuditController;
use App\Http\Controllers\Api\DeliveryController;
use App\Http\Controllers\Api\EndpointController;
use App\Http\Controllers\Api\EventController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'throttle:api', 'api.tenant'])->group(function (): void {
    Route::get('/events', [EventController::class, 'index'])->name('api.events.index');
    Route::get('/events/{id}', [EventController::class, 'show'])->whereNumber('id')->name('api.events.show');
    Route::get('/events/{id}/export', [EventController::class, 'export'])->whereNumber('id')->name('api.events.export');
    Route::post('/events/{id}/redrive', [EventController::class, 'redrive'])->whereNumber('id')->name('api.events.redrive');

    Route::get('/deliveries', [DeliveryController::class, 'index'])->name('api.deliveries.index');
    Route::get('/deliveries/{id}', [DeliveryController::class, 'show'])->whereNumber('id')->name('api.deliveries.show');
    Route::post('/deliveries/{id}/redrive', [DeliveryController::class, 'redrive'])->whereNumber('id')->name('api.deliveries.redrive');

    Route::get('/endpoints', [EndpointController::class, 'index'])->name('api.endpoints.index');
    Route::post('/endpoints', [EndpointController::class, 'store'])->name('api.endpoints.store');
    Route::delete('/endpoints/{id}', [EndpointController::class, 'destroy'])->whereNumber('id')->name('api.endpoints.destroy');

    Route::get('/audit', [AuditController::class, 'index'])->name('api.audit.index');
});
