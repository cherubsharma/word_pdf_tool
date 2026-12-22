<?php

namespace App\Http\Controllers\Owner;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

/**
 * Owner User Management.
 *
 * Authorization is enforced at the route level (auth + active + role:owner).
 * The safeguards in status()/destroy() are additional server-side business
 * rules — they never rely on the client hiding a control.
 *
 * Sensitive fields (password, remember_token) are never exposed: the User
 * model's $hidden list protects serialization and the views only render safe
 * display fields.
 */
class UserManagementController extends Controller
{
    /**
     * List users, newest first, with an optional name/email search.
     */
    public function index(Request $request): View
    {
        $q = trim((string) $request->input('q', ''));

        $users = User::query()
            ->with('roles:id,name')
            ->when($q !== '', function ($query) use ($q) {
                $query->where(function ($inner) use ($q) {
                    $inner->where('name', 'like', "%{$q}%")
                        ->orWhere('email', 'like', "%{$q}%");
                });
            })
            ->latest('created_at')
            ->paginate(15)
            ->withQueryString();

        return view('dashboard.users.index', [
            'users' => $users,
            'q'     => $q,
        ]);
    }

    /**
     * Show the "create user" form.
     */
    public function create(): View
    {
        return view('dashboard.users.create');
    }

    /**
     * Persist a new user (POST).
     *
     * SECURITY: This only ever creates a plain `user`. The role is assigned
     * server-side and is NEVER read from request input, so no injected
     * role/roles/permissions field can escalate privileges. is_active is not
     * mass-assignable and defaults to true (DB default), so new accounts are
     * active. Owner accounts are NOT creatable here — OwnerSeeder remains the
     * only owner-creation path.
     */
    public function store(Request $request): RedirectResponse
    {
        $this->normaliseEmail($request);

        $validated = $request->validate([
            'name'     => ['required', 'string', 'max:255'],
            'email'    => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'confirmed', Password::defaults()],
            'password_confirmation' => ['required'],
        ], [
            'password_confirmation.required' => 'Please confirm the password.',
        ]);

        $user = User::create([
            'name'     => $validated['name'],
            'email'    => $validated['email'],
            'password' => Hash::make($validated['password']),
        ]);

        // Plain user role, hard-coded on the server.
        $user->assignRole('user');

        return redirect()
            ->route('owner.users.index')
            ->with('success', "{$user->name}'s account has been created.");
    }

    /**
     * Show the "edit user" form for an eligible account.
     *
     * Owners are not editable through this user-management form (self-profile
     * and owner management are intentionally out of scope), so we redirect
     * owner targets back with a clear message.
     */
    public function edit(Request $request, User $user): View|RedirectResponse
    {
        if ($guard = $this->guardAgainstEditingPrivilegedAccount($request, $user)) {
            return $guard;
        }

        return view('dashboard.users.edit', [
            'user' => $user,
        ]);
    }

    /**
     * Update an eligible user's name/email and, optionally, password (PUT).
     *
     * SECURITY: only name/email/password are touched. Role and status are never
     * read here, so this form cannot change roles/permissions or activation.
     * Leaving both password fields blank preserves the current password.
     */
    public function update(Request $request, User $user): RedirectResponse
    {
        if ($guard = $this->guardAgainstEditingPrivilegedAccount($request, $user)) {
            return $guard;
        }

        $this->normaliseEmail($request);

        $validated = $request->validate([
            'name'  => ['required', 'string', 'max:255'],
            // Allow the user's own current email; block collisions with others.
            'email' => ['required', 'string', 'email', 'max:255',
                        Rule::unique('users', 'email')->ignore($user->id)],
            // Optional: only validated/applied when a new password is supplied.
            'password' => ['nullable', 'confirmed', Password::defaults()],
            'password_confirmation' => ['required_with:password'],
        ], [
            'password_confirmation.required_with' => 'Please confirm the new password.',
        ]);

        $user->name  = $validated['name'];
        $user->email = $validated['email'];

        // Only change the password when a new one was actually provided.
        if (! empty($validated['password'])) {
            $user->password = Hash::make($validated['password']);
        }

        $user->save();

        return redirect()
            ->route('owner.users.index')
            ->with('success', "{$user->name}'s account has been updated.");
    }

    /**
     * Trim + lowercase the email before validation/uniqueness (strings only).
     */
    private function normaliseEmail(Request $request): void
    {
        if (is_string($request->input('email'))) {
            $request->merge(['email' => mb_strtolower(trim($request->input('email')))]);
        }
    }

    /**
     * Shared guard: this user-management form may only edit ordinary,
     * non-owner accounts and never the acting owner's own account. Returns a
     * redirect to block, or null to allow.
     */
    private function guardAgainstEditingPrivilegedAccount(Request $request, User $user): ?RedirectResponse
    {
        if ($user->id === $request->user()->id) {
            return redirect()
                ->route('owner.users.index')
                ->with('error', 'You cannot edit your own account here. A dedicated profile page will handle that.');
        }

        if ($user->hasRole('owner')) {
            return redirect()
                ->route('owner.users.index')
                ->with('error', 'Owner accounts cannot be edited from User Management.');
        }

        return null;
    }

    /**
     * Show a single user's non-sensitive details.
     */
    public function show(User $user): View
    {
        $user->load('roles:id,name');

        return view('dashboard.users.show', [
            'user' => $user,
        ]);
    }

    /**
     * Toggle a user's active status (PATCH).
     *
     * Safeguards enforced before any mutation:
     *  - an owner cannot deactivate their own account;
     *  - the last active owner cannot be deactivated.
     * Activation is always permitted.
     */
    public function status(Request $request, User $user): RedirectResponse
    {
        $deactivating = $user->is_active;

        if ($deactivating) {
            if ($user->id === $request->user()->id) {
                return redirect()
                    ->route('owner.users.index')
                    ->with('error', 'You cannot deactivate your own account.');
            }

            // Block disabling the final active owner so the system always
            // retains at least one owner who can sign in.
            if ($user->hasRole('owner') && User::role('owner')->where('is_active', true)->count() <= 1) {
                return redirect()
                    ->route('owner.users.index')
                    ->with('error', 'You cannot deactivate the last active owner account.');
            }
        }

        // is_active is not mass-assignable; set it explicitly.
        $user->forceFill(['is_active' => ! $user->is_active])->save();

        $message = $user->is_active
            ? "{$user->name}'s account has been activated."
            : "{$user->name}'s account has been deactivated.";

        return redirect()
            ->route('owner.users.index')
            ->with('success', $message);
    }

    /**
     * Delete a user (DELETE).
     *
     * Safeguards:
     *  - an owner cannot delete their own account;
     *  - the last owner cannot be deleted.
     * Spatie's pivot rows (model_has_roles, …) are cleaned up by delete();
     * nothing else is cascade-deleted. An unexpected QueryException is caught
     * and reported so the record is preserved.
     */
    public function destroy(User $user): RedirectResponse
    {
        if ($user->id === auth()->id()) {
            return redirect()
                ->route('owner.users.index')
                ->with('error', 'You cannot delete your own account.');
        }

        if ($user->hasRole('owner') && User::role('owner')->count() <= 1) {
            return redirect()
                ->route('owner.users.index')
                ->with('error', 'You cannot delete the last owner account.');
        }

        try {
            $name = $user->name;
            $user->delete();
        } catch (QueryException $e) {
            return redirect()
                ->route('owner.users.index')
                ->with('error', 'This account could not be deleted because it has related records. The account was preserved.');
        }

        return redirect()
            ->route('owner.users.index')
            ->with('success', "{$name}'s account has been deleted.");
    }
}
