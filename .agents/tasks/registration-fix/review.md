# Registration and login input normalisation, confirmation field handling, and double-submit guard

The change hardens the public register/login flow. Email is trimmed and `mb_strtolower`'d in `prepareForValidation()` on both RegisterRequest and LoginRequest. The register form gets its own `password_confirmation` required rule and error slot. The controller assigns a hard-coded `user` role and converts a duplicate-key race into an email validation error. The client script gets a double-submit guard, server-error replacement, and `focusInvalid: false`. The dashboard renders the success flash. The coder's notes state honestly that the reported password mismatch was NOT reproduced and that the root cause is inferred.

Watch for: (1) the password mismatch root cause is inferred only (possible; stated as such in the notes); (2) the owner Create/Edit User and owner/user password forms still lack email normalisation and still emit the default "must be lowercase" message (confirmed, out of the allowed scope); (3) the JS behaviour is covered only by source-string tests, never run in a browser (confirmed); (4) forbidden-area edits cannot be diffed because nearly the whole tree is untracked (confirmed).

**Verdict**: APPROVED

## High-level view

Normalisation is server-side and consistent across register and login. The login throttle key reads the merged, normalised email, so differently cased or padded variants share one bucket. Uniqueness is checked after lowercasing, which is correct on case-sensitive SQLite and redundant but harmless on MySQL's case-insensitive collation. A concurrent duplicate insert is caught as `UniqueConstraintViolationException` and surfaced as a field error instead of a 500. That race path has no test.

The mismatch investigation concluded no defect exists on the public form. The markup has unique ids, the toggle buttons have no `name`, `aria-controls` points at each button's own input, and `equalTo: '#password'` matches the real id. `password-toggle.js` only flips `type`, and the fields have no `old()` repopulation. The `confirmed` rule and `password_confirmation` are retained. The extra `required` on the confirmation field only adds a message slot.

All fields validate together. There is no `bail` or `stopOnFirstFailure`, and the client sets `focusInvalid: false`. Client errors render after the `.password-field` wrapper, reuse `.input-error` and `.auth-error`, and replace the server-rendered message for the same field. Client `minlength` 8 matches `Password::defaults()` (not overridden in AppServiceProvider per the notes). No validation rule is weakened: unique, email, max 255 and the password policy are all intact.

Role assignment is the constant `user`. `User::$fillable` is name, email and password only, and `is_active` is deliberately excluded. The role, roles, permissions, is_active, id and email_verified_at injection test checks that exactly one owner exists. Owner-only routes and middleware are untouched, and registration remains public.

## Issues (4)

<details>
<summary>Issues (4)</summary>

1. **Mismatch root cause inferred, not reproduced** (possible, low) — the notes say so honestly; the form-level causes are ruled out by markup tests. No action needed beyond monitoring user reports.
2. **Owner user-management and profile forms lack email normalisation** (confirmed, low, out of scope) — Owner Create/Edit User still rejects `CherubSharma@Gmail.com` with the default "must be lowercase" message. Follow up with a separate, authorised change.
3. **Client behaviour only source-asserted** (confirmed, low) — the double-submit guard, bfcache restore and error replacement were never run in a browser. Do a manual browser check before release.
4. **Duplicate-key race path and legacy mixed-case emails untested** (confirmed, low) — the race catch has no test. Legacy uppercase rows would lock out login only on a case-sensitive DB (SQLite). Run the `BINARY email <> LOWER(email)` check on any non-MySQL data before deploying.

</details>

<details>
<summary>Details</summary>

## Email normalisation and the throttle key

`RegisterRequest` and `LoginRequest` both merge `mb_strtolower(trim(email))` before rules run. This fixes the non-ASCII case where the byte-based `strtolower` left characters the `lowercase` rule (which uses mb) then rejected. `throttleKey()` reads `input('email')` after the merge, so a padded uppercase email and its lowercase form share one limiter bucket. A test covers this. Login has no `lowercase` or `unique` rule, so it cannot reject legacy rows by itself. Lookup behaviour for legacy mixed-case rows depends on the collation, which is the lockout risk in issue 4. The notes record the analysis and a proposed check query, and no data or migration changes were made.

## Duplicate email handling

`Rule::unique('users','email')` runs against the lowercased value, which yields case-insensitive behaviour on every driver. The controller wraps `User::create` and turns a `UniqueConstraintViolationException` into the same field message. The message is identical to the rule's message, so users see consistent text. The race itself is not exercised by a test.

## Confirmation field and toggle wiring

The markup test asserts one `password` and one `password_confirmation` input. Both have unique ids, no `value`, and each is paired with exactly one toggle whose `aria-controls` and `data-pw-toggle` equal its own input id. The toggles have no `name`, and the form's named controls are exactly the token plus four fields. `password-toggle.js` contains no `.value` or `.val(` access. The auth.js blur handler touches only the email. These tests are source-regex based, so they would not catch a runtime mutation introduced elsewhere.

## Duplicate-submission guard

`submitHandler` runs only after validation passes. It sets `data-submitting`, disables the button, and calls native `form.submit()`. Because the button is disabled after the handler runs, the POST still carries the form fields. A second click is ignored. No server-side idempotency exists, but the unique rule and the DB constraint prevent duplicate accounts. The `pageshow` handler restores the button after a back-navigation. The guard cannot block a legitimate first submission.

## Success flash

The controller redirects directly to `user.dashboard` with `status`. The previous `home` redirect would have dropped the flash through a second redirect. The dashboard renders `.dash-flash.is-success`, and a followed-redirect test asserts the message is visible. The modified `RegistrationTest` assertion encoded the old redirect target, not a security behaviour, so the change to it is legitimate.

## Scope and forbidden areas

`bootstrap/app.php`, routes, `User.php`, converters and similar files show as modified or untracked against HEAD. The repo has one commit and most of the app is untracked, so a per-change diff against a baseline is not available. The notes state that none of them were touched for this task. The fillable list, role constant and flash are consistent with that. The auth-specific files read here show no changes outside registration/login. Third-party scripts load from CDNs without SRI, which is pre-existing.

## Test quality

The tests are not vacuous. Escalation checks assert the role names, `is_active`, a null `email_verified_at`, and that exactly one owner exists. The owner-route tests assert 403 for a plain user and a redirect for guests. The empty-form test checks each message's position inside its own `.auth-field`. Weaker spots are the JS tests, which are string assertions (issue 3), and the `stopOnFirstFailure` reflection test, which guards only against a future regression.

</details>

<details>
<summary>File map</summary>

- app/Http/Requests/Auth/RegisterRequest.php: mb normalisation, confirmation required rule, messages
- app/Http/Requests/Auth/LoginRequest.php: mb normalisation
- app/Http/Controllers/Auth/RegisteredUserController.php: role constant, race catch, flash redirect
- resources/views/auth/register.blade.php: confirmation error slot, data-server-error, email attributes
- resources/views/auth/login.blade.php: email attributes
- public/js/auth.js: submit guard, error replacement, focusInvalid, email blur
- public/css/auth.css: disabled button rule
- resources/views/dashboard/user.blade.php: flash
- tests/Feature/Auth/RegistrationValidationTest.php: new tests; RegistrationTest.php: redirect target

</details>
