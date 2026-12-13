<?php

use App\Modules\Core\Http\HealthController;
use Illuminate\Support\Facades\Route;

// No middleware: probes send no session, token or tenant.
Route::get('health', [HealthController::class, 'live']);
Route::get('ready', [HealthController::class, 'ready']);
