# User Management fix: verification

## Diagnosis (from code, no browser)
1. Password confirmation: Create form already had inputs named/id `password` and `password_confirmation`, both inside the one form posting to `owner.users.store`; unique ids; each toggle `aria-controls` its own input; `store()` already used `confirmed` + `Password::defaults()` (min 8). No JS existed on create/edit (no serialisation/stripping). `Hash::make` + model `hashed` cast does not double-hash (Laravel skips already-hashed values); test logs in with the entered password. **I could not reproduce "password field is required" server-side or in markup**, so no defect was found. Remaining candidates: password-manager autofill filling only one field, typing difference, or a stale page cached from before the toggle refactor (hard refresh). Edit User and owner/user profile password forms were checked; no defect (profile forms untouched).
2. Errors one by one: server already validates all fields at once (no bail), but there was no client validation and the Confirm field had no inline error or invalid style. Added both.
3. Lowercase: `'lowercase'` rule on store() and update(). `normaliseEmail()` lowercases before validation, so the rule could not fail on those paths as written; it is removed anyway. Normalisation (trim + mb_strtolower) is kept by design: mixed-case input is accepted and stored in one canonical lowercase form, so case-variant duplicates are rejected on every driver (sqlite tests are case-sensitive; MySQL utf8mb4_unicode_ci is case-insensitive per the earlier audit) and login (which lowercases) stays consistent. The typed case is NOT preserved; that is a decision for the owner (storing mixed case could lock users out on case-sensitive DBs). Profile controllers and public registration untouched.
4. "Reactivate" appeared in users/index.blade.php (confirm text + button label) and the status() flash message/docblock. Show page had none.

## Changes
- app/Http/Controllers/Owner/UserManagementController.php: removed `lowercase` (store, update); store: `password_confirmation` required with message "Please confirm the password."; update: `password_confirmation` `required_with:password` with message; flash "...has been activated."; docblock wording.
- resources/views/dashboard/users/create.blade.php and edit.blade.php: form ids, `data-server-error` on server error spans, invalid class + @error for password_confirmation, jQuery Validation inline script (same CDN scripts as profile/settings), focusInvalid false, errors placed after `.password-field`, unhighlight/errorPlacement remove server spans, duplicate-submit guard. Edit: password optional (minlength 8 only), confirmation required only when password filled, equalTo.
- resources/views/dashboard/users/index.blade.php: 'Reactivate' -> 'Activate' (confirm text and button).
- tests/Feature/Owner/UserManagementTest.php: renamed one test (`..._then_reactivate_...` -> `..._then_activate_...`); no assertion changes.
- tests/Feature/Owner/UserManagementValidationTest.php: new, 24 tests (password, all-errors-together, rendered DOM structure and error placement, email cases, edit, Activate wording, security).
- Not touched: routes, Spatie, models, middleware, auth, public JS, converters, analytics, dashboards.

## Results
`php artisan test` (full suite): **Tests: 303 passed (1477 assertions)**, 39.86s (baseline 279 + 24 new). Only a PHPUnit deprecation WARN about a `@dataProvider` doc-comment in the new test (harmless).
Not verifiable: JS runtime (node not installed, no browser). The jQuery Validation config was checked by code read and source assertions only; manual browser testing of the create/edit pages is still needed.
Temp: `run.txt` in this folder is the raw test output (could not delete: shell tool unreliable); safe to remove.
