<?php

use App\Http\Controllers\ReadinessController;
use App\Http\Controllers\SessionController;
use Illuminate\Support\Facades\Route;

Route::get('/health', ReadinessController::class)->withoutMiddleware('web');
Route::post('/login', [SessionController::class, 'login'])->middleware('throttle:login');
Route::post('/logout', [SessionController::class, 'logout'])->middleware('auth:web');
Route::post('/forgot-password', [SessionController::class, 'forgot'])->middleware('throttle:password-reset');
Route::post('/reset-password', [SessionController::class, 'reset'])->middleware('throttle:password-reset');
