<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // MCP-Schnittstelle: eigene Datei, damit die Zugangsregeln dort stehen,
        // wo die Route steht, und nicht zwischen den Webrouten untergehen.
        then: function () {
            // Ohne die Web-Middleware: ein MCP-Client hat weder Session noch
            // CSRF-Token, und beides braucht er nicht — er weist sich über sein
            // Bearer-Token aus.
            Route::group([], __DIR__.'/../routes/ai.php');
        },
    )
    ->withMiddleware(function (Middleware $middleware) {
        //
    })
    ->withExceptions(function (Exceptions $exceptions) {
        //
    })->create();
