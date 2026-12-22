<?php

namespace App\Http\Controllers\Owner;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

/**
 * Owner My Profile.
 *
 * Authorization is enforced at the route level (auth + active + role:owner).
 * The account acted upon is ALWAYS the authenticated user ($request->user());
 * no user id is ever read from request input, so the owner can only edit their
 * own account. Role, permissions, status, and id are never editable here.
 */
class ProfileController extends Controller
{
    /** Show the profile page (information + change-password cards). */
    public function edit(Request $request): View
    {
        return view('dashboard.profile.edit', [
            'user' => $request->user(),
        ]);
    }

    /**
     * Update the authenticated owner's name and email only (PATCH).
     */
    public function update(Request $request): RedirectResponse
    {
        $user = $request->user();

        // Normalise email before validation/uniqueness (trim + lowercase).
        if (is_string($request->input('email'))) {
            $request->merge(['email' => mb_strtolower(trim($request->input('email')))]);
        }

        $validated = $request->validate([
            'name'  => ['required', 'string', 'max:255'],
            'email' => [
                'required', 'string', 'lowercase', 'email', 'max:255',
                // Allow the owner's own current email; block collisions.
                Rule::unique('users', 'email')->ignore($user->id),
            ],
        ]);

        // Assign only the whitelisted fields. Role/permissions/status/id are
        // never touched here.
        $user->name  = $validated['name'];
        $user->email = $validated['email'];
        $user->save();

        return redirect()
            ->route('owner.profile.edit')
            ->with('status', 'Your profile has been updated.');
    }

    /**
     * Change the authenticated owner's password (PUT).
     *
     * Verifies the current password, enforces a strong new password with
     * confirmation, stores it hashed (via the model's hashed cast), and keeps
     * the owner logged in by regenerating the session + remember token.
     */
    public function updatePassword(Request $request): RedirectResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'current_password'  => ['required', 'string'],
            'password'          => ['required', 'confirmed', Password::defaults()],
        ], [
            'current_password.required' => 'Please enter your current password.',
        ]);

        // Verify the current password without revealing whether it was the
        // field that failed beyond a clear message.
        if (! Hash::check($validated['current_password'], $user->password)) {
            return back()
                ->withErrors(['current_password' => 'Your current password is incorrect.']);
        }

        // Stored hashed via the User model's 'password' => 'hashed' cast.
        $user->password = $validated['password'];
        $user->setRememberToken(\Illuminate\Support\Str::random(60));
        $user->save();

        // Keep the owner logged in but rotate the session to prevent fixation.
        $request->session()->regenerate();

        return redirect()
            ->route('owner.profile.edit')
            ->with('password_status', 'Your password has been changed.');
    }
}
