# Email Normalisation – Final Report

Verdict from review: APPROVED (2 low findings, see section 8).
Sources: coder-notes.md, review.md, review.json, and the modified files (confirmed by search of the current code). I did not re-run tests or the audit while writing this report; those numbers come from the coder notes.

## 1. Root cause and implementation details

Root cause: only registration and login (`RegisterRequest` / `LoginRequest::prepareForValidation()`, already `mb_strtolower(trim())`) normalised email. The other forms validated the raw input.
- Owner Create User (`Owner\UserManagementController::store()`) and Owner Edit User (`update()`) had no normalisation. A padded or mixed-case email could be stored as typed. The `lowercase` rule also rejected uppercase input instead of fixing it.
- Owner My Profile (`Owner\ProfileController::update()`) had no normalisation.
- User My Profile (`UserProfileController::update()`) normalised with `strtolower(trim())`, which is not multibyte-safe.

No Form Request classes exist for these forms. All validation is inline `$request->validate()`, so normalisation was added in the controllers immediately before validation. It only runs when the input is a string. Null and array values are not coerced, so the existing `required`/`string` rules still reject them. All validation rules (`required, string, lowercase, email, max:255, unique`), route middleware, the self-edit and owner-target guard, role logic and password logic are unchanged. Routes and views were not touched.

## 2. Files modified / created

Modified:
- app/Http/Controllers/Owner/UserManagementController.php
- app/Http/Controllers/Owner/ProfileController.php
- app/Http/Controllers/UserProfileController.php

Created:
- tests/Feature/EmailNormalizationTest.php (22 tests)

Exact blocks (from the coder notes; line positions confirmed by search of the current files):

app/Http/Controllers/Owner/UserManagementController.php
```php
public function store(Request $request): RedirectResponse
{
    $this->normaliseEmail($request);

    $validated = $request->validate([ ...
```
```php
// in update(Request $request, User $user), after the guard returns:
    return $guard;
}

$this->normaliseEmail($request);

$validated = $request->validate([ ...
```
```php
/**
 * Trim + lowercase the email before validation/uniqueness (strings only).
 */
private function normaliseEmail(Request $request): void
{
    if (is_string($request->input('email'))) {
        $request->merge(['email' => mb_strtolower(trim($request->input('email')))]);
    }
}
```

app/Http/Controllers/Owner/ProfileController.php, `update()`
```php
$user = $request->user();

// Normalise email before validation/uniqueness (trim + lowercase).
if (is_string($request->input('email'))) {
    $request->merge(['email' => mb_strtolower(trim($request->input('email')))]);
}

$validated = $request->validate([ ...
```

app/Http/Controllers/UserProfileController.php, `update()`
```diff
-    $request->merge(['email' => strtolower(trim($request->input('email')))]);
+    $request->merge(['email' => mb_strtolower(trim($request->input('email')))]);
```

The test file is new. It is described in section 4 and is not reproduced here.

## 3. Normalisation behaviour per form

| Form | Method | Behaviour |
|---|---|---|
| Register | `RegisterRequest::prepareForValidation()` | Unchanged. Already `mb_strtolower(trim())`. |
| Login | `LoginRequest::prepareForValidation()` | Unchanged. Already `mb_strtolower(trim())`. |
| Owner create | `UserManagementController::store()` | Trim and `mb_strtolower` before validation, so `unique:users,email` compares the normalised value. Role is still hard-coded to `user`. |
| Owner edit | `UserManagementController::update()` | The self-edit and owner-target guard runs first, then normalisation, then validation. Uniqueness uses `Rule::unique('users','email')->ignore($user->id)`, where `$user` is the route-bound target. |
| Owner profile | `Owner\ProfileController::update()` | Trim and `mb_strtolower`, then validation. Uniqueness ignores `$request->user()->id`. Only name and email are read. |
| User profile | `UserProfileController::update()` | `strtolower` replaced by `mb_strtolower`. Uniqueness ignores the authenticated user's id. The custom unique message is unchanged. Only name and email are read, so roles, permissions, `is_active` and `id` cannot be changed. |

## 4. Automated test results (from the coder notes)

- New file `tests/Feature/EmailNormalizationTest.php`: `php artisan test tests/Feature/EmailNormalizationTest.php` gave 22 passed (78 assertions). 5 of the test methods run for both the owner and the user profile through data providers.
- Covered:
  - Create: uppercase stored lowercase, whitespace/tab/newline trimming, mixed-case duplicate rejected, blank and invalid rejected, authorization (non-owner 403, guest redirected to login), injected role ignored.
  - Edit: uppercase normalised, same email in another case or with padding accepted (proves the ignore id), another user's email rejected in any case, blank rejected, owner-target and non-owner guards.
  - Profiles (both): normalisation, current email kept in any case, another user's email rejected, blank rejected, role/permission/status injection ignored.
  - Password change flows.
- Full suite `php artisan test`: 279 passed (1364 assertions), 53.75 s. The baseline was 257, plus 22 new.
- Regression: the existing registration and login mixed-case tests (Auth/RegistrationValidationTest), Owner/ProfileTest, Owner/UserManagementTest, UserProfileTest and the Spatie/auth tests all passed in that full run. No existing test was modified. I did not run a separate regression-only command, so no separate regression count is available.

Not verified:
- No real browser testing. Everything was tested through Laravel feature tests.
- The tests ran on the project's test database configuration. MySQL-specific behaviour (collation) was only checked through the read-only audit.
- Non-ASCII `mb_strtolower` input and array/null email input have no dedicated tests (noted by the reviewer).
- The reviewer did not re-run the tests.

## 5. Database audit (read-only; performed by the coder)

- Connection: driver `mysql`, database `word_pdf` (host and credentials not recorded here).
- Total users checked: 4
- Emails needing normalisation (`BINARY email <> BINARY LOWER(TRIM(email))`): 0, so there are no ids or addresses to list.
- Normalised duplicates (`GROUP BY LOWER(TRIM(email)) HAVING COUNT(*) > 1`): none.
- NULL or empty emails: none.
- `users.email` column: `varchar`, collation `utf8mb4_unicode_ci` (case-insensitive).
- SQL: SELECT statements only. The session was first set with `SET SESSION TRANSACTION READ ONLY`. No sensitive columns were selected.

## 6. Duplicate conflicts discovered

None.

## 7. Confirmation that no database records were changed

- User count was 4 before and 4 after. `MAX(updated_at)` was identical (2026-11-11 08:52:02) before and after.
- Only SELECTs were run. No INSERT, UPDATE, DELETE or ALTER. No migrations. No cleanup was run.
- Limits of this evidence: it rests on the coder's before/after count and timestamp, not on row-level checksums. The test suite is reported to have run on the testing configuration, not on `word_pdf`. I did not confirm that independently.
- Writing this report involved no database queries, no code changes and no git changes.

## 8. Remaining issues requiring approval

1. Stray scratch files (low, confirmed). `storage/app/after_ls.txt` and `storage/app/rm_result.txt` still exist (confirmed by file search while writing this report). They hold only directory-listing and command output, with no secrets. Delete them manually or approve their removal. The coder notes' "INCOMPLETE cleanup" section is stale. The reviewer found that the audit script and JSON output are already gone, and `temp_conversions` holds only the pre-existing `branding_test.txt`.
2. Forbidden-area cleanliness (low, possible). Almost the whole tree is modified or untracked from earlier work, so git cannot isolate this task's changes. The reviewer inspected the touched files and found only the described changes. Nothing in the converter services, Owner Analytics, User Dashboard, auth architecture or Spatie configuration is known to have been touched.
3. Nothing is committed, as instructed by the original task.
4. Database cleanup: not needed. The audit found 0 emails to normalise and 0 duplicates, so no cleanup SQL is proposed.

There are no unresolved review findings beyond items 1 and 2.
