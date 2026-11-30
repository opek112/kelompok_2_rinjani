<?php

use Illuminate\Support\Facades\Route;
use Modules\Identity\Http\Controllers\ApiAuthController;

Route::post('login', [ApiAuthController::class, 'login'])->middleware('throttle:6,1');
Route::post('logout', [ApiAuthController::class, 'logout'])->middleware('auth:sanctum');
