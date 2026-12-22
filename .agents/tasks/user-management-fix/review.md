# Owner User Management validation, email normalisation and Activate wording

The change adds a client-side jQuery Validation layer to Create/Edit User, makes `password_confirmation` an explicit server rule, drops the redundant `lowercase` rule, and renames "Reactivate" to "Activate". The reported "password field is required" error was not reproduced, and the coder says so, listing candidate causes (autofill, stale cache). Nothing was invented. The full suite was run (303 passed, 1477 assertions) per verification.md. Nothing in the changed files weakens validation or authorization.

Watch for: (1) the typed email case is not preserved because it is still lowercased on save; the coder flags this as an owner decision (confirmed). (2) The client validation could not be run (no node, no browser), so it is verified by code read only (confirmed). (3) I could not check the forbidden-areas list against `git status`, because the shell tool returned no output (confirmed limitation).

**Verdict**: APPROVED

## High-level view

The root cause of the password error was honestly left as not reproduced. The markup, field names and the `confirmed` rule were already correct, so the change hardens the contract: confirmation is now required with its own message, and the Edit form requires it only when a password is typed. Password policy (`Password::defaults()`, default min 8) is unchanged. Hashing is a single `Hash::make`, and a test confirms login works with the entered password.

Server validation never used `bail`, so it was already all-at-once. The gap was client-side, and the new jQuery Validation config covers every mandatory field. The `equalTo: '#password'` selector matches the real ids. Minlength 8 matches the backend, and Edit makes the rules conditional. `focusInvalid` is false. Errors are inserted after `.password-field`, use the existing `.is-invalid` / `.dash-field-error` styles (both present in dashboard.css), and server-rendered spans are removed when a field becomes valid.

The `lowercase` rule is removed from store and update. Trim and `mb_strtolower` normalisation is retained, so case-variant duplicates are rejected and unique/ignore-id rules remain. "Reactivate" no longer appears in app, resources or public; the only match is the test asserting its absence. Confirmation dialogs and the owner/self guards are intact. Routes, roles and the public registration path are untouched.

<details>
<summary>Issues (4)</summary>

1. **Email case not preserved** (possible, design decision) — "Accept uppercase" is met by accepting and canonicalising to lowercase; the displayed case is lost. Confirm with the owner that this is acceptable.
2. **Client JS untested** (confirmed) — no runtime check was possible. Manually test create/edit in a browser: empty submit, mismatch, valid submit, and the bfcache back button.
3. **Forbidden-area diff not independently verified** (confirmed limitation) — `git status` could not be run. Check that no files outside the task scope changed.
4. **Mismatch error is attached to `password`** (confirmed, low) — the server places the "confirmation does not match" message on the password field, while the client places it on the confirm field. This is cosmetic.

</details>

<details>
<summary>Details</summary>

## Password confirmation: explicit rule, unchanged policy

`store()` keeps `required|confirmed|Password::defaults()` and adds `password_confirmation => required` with a custom message. `update()` uses `nullable|confirmed` plus `required_with:password`, so a blank pair leaves the hash untouched (tested). Hashing goes through `Hash::make` on the validated plaintext once. The test checks the `$2y$` prefix, `Hash::check` and an actual login. The "mismatch" test asserts the error on `password`, which is Laravel's standard behaviour for `confirmed`.

## Client validation config

Create and Edit configs are consistent. Create requires all four fields. Edit makes `password_confirmation` required only when `#password` is non-empty. The `submitHandler` guard only runs after validation passes, so invalid attempts are never blocked. `form.submit()` posts the native values. A `pageshow` handler re-enables the button after bfcache restore. The script fails open if the CDN library does not load, so server validation stays authoritative. The tests assert script presence and key config strings, not behaviour. That is the only possible check here, and the manual browser pass in issue 2 covers the rest.

## Email normalisation

Normalisation runs before validation. Case-variant duplicates are caught by `unique`. The tests cover mixed, upper, lower and padded input, invalid formats, case-variant duplicates, and Edit with its own email in another case. No data migration or record changes were made.

## Test coverage

The 24 new tests assert what they claim, including DOM structure via XPath, with each error inside its own `.dash-field` and `.is-invalid` on the input. Authorization (normal user and guest blocked), public-registration role injection, and exactly one owner after creating users are covered. Not tested: JS runtime behaviour, and the MySQL case-insensitive collation (sqlite is case-sensitive; the normalisation covers it).

</details>

<details>
<summary>File map</summary>

- app/Http/Controllers/Owner/UserManagementController.php: removed `lowercase`, explicit confirmation rules, activate wording
- resources/views/dashboard/users/create.blade.php, edit.blade.php: ids, server-error markers, jQuery Validation script
- resources/views/dashboard/users/index.blade.php: Reactivate to Activate
- tests/Feature/Owner/UserManagementTest.php: one test renamed
- tests/Feature/Owner/UserManagementValidationTest.php: new, 24 tests

Full diff: `git diff`.

</details>
