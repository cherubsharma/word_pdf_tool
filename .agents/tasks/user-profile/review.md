# User My Profile page (/user/profile)

Adds a regular-user profile page with a name/email card, a change-password card and a read-only account card. It reuses the owner ProfileController design and the existing dash-* CSS. Routes sit in a `role:user` group inside `auth`+`active`. The sidebar and dashboard "Soon" placeholders now link to the page. No new CSS, JS or migrations. The review relied on `verification.md` (223 tests passing) plus direct reading of the controller, view, routes, layout and CSS. Suites were not re-run.

Watch for: other devices stay signed in after a password change (confirmed, same as the owner flow, not blocking). The account-status line is hard-coded "Active" (confirmed, low).

**Verdict**: APPROVED

## High-level view

Authorization is route-level only: GET/PATCH/PUT `/user/profile[/password]` are in `role:user` under `auth`+`active`. There are no route parameters, and the controller only uses `$request->user()`. Owners get 403, guests are redirected, and inactive users are logged out by the middleware.

Writes are whitelisted. The info form assigns only name and email. The password form assigns only password. Role, is_active, email_verified_at and id from the request are never read. Email is trimmed and lowercased as in registration and login. Uniqueness ignores only the user's own id.

The password flow checks the current password with `Hash::check`, uses `Password::defaults()` with `confirmed`, and relies on the model's hashed cast, so it is hashed once. It rotates the remember token and regenerates the session, matching the owner controller. Password fields never use `old()`. Errors and flashes are separate per card.

The view uses only existing CSS classes. Those classes are all defined in dashboard.css, which has 1024/768/480 media queries. Nothing new was appended.

<details>
<summary>Issues (4)</summary>

1. **Other sessions survive password change** (low, confirmed) — `logoutOtherDevices` is not called. This matches the owner controller. Consider adding it to both in a later task. Not blocking.
2. **Static "Active" status** (low, confirmed) — The label is hard-coded. This is harmless because inactive users cannot reach the page. Optionally bind it to `is_active`.
3. **Duplicated "Member since"** (low, confirmed) — The row appears in both the Personal Information card and the Account Information card. Remove one.
4. **Inline style** (low, confirmed) — `style="margin-top:18px"` on the profile form. Prefer a class. Cosmetic.

</details>

<details>
<summary>Details</summary>

## Email normalisation and uniqueness

The controller merges `strtolower(trim(email))` into the request before validation. This is the same normalisation as `RegisterRequest` and `LoginRequest`. Because it is guarded by `is_string`, array input does not cause a type error and fails the `string` rule instead. Uniqueness uses `Rule::unique('users','email')->ignore($user->id)`, so only the user's own row is exempt. Normalising the email is an improvement over the owner controller, which skips it.

## Password change and sessions

A wrong current password returns an error on `current_password`, and the field is rendered inside the password card. The new password is assigned in plain text and hashed once by the cast. The session id is regenerated and the remember token is rotated. Only the current device's session is preserved implicitly. Other devices with an existing session cookie remain valid until expiry, because the session driver is not purged and `logoutOtherDevices` is not used. That is a deliberate parity with the owner flow, so it is a hardening opportunity rather than a defect.

## Tests

Test names cover guest, owner 403, inactive, CSRF and method spoofing, active nav state, owner nav unchanged, injected-field and id-tampering ignored, uniqueness with own-email allowed, trim/lowercase, wrong, mismatched and weak passwords, no password echo, forms not cross-updating, and error placement per card. The names match the claimed behaviour. I did not execute them. The browser-based responsive check was not done by the coder (stated in verification.md) and was not done by me. It is mitigated by the reuse of existing responsive classes.

## Regression surface

The owner branch of the layout is untouched. Routes for owner, analytics, settings, converters and QR are unchanged apart from the new group and import. The coder's statement that bootstrap/app.php, config, seeders and app.js were not touched by this task could not be checked against git, because the tree is dirty and uncommitted. Those files show as modified or untracked from earlier work. Nothing in the profile code depends on or alters them.

</details>

<details>
<summary>File map</summary>

- app/Http/Controllers/UserProfileController.php: edit, update and updatePassword
- resources/views/dashboard/profile/user.blade.php: the three cards
- routes/web.php: three routes in a role:user group
- resources/views/layouts/dashboard.blade.php: user nav link with active state
- resources/views/dashboard/user.blade.php: account panel link
- tests/Feature/UserProfileTest.php: 21 tests
- tests/Feature/UserDashboardTest.php: one assertion updated

</details>
