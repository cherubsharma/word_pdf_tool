<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class AuthenticatedSessionController extends Controller
{
    /** Show the login form. */
    public function create(): View
    {
        return view('auth.login');
    }

    /**
     * Handle a login request.
     *
     * Validation, rate limiting, and the generic invalid-credential message
     * all live in LoginRequest::authenticate().
     */
    public function store(LoginRequest $request): RedirectResponse
    {
        $request->authenticate();

        $request->session()->regenerate();

        return redirect()->intended($this->redirectPath());
    }

    /** Log the user out securely. */
    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/');
    }

    /**
     * Resolve the post-login landing path based on the user's Spatie role.
     *
     * Dashboards do not exist yet, so both roles currently land on the
     * temporary authenticated "home" route. This is a server-side role check,
     * not link hiding. The path is always an internal named route, so there is
     * no open-redirect risk from this method; redirect()->intended() also only
     * honours a previously-stored internal intended URL.
     */
    protected function redirectPath(): string
    {
        $user = Auth::user();

        if ($user && $user->hasRole('owner')) {
            // Owners are destined for the Owner Dashboard (a later step). Until
            // that route exists we fall back to the temporary /home landing.
            return $this->routeOrFallback('owner.dashboard', 'home');
        }

        // Regular users are destined for the User Dashboard (a later step).
        return $this->routeOrFallback('user.dashboard', 'home');
    }

    /**
     * Resolve a named route if it is registered, otherwise fall back to another
     * named route. Both arguments are internal route names (never user input),
     * so this cannot produce an open redirect.
     */
    protected function routeOrFallback(string $preferred, string $fallback): string
    {
        return \Illuminate\Support\Facades\Route::has($preferred)
            ? route($preferred)
            : route($fallback);
    }
}
