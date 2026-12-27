<?php

use App\Http\Controllers\Central\TlsCheckController;
use App\Http\Middleware\CentralOnly;
use App\Http\Middleware\ResolveTenant;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // Loaded without the "api" group so that the tenant is always resolved before anything touches the database.
        then: function () {
            Route::prefix('api/v1')->group(__DIR__.'/../routes/api.php');
            Route::get('tls-check', TlsCheckController::class); // deploy/Caddyfile keeps this away from the internet
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // The tenant must be known before Sanctum looks up a token, because tokens live in the tenant's database.
        $middleware->prependToPriorityList(AuthenticatesRequests::class, ResolveTenant::class);
        $middleware->prependToPriorityList(AuthenticatesRequests::class, CentralOnly::class);
        $middleware->redirectGuestsTo(fn () => null);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Two people saving the same code at the same moment: the database stops the second one.
        $exceptions->render(fn (UniqueConstraintViolationException $e) => response()->json(['code' => 'duplicate', 'message' => 'This name, code or barcode is already in use.'], 422));
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());
    })->create();
