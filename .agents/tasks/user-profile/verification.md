# User My Profile: Verification

## Files
Created:
- app/Http/Controllers/UserProfileController.php (edit, update, updatePassword)
- resources/views/dashboard/profile/user.blade.php
- tests/Feature/UserProfileTest.php (21 tests)

Modified:
- routes/web.php: `use UserProfileController` plus 3 routes in a `role:user` group inside the existing `['auth','active']` group.
- resources/views/layouts/dashboard.blade.php: the non-owner disabled "My Profile / Soon" span is now `<a class="dash-nav-link @yield('nav-profile-active')" href="{{ route('user.profile.edit') }}">My Profile</a>`. The owner branch is unchanged.
- resources/views/dashboard/user.blade.php: the account panel's `My Profile (Soon)` span is now a `dash-btn` link to `user.profile.edit`.
- tests/Feature/UserDashboardTest.php: one assertion. `assertSee('My Profile (Soon)')` was replaced with an assertion for the profile link href plus `assertDontSee('My Profile (Soon)')`.

Not modified: Owner ProfileController and its view, User model, `$fillable`, auth controllers and requests, roles and permissions, seeders, bootstrap/app.php, config, CSS (no new CSS was needed because existing dash-*/ud-* classes cover it), and JS.

## Routes
- GET   /user/profile           user.profile.edit
- PATCH /user/profile           user.profile.update
- PUT   /user/profile/password  user.profile.password
Middleware: auth, active, role:user. No route parameters.

## Validation (inline `$request->validate`, mirrors the Owner ProfileController)
- Before validation, email is normalised to `strtolower(trim())`, the same as `RegisterRequest::prepareForValidation`.
- name: required|string|max:255
- email: required|string|lowercase|email|max:255|Rule::unique('users','email')->ignore($user->id)
- current_password: required|string, then `Hash::check` against the stored hash. On failure the error goes on `current_password` (same as the owner flow).
- password: required|confirmed|Password::defaults() (same as RegisterRequest and the owner flow, min 8).
- The owner flow does not enforce "new password differs from current", so this one doesn't either.

## Mass assignment, hashing and session handling
- Only `$user->name` and `$user->email` are assigned explicitly from the validated data. Any other input (role, roles, permissions, is_active, password, email_verified_at, id, user_id) is ignored. The password form assigns only `password`.
- The password is assigned as plain text and hashed once by the model's `'hashed'` cast, the same as the owner flow.
- After a password change the remember_token is rotated and `session()->regenerate()` is called, so the user stays signed in. This matches the owner flow.
- An email change doesn't touch `email_verified_at` or the session (mirrors the owner flow; there is no verification flow).
- Password inputs never use `old()`. They use type=password with autocomplete current-password/new-password. Errors use the default bag with distinct field names, so they render inside their own card. Each card has its own flash: `status` for info, `password_status` for password.

## Tests (sqlite :memory:)
- New: tests/Feature/UserProfileTest.php has 21 tests, 113 assertions, all passing.
- Regression run of UserProfileTest + UserDashboardTest + Owner/ProfileTest: all pass.
- Full suite (`php artisan test`): 223 tests, 928 assertions, 0 failures, 0 errors (baseline 202 + 21 new).

## Not verified
- I did no manual browser check of the responsive layout. The page only uses existing responsive dash-*/ud-* classes, with no new CSS.
- The account status label is static ("Active"). Inactive users can't reach the page because the `active` middleware logs them out.
