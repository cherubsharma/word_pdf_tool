<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ensures an authenticated request belongs to an active account.
 *
 * If an owner deactivates an account mid-session, the next authenticated
 * request from that account is logged out and redirected to the login page
 * with a safe message. Guests pass straight through (the `auth` middleware
 * is responsible for them).
 *
 * The login and logout routes are exempt so a just-deactivated session can
 * still complete a logout without hitting a redirect loop.
 */
class EnsureAccountIsActive
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): \Symfony\Component\HttpFoundation\Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        // Never interfere with logging out or the login page itself; otherwise
        // a deactivated user could be trapped in a redirect loop.
        if ($request->routeIs('logout') || $request->routeIs('login')) {
            return $next($request);
        }

        $user = $request->user();

        if ($user !== null && ! $user->is_active) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()
                ->route('login')
                ->with('status', 'Your account has been deactivated. Please contact an administrator.');
        }

        return $next($request);
    }
}
