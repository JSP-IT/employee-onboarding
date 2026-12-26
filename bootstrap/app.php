<?php

use App\Http\Controllers\Auth\OidcController;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\RefuseEndedSignOn;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetLocale;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [RefuseEndedSignOn::class, SetLocale::class, SecurityHeaders::class]);
        // Before anything asks who is signed in.
        $middleware->prependToPriorityList(before: AuthenticatesRequests::class, prepend: RefuseEndedSignOn::class);
        // The language is set before route model binding, so that a 404 for a missing record is shown in the user's language.
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: SetLocale::class);
        $middleware->alias(['active' => EnsureUserIsActive::class]);
        $middleware->redirectGuestsTo(OidcController::signInUrl(...));
        $middleware->redirectUsersTo(fn () => route('dashboard'));
        // The suite import reads the export document as it is: spaces and empty strings are data there, and a large
        // body is not decoded twice.
        $import = fn (Request $request) => $request->is('api/suite/import');
        $middleware->trimStrings(except: [$import]);
        $middleware->convertEmptyStringsToNull(except: [$import]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
