<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

/**
 * Regular-user My Profile.
 *
 * Authorization is enforced at the route level (auth + active + role:user).
 * The account acted upon is ALWAYS the authenticated user ($request->user());
 * no user id is read from request input. Role, permissions, status and id are
 * never editable here: only name/email (info form) or password (password form).
 */
class UserProfileController extends Controller
{
    public function edit(Request $request): View
    {
        return view('dashboard.profile.user', [
            'user' => $request->user(),
        ]);
    }

    /** Update name and email only (PATCH). */
    public function update(Request $request): RedirectResponse
    {
        $user = $request->user();

        // Normalise email like registration does (trim + lowercase).
        if (is_string($request->input('email'))) {
            $request->merge(['email' => mb_strtolower(trim($request->input('email')))]);
        }

        $validated = $request->validate([
            'name'  => ['required', 'string', 'max:255'],
            'email' => [
                'required', 'string', 'lowercase', 'email', 'max:255',
                Rule::unique('users', 'email')->ignore($user->id),
            ],
        ], [
            'email.unique' => 'An account with this email address already exists.',
        ]);

        $user->name  = $validated['name'];
        $user->email = $validated['email'];
        $user->save();

        return redirect()
            ->route('user.profile.edit')
            ->with('status', 'Your profile has been updated.');
    }

    /** Change password (PUT). Keeps the user signed in. */
    public function updatePassword(Request $request): RedirectResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'password'         => ['required', 'confirmed', Password::defaults()],
        ], [
            'current_password.required' => 'Please enter your current password.',
        ]);

        if (! Hash::check($validated['current_password'], $user->password)) {
            return back()
                ->withErrors(['current_password' => 'Your current password is incorrect.']);
        }

        // Stored hashed via the User model's 'hashed' cast (no double hashing).
        $user->password = $validated['password'];
        $user->setRememberToken(Str::random(60));
        $user->save();

        // Rotate the session id to prevent fixation; user stays signed in.
        $request->session()->regenerate();

        return redirect()
            ->route('user.profile.edit')
            ->with('password_status', 'Your password has been changed.');
    }
}
