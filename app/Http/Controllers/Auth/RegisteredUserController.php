<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\RegisterRequest;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\View\View;

class RegisteredUserController extends Controller
{
    /** The only role public registration may ever grant. */
    private const PUBLIC_ROLE = 'user';

    /** Show the registration form. */
    public function create(): View
    {
        return view('auth.register');
    }

    /**
     * Handle a registration request.
     *
     * The role is assigned server-side and is NEVER taken from request input,
     * so a visitor cannot register as an owner or grant themselves permissions.
     */
    public function store(RegisterRequest $request): RedirectResponse
    {
        $validated = $request->validated();

        try {
            $user = User::create([
                'name'     => $validated['name'],
                'email'    => $validated['email'],
                'password' => Hash::make($validated['password']),
            ]);
        } catch (UniqueConstraintViolationException) {
            // Race: another request registered this email after validation passed.
            throw ValidationException::withMessages([
                'email' => 'An account with this email address already exists.',
            ]);
        }

        // Every public registration is a plain "user". Hard-coded on the server.
        $user->assignRole(self::PUBLIC_ROLE);

        event(new Registered($user));

        Auth::login($user);
        $request->session()->regenerate();

        // Straight to the user dashboard (what 'home' would redirect a plain
        // user to anyway) so the one-request flash message is not lost.
        return redirect()
            ->route('user.dashboard')
            ->with('status', 'Your account has been created. Welcome to DocuLite!');
    }
}
