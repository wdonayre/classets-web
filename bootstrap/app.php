<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api/v1',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [
            \App\Http\Middleware\HandleInertiaRequests::class,
        ]);
        // The local blob links are signed one-object URLs used by devices; no session or CSRF.
        $middleware->validateCsrfTokens(except: ['blob/*']);
        $middleware->alias(['superadmin' => \App\Http\Middleware\Superadmin::class]);
        $middleware->redirectGuestsTo('/sign-in');
        $middleware->redirectUsersTo('/files');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
