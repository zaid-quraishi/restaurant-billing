<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class EnsureRole
{
    // Usage: ->middleware('role:cashier,waiter'). Owner always passes.
    public function handle(Request $request, Closure $next, string ...$roles)
    {
        $user = $request->user();

        if (! $user) {
            return redirect('/login');
        }
        if ($user->role === 'owner' || in_array($user->role, $roles, true)) {
            return $next($request);
        }

        // Wrong role → send them to their own home screen.
        return redirect($user->homeRoute());
    }
}
