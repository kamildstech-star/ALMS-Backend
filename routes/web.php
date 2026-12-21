<?php

use App\Http\Controllers\ReadinessController;
use Illuminate\Support\Facades\Route;

Route::get('/health', ReadinessController::class)->withoutMiddleware('web');
