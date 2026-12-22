<?php

use App\Http\Middleware\EnsureRole;
use App\Http\Middleware\ScrubControlCharacters;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Believe X-Forwarded-* only from a reverse proxy on a private network.
        // Trusting '*' would let any client forge X-Forwarded-For and dodge every
        // rate limiter keyed on ip().
        $middleware->trustProxies(at: ['127.0.0.1', '::1', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', 'fc00::/7']);
        $middleware->alias(['role' => EnsureRole::class]);
        // Guests go to the shared staff login, which then routes them by role.
        $middleware->redirectGuestsTo(fn () => '/login');
        $middleware->appendToGroup('web', [SecurityHeaders::class, ScrubControlCharacters::class]);
        // Changing the account password signs out every other session.
        $middleware->authenticateSessions();
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*', 'shop/api/*') || $request->expectsJson());

        // An id in the URL that is no valid number (/admin/orders/abc) reaches Postgres as a
        // failed cast. That is a page that does not exist. Anything else, including a value
        // that overflows its column on a write, is a real error and stays one.
        $exceptions->render(function (QueryException $e, Request $request) {
            if (! $request->isMethodSafe() || ! in_array($e->getCode(), ['22P02', '22003'], true)) {
                return null;
            }

            return ($request->expectsJson() || $request->is('api/*', 'shop/api/*'))
                ? response()->json(['message' => 'Not found.'], 404)
                : response('Not found.', 404);
        });
    })->create();
