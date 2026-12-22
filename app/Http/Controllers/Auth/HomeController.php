<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Authenticated landing dispatcher.
 *
 * /home and /dashboard are kept as stable, compatibility entry points (the auth
 * code and redirect()->intended() default may reference them). This controller
 * simply forwards each authenticated user to their role-specific dashboard,
 * where the real authorization middleware applies.
 */
class HomeController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        $user = $request->user();

        if ($user && $user->hasRole('owner')) {
            return redirect()->route('owner.dashboard');
        }

        return redirect()->route('user.dashboard');
    }
}
