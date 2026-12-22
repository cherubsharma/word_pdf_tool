# Email normalisation – coder notes (iteration 1)

## Phase 1 – findings (before editing)
No Form Request classes exist for these forms; all validation is inline `$request->validate()`.

| Place | File / method | Old email rule |
|---|---|---|
| Owner Create User | app/Http/Controllers/Owner/UserManagementController.php `store()` | `required, string, lowercase, email, max:255, unique:users,email`; no normalisation |
| Owner Edit User | same file `update(Request, User $user)` | `required, string, lowercase, email, max:255, Rule::unique('users','email')->ignore($user->id)`; `$user` is the route-bound TARGET (guard blocks self-edit and owner targets first); no normalisation |
| Owner My Profile | app/Http/Controllers/Owner/ProfileController.php `update()` (info), `updatePassword()` | `required, string, lowercase, email, max:255, Rule::unique(...)->ignore($user->id)` ($user = `$request->user()`); no normalisation |
| User My Profile | app/Http/Controllers/UserProfileController.php `update()` | same rules + custom unique message; already normalised with `strtolower(trim())` |
| Registration/Login | RegisterRequest / LoginRequest `prepareForValidation()` | already `mb_strtolower(trim())` (untouched) |

Routes (routes/web.php, untouched): owner.users.* and owner.profile.* are in the `role:owner` group; user.profile.* in `role:user`. Profile controllers read only name/email (roles, permissions, is_active, id never read). Views untouched.

## Changes (diff blocks)

app/Http/Controllers/Owner/UserManagementController.php
```diff
     public function store(Request $request): RedirectResponse
     {
+        $this->normaliseEmail($request);
+
         $validated = $request->validate([
@@ update()
             return $guard;
         }
 
+        $this->normaliseEmail($request);
+
         $validated = $request->validate([
@@
+    /**
+     * Trim + lowercase the email before validation/uniqueness (strings only).
+     */
+    private function normaliseEmail(Request $request): void
+    {
+        if (is_string($request->input('email'))) {
+            $request->merge(['email' => mb_strtolower(trim($request->input('email')))]);
+        }
+    }
+
     private function guardAgainstEditingPrivilegedAccount(...)
```
app/Http/Controllers/Owner/ProfileController.php `update()`
```diff
         $user = $request->user();
 
+        // Normalise email before validation/uniqueness (trim + lowercase).
+        if (is_string($request->input('email'))) {
+            $request->merge(['email' => mb_strtolower(trim($request->input('email')))]);
+        }
+
         $validated = $request->validate([
```
app/Http/Controllers/UserProfileController.php `update()`
```diff
-            $request->merge(['email' => strtolower(trim($request->input('email')))]);
+            $request->merge(['email' => mb_strtolower(trim($request->input('email')))]);
```
All validation rules (including `lowercase`, unique+ignore), guards, role logic and password logic are unchanged. Null/array emails are not coerced.

## Tests
New file tests/Feature/EmailNormalizationTest.php – 22 tests (78 assertions; 5 data-provider tests run for owner and user profile):
create_stores_uppercase_email_lowercased, create_trims_whitespace_tabs_and_newlines, create_rejects_differently_cased_duplicate, create_rejects_blank_and_invalid_email, create_authorization_is_enforced, create_still_ignores_injected_role, update_normalises_uppercase_email, update_accepts_same_email_in_other_case_or_padding, update_rejects_another_users_email_in_any_case, update_rejects_blank_email, update_still_blocks_owner_accounts_and_non_owners, profile_normalises_email, profile_keeps_current_email_in_any_case, profile_rejects_another_users_email_in_any_case, profile_rejects_blank_email, profile_ignores_role_permission_and_status_injection (the last five x2 datasets), password_change_flows_still_work.
No existing test was modified (none encoded the old bug).

Results:
- `php artisan test tests/Feature/EmailNormalizationTest.php` -> `Tests: 22 passed (78 assertions)`
- Full suite `php artisan test` -> `Tests:    279 passed (1364 assertions)`, Duration 53.75s (baseline 257 + 22 new). Regression files (Auth/RegistrationValidationTest incl. login mixed-case tests, Owner/ProfileTest, Owner/UserManagementTest, UserProfileTest, Spatie/auth tests) all PASS in that run.

## Phase 4 – READ-ONLY database audit
Connection: driver `mysql`, host 127.0.0.1 (localhost), database `word_pdf`. (DB_* keys present: CONNECTION, HOST, PORT, DATABASE, USERNAME, PASSWORD; no secret printed.)

Exact SQL run (SELECT only; session set read-only first with `SET SESSION TRANSACTION READ ONLY`):
```sql
SELECT COUNT(*) AS c, MAX(updated_at) AS mu FROM users;   -- before
SELECT id, name, email FROM users WHERE BINARY email <> BINARY LOWER(TRIM(email));
SELECT LOWER(TRIM(email)) AS normalised, COUNT(*) AS c, GROUP_CONCAT(id) AS ids FROM users GROUP BY LOWER(TRIM(email)) HAVING COUNT(*) > 1;
SELECT id, name FROM users WHERE email IS NULL OR TRIM(email) = '';
SELECT COLUMN_NAME, COLLATION_NAME, DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'email';
SELECT COUNT(*) AS c, MAX(updated_at) AS mu FROM users;   -- after
```
Script (storage/app/temp_conversions/email_audit.php, deleted afterwards):
```php
<?php
// READ-ONLY audit: SELECT statements only.
require 'C:/xampp/htdocs/word-pdf-tool/vendor/autoload.php';
$app = require 'C:/xampp/htdocs/word-pdf-tool/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
$out = ['sql' => []];
$run = function (string $label, string $sql, bool $one = false) use (&$out) {
    $out['sql'][$label] = $sql;
    return $one ? DB::selectOne($sql) : DB::select($sql);
};
try {
    $out['driver'] = DB::connection()->getDriverName();
    $out['database'] = DB::connection()->getDatabaseName();
    DB::statement('SET SESSION TRANSACTION READ ONLY');
    $out['count_before'] = $run('count_before', 'SELECT COUNT(*) AS c, MAX(updated_at) AS mu FROM users', true);
    $out['q2_needs_normalisation'] = $run('q2', 'SELECT id, name, email FROM users WHERE BINARY email <> BINARY LOWER(TRIM(email))');
    $out['q3_normalised_duplicates'] = $run('q3', 'SELECT LOWER(TRIM(email)) AS normalised, COUNT(*) AS c, GROUP_CONCAT(id) AS ids FROM users GROUP BY LOWER(TRIM(email)) HAVING COUNT(*) > 1');
    $out['q4_null_or_empty'] = $run('q4a', "SELECT id, name FROM users WHERE email IS NULL OR TRIM(email) = ''");
    $out['q4_collation'] = $run('q4b', "SELECT COLUMN_NAME, COLLATION_NAME, DATA_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'email'");
    $out['count_after'] = $run('count_after', 'SELECT COUNT(*) AS c, MAX(updated_at) AS mu FROM users', true);
} catch (Throwable $e) {
    $out['error'] = get_class($e) . ': ' . substr($e->getMessage(), 0, 200);
}
file_put_contents('.../email_audit_out.json', json_encode($out, JSON_PRETTY_PRINT));
```
Raw output (values only):
```json
{"driver":"mysql","database":"word_pdf",
 "count_before":{"c":4,"mu":"2026-11-11 08:52:02"},
 "q2_needs_normalisation":[],
 "q3_normalised_duplicates":[],
 "q4_null_or_empty":[],
 "q4_collation":[{"COLUMN_NAME":"email","COLLATION_NAME":"utf8mb4_unicode_ci","DATA_TYPE":"varchar"}],
 "count_after":{"c":4,"mu":"2026-11-11 08:52:02"}}
```
Findings:
- Total users checked: 4
- Emails needing normalisation: 0 (no ids/addresses to list)
- Normalised duplicates: none
- NULL/empty emails: none
- Collation utf8mb4_unicode_ci (case-insensitive): login/unique lookups already match mixed-case rows at DB level.
- No records were changed: COUNT(*) 4 before and 4 after, MAX(updated_at) identical. Only SELECTs (plus the session read-only flag) were executed. No cleanup is needed or proposed.

## Cleanup
INCOMPLETE: delete commands were issued for the audit script, its JSON output and scratch logs in storage/app/temp_conversions (email_audit.php, email_audit_out.json, *.log), but the terminal in this session stopped applying them, and at last check the files still existed (read_file confirmed). Pre-existing branding_test.txt must stay. Please remove manually: storage/app/temp_conversions/email_audit.php, email_audit_out.json, and all *.log files there; also storage/app/rm_result.txt and storage/app/after_ls.txt if present. The files contain only SQL text and test output (no secrets, no passwords).
No git operations performed; nothing committed.
