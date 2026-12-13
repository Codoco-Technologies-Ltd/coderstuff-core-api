<?php

use App\Modules\Core\Http\HealthController;
use App\Modules\Core\Identity\Http\AccountController;
use App\Modules\Core\Identity\Http\AuthController;
use App\Modules\Core\Identity\Http\CredentialController;
use App\Modules\Core\Identity\Http\RequireMfa;
use App\Modules\Core\Identity\Http\SameOrigin;
use App\Modules\Core\Identity\Sessions;
use Illuminate\Support\Facades\Route;

// No middleware: probes send no session, token or tenant.
Route::get('health', [HealthController::class, 'live']);
Route::get('ready', [HealthController::class, 'ready']);
Route::get('.well-known/jwks.json', fn (Sessions $sessions) => ['keys' => [$sessions->jwk()]]);

Route::prefix('v1')->middleware('tenant')->group(function (): void {
    // No token yet, so a page from another address must be refused here.
    Route::middleware(SameOrigin::class)->group(function (): void {
        Route::post('auth/refresh', [AuthController::class, 'refresh'])->middleware('throttle:refresh');

        Route::middleware('throttle:sign-in')->group(function (): void {
            Route::post('auth/login', [AuthController::class, 'login']);
            Route::post('auth/mfa', [AuthController::class, 'mfa']);
            Route::post('auth/password/forgot', [CredentialController::class, 'forgot']);
            Route::post('auth/password/reset', [CredentialController::class, 'reset']);
            Route::post('invitations/accept', [CredentialController::class, 'accept']);
        });
    });

    Route::middleware('auth:token')->group(function (): void {
        // Open to an owner who has not yet set up two-step sign-in.
        Route::post('auth/logout', [AuthController::class, 'logout']);
        Route::get('me', [AccountController::class, 'me']);
        Route::post('me/mfa', [AccountController::class, 'startMfa']);
        Route::post('me/mfa/confirm', [AccountController::class, 'confirmMfa']);

        // Everything else goes here.
        Route::middleware(RequireMfa::class)->group(function (): void {
            Route::delete('me/mfa', [AccountController::class, 'removeMfa']);
            Route::get('me/companies', [AccountController::class, 'companies']);
            Route::get('me/sessions', [AccountController::class, 'sessions']);
            Route::delete('me/sessions', [AccountController::class, 'endOtherSessions']);
            Route::delete('me/sessions/{session}', [AccountController::class, 'endSession']);
            Route::post('auth/password/change', [CredentialController::class, 'change']);
        });
    });
});
