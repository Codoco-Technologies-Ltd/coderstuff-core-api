<?php

use App\Modules\Core\Tenancy\ResolveTenant;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        commands: __DIR__.'/../routes/console.php',
        // Each module owns its routes and adds its own middleware.
        then: function (): void {
            foreach (glob(__DIR__.'/../app/Modules/*/routes.php') ?: [] as $routes) {
                Route::group([], $routes);
            }
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias(['tenant' => ResolveTenant::class]);
        // There is no sign-in page to send a guest to: without this a request not asking for JSON errs with 500.
        $middleware->redirectGuestsTo(fn (): ?string => null);
        // The company is known before anyone is authenticated or any record is looked up.
        $middleware->prependToPriorityList(AuthenticatesRequests::class, ResolveTenant::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // This is an API: errors are always JSON.
        $exceptions->shouldRenderJsonWhen(fn (): bool => true);
    })->create();
