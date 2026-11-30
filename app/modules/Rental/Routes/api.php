<?php

use Illuminate\Support\Facades\Route;
use Modules\Booking\Http\Controllers\ApiBookingController;
use Modules\Rental\Http\Controllers\EquipmentController;

Route::get('equipments', [EquipmentController::class, 'index'])
    ->middleware(['auth:sanctum', 'role:customer,admin'])
    ->name('equipments.index');

Route::post('equipments', [EquipmentController::class, 'store'])
    ->middleware(['auth:sanctum', 'role:admin'])
    ->name('equipments.store');

Route::get('equipments/{id}', [EquipmentController::class, 'show'])
    ->whereNumber('id')
    ->middleware(['auth:sanctum', 'role:customer,admin'])
    ->name('equipments.show');

Route::put('equipments/{id}', [EquipmentController::class, 'update'])
    ->whereNumber('id')
    ->middleware(['auth:sanctum', 'role:admin'])
    ->name('equipments.update');

Route::delete('equipments/{id}', [EquipmentController::class, 'destroy'])
    ->whereNumber('id')
    ->middleware(['auth:sanctum', 'role:admin'])
    ->name('equipments.destroy');

Route::post('bookings', [ApiBookingController::class, 'store'])
    ->middleware(['auth:sanctum', 'role:customer'])
    ->name('bookings.store');

Route::get('bookings', [ApiBookingController::class, 'index'])
    ->middleware(['auth:sanctum', 'role:customer,admin'])
    ->name('bookings.index');

Route::get('bookings/{id}', [ApiBookingController::class, 'show'])
    ->whereNumber('id')
    ->middleware(['auth:sanctum', 'role:customer,admin'])
    ->name('bookings.show');

Route::patch('bookings/{id}/status', [ApiBookingController::class, 'updateStatus'])
    ->whereNumber('id')
    ->middleware(['auth:sanctum', 'role:admin'])
    ->name('bookings.status');
