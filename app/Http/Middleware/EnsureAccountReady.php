<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** Signs out deactivated users at once and makes a user with a temporary password choose a new one first. */
class EnsureAccountReady
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user->is_active) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')->withErrors('This account has been deactivated.');
        }
        if ($user->must_change_password && ! $request->routeIs('account', 'account.*', 'logout')) {
            return redirect()->route('account')->with('warning', 'Choose your own password before you continue.');
        }

        return $next($request);
    }
}
