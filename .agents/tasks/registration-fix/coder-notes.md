# Registration / login validation fix — coder notes (iteration 1)

No review.json existed, so this is the first iteration. No git operations were made (no commits/worktree). `.env` and the dev MySQL DB were not touched; no migrations or seeders were run.

## 1. Root causes

Note on history: `register.blade.php`, `auth.js`, `RegisterRequest.php` etc. are **untracked** (`git show HEAD:<file>` → "exists on disk, but not in 'HEAD'"; only commit is `4615f13 Connecting git`). There's no history to show what the code looked like when the user saw the errors. Everything below comes from the code as it is on disk now.

### Issue 1 — "The email field must be lowercase."
- That text is Laravel's **default** `lowercase` rule message. On disk, `RegisterRequest` already had `prepareForValidation()` with `strtolower(trim())` before the `lowercase` rule. So on the **public register page** this message can now only appear for non-ASCII uppercase (e.g. `É`, `Ä`): byte-based `strtolower` leaves those alone, while the `lowercase` rule compares against `Str::lower()` (mb). Fixed by switching to `mb_strtolower` in both RegisterRequest and LoginRequest.
- **Finding outside the allowed scope (not changed):** `Owner\UserManagementController::store()` and `update()` (the owner "Create User"/"Edit User" forms) validate `'lowercase'` with **no normalisation at all**. Neither does `Owner\ProfileController` (grep for `strtolower|merge(` in app/ only matches UserProfileController, RegisterRequest and LoginRequest). The brief says these normalise; they don't. Typing `CherubSharma@Gmail.com` there produces exactly "The email field must be lowercase." This is the most likely source of the user's exact message if they were on the owner Create User page, or the public page before prepareForValidation was added. The restrictions forbid editing UserManagement/Owner profile logic, so I left them alone. Recommended follow-up: add `$request->merge(['email' => mb_strtolower(trim(...))])` before `validate()` in those three methods, the same way UserProfileController does it.

### Issue 2 — "The password field confirmation does not match."
- **NOT REPRODUCED. No code defect found on the public register form.** Evidence:
  - The user's exact string is Laravel 11+'s *default* `confirmed` message (`The :attribute field confirmation does not match.`). `RegisterRequest::messages()` overrides it to `The password confirmation does not match.`, so the public register form **cannot** produce the reported text. It does come from the forms that use the default message: `Owner\UserManagementController` store/update, `UserProfileController::updatePassword`, `Owner\ProfileController::updatePassword`, or a pre-override version of RegisterRequest.
  - Markup (checked by a DOMDocument test on the rendered page): exactly one `name="password"` (`id="password"`) and one `name="password_confirmation"` (`id="password_confirmation"`). Both are `type="password"`, have no `value` attribute (no `old()`), and `autocomplete="new-password"`. All ids on the page are unique. Each toggle `<button type="button">` sits in its own `.password-field` with `data-pw-toggle` and `aria-controls` pointing at **its own** input, and has no `name`. The only named controls in the form are `_token, email, name, password, password_confirmation`.
  - `password-toggle.js` only does `input.type = ...` plus aria/icon attributes. It never reads or writes `.value` (asserted by a test on the source).
  - `auth.js`: `equalTo: '#password'` matches the real id. No code trims, copies or clears password values. Before my change there was no submitHandler (native submit). The new submitHandler calls the native `form.submit()` and doesn't rewrite any fields.
  - Middleware: Laravel's TrimStrings excludes `password`/`password_confirmation` by default. ConvertEmptyStringsToNull affects both fields the same way. bootstrap/app.php was not modified. `Password::defaults()` is not overridden anywhere in app/Providers, so the minimum is 8.
  - A feature test posts identical passwords, including trailing/leading spaces, unicode and HTML-special characters. All pass `confirmed`.
- **Inferred candidates** (not verifiable server-side): (a) a browser/password manager autofilled the `password` field but not the confirmation (on an authenticated owner page, the browser may offer the owner's saved password); (b) a typo hidden by masking; (c) the message came from a different form (see above).
- Hardening added: the confirmation field now has its own server-side `required` rule and its own `@error('password_confirmation')` slot + red styling. The client `equalTo` check gives immediate feedback before submit. `confirmed` and `password_confirmation` are unchanged.

### Issue 3 — errors not shown together
- Server: there was no `bail` and no `$stopOnFirstFailure` (regression test added). All fields were already validated together. The real gaps were: (a) an empty confirm field produced no message under "Confirm password", because the error goes to `password` (`confirmed`) and there was no `@error('password_confirmation')` slot or rule; (b) the default English messages were inconsistent with the client ones.
- Client: jQuery Validation by default already validates all fields on submit. Added `focusInvalid: false` so focus doesn't jump around. Errors go after the `.password-field` wrapper (outside it, so the eye icon stays centred). A client message now **replaces** the server-rendered one for the same field (no doubled or overlapping text), and the server message is removed once the field becomes valid (`unhighlight`). Existing `.input-error` / `.auth-error` styling is reused.

### Issue 4 — role policy
Already correct. RegisterRequest exposes only name/email/password(/confirmation). `User::$fillable` = name, email, password. The role is assigned server-side. I changed it to the constant `PUBLIC_ROLE = 'user'`. Routes, middleware, Spatie and UserManagementController were not changed. Tests confirm owner-only routes return 403 for a freshly registered user and redirect guests to login.

## 2. Files modified / created

### app/Http/Requests/Auth/RegisterRequest.php
```php
use Illuminate\Validation\Rule;
...
'email'    => ['required', 'string', 'lowercase', 'email', 'max:255', Rule::unique('users', 'email')],
'password' => ['required', 'confirmed', Password::defaults()],
'password_confirmation' => ['required'],
...
messages(): 'name.required' => 'Please enter your full name.', 'email.required' => 'Please enter your email address.',
  'email.email' => 'Please enter a valid email address.', 'email.unique' => (unchanged), 'password.required' => 'Please choose a password.',
  'password.confirmed' => (unchanged), 'password_confirmation.required' => 'Please confirm your password.'
prepareForValidation(): strtolower(trim(..)) -> mb_strtolower(trim(..))
```
The `lowercase` rule is kept and now always passes.

### app/Http/Requests/Auth/LoginRequest.php
`prepareForValidation()`: `strtolower` → `mb_strtolower`. `throttleKey()` reads `$this->input('email')`, which is the merged, normalised value (and is also `Str::lower`'d), so `' THROTTLE@Example.com '` and `throttle@example.com` share one bucket. A test covers this.

### app/Http/Controllers/Auth/RegisteredUserController.php
```php
private const PUBLIC_ROLE = 'user';
try { $user = User::create([...]); }
catch (UniqueConstraintViolationException) {   // Laravel 11+ subclass of QueryException for SQLSTATE 23000 unique violations
    throw ValidationException::withMessages(['email' => 'An account with this email address already exists.']);
}
$user->assignRole(self::PUBLIC_ROLE);
...
return redirect()->route('user.dashboard')->with('status', 'Your account has been created. Welcome to DocuLite!');
```
Redirect change: it used to go to `route('home')`. HomeController issues a *second* redirect to `user.dashboard`, which would consume the one-request flash before the dashboard rendered. A new public registrant is always a plain user, so `user.dashboard` is the same final page. The user sees the same landing page, now with a message.

### resources/views/auth/register.blade.php
- email input: added `autocapitalize="none" spellcheck="false"`.
- every `@error` span: `<span class="auth-error" data-server-error>`.
- confirm input: `class="auth-input @error('password_confirmation') input-error @enderror"` + `@error('password_confirmation') <span class="auth-error" data-server-error>{{ $message }}</span> @enderror` below its `.password-field`.
- submit: `data-processing-text="Creating account…"`.

### resources/views/auth/login.blade.php
email input: added `autocapitalize="none" spellcheck="false"`. Nothing else.

### public/js/auth.js
- `unhighlight`: also removes `[data-server-error]` in the same `.auth-field` (only the register page has that attribute).
- `errorPlacement`: removes the field's `[data-server-error]` before inserting the client error (still after `.password-field` when present).
- `focusInvalid: false`.
- `submitHandler(form)`: if `data-submitting` is set, return (double-click guard); otherwise set it, disable the submit button, set `aria-busy`, swap in `data-processing-text`, then call native `form.submit()`. Native submit doesn't fire submit events again, and since the button is disabled *after* validation, the POST still goes out.
- `pageshow` (bfcache restore): re-enables the button and restores its text.
- email `blur`: trims and lowercases the email value (convenience only). Password fields are never touched.
- Rules unchanged: name required/maxlength 255; email required/email/maxlength 255; password required/minlength 8; password_confirmation required/equalTo '#password'.

### public/css/auth.css (appended rule only)
```css
.auth-submit:disabled { opacity: .7; cursor: progress; transform: none; }
```

### resources/views/dashboard/user.blade.php
At the top of `@section('content')`: `@if (session('status')) <div class="dash-flash is-success" role="status">…</div> @endif`. This reuses the existing `.dash-flash.is-success` class from the profile pages.

### tests
- NEW `tests/Feature/Auth/RegistrationValidationTest.php` (21 tests).
- `tests/Feature/Auth/RegistrationTest.php`: `assertRedirect(route('home'))` → `route('user.dashboard')`. This assertion encoded the double-redirect that dropped the success flash.

password-toggle.js and the toggle component were **not** changed (no defect found).

## 3. Validation rules

| Field | Server (authoritative) | Client (jQuery Validation) |
|---|---|---|
| name | required, string, max:255 | required, maxlength 255 |
| email | trimmed + mb-lowercased first; required, string, lowercase, email, max:255, unique:users,email; race → email error | required, email, maxlength 255; trim+lowercase on blur |
| password | required, confirmed, Password::defaults() (min 8) | required, minlength 8 |
| password_confirmation | required (new); match enforced via `password.confirmed` | required, equalTo '#password' |
| login email | trimmed + mb-lowercased; required, string, email | required, email |

Uniqueness and case: MySQL's default `utf8mb4_unicode_ci`/`general_ci` collation compares case-insensitively, but SQLite (tests) is case-sensitive. Lowercasing before the unique check gives the same result on both. The `catch (UniqueConstraintViolationException)` turns a concurrent duplicate insert into a normal email error instead of a 500. The race path itself was not exercised by a test.

## 4. Legacy mixed-case email analysis
User-creation paths:
- Registration: normalised (strtolower, now mb).
- OwnerSeeder: `strtolower(trim(self::OWNER_EMAIL))`, constant `doculite@document.com`.
- UserManagement store/update, Owner profile: no normalisation, but the `lowercase` rule *rejects* uppercase, so they cannot store it.
- UserProfileController: normalises.
- UserFactory: `safeEmail()` (lowercase).

So through the app, a mixed-case email can only exist if inserted via tinker/SQL. The one exception is non-ASCII uppercase stored by old byte-`strtolower` code, which the `lowercase` rule would have rejected anyway. On MySQL (ci collation), a lookup of the lowercase value still matches a mixed-case row, so nobody gets locked out on the dev DB. Locally, only SQLite would be affected. Suggested check, then fix (NOT run; needs approval):
```sql
SELECT id, email FROM users WHERE BINARY email <> LOWER(email);
-- if rows exist and no lowercase duplicates collide:
UPDATE users SET email = LOWER(TRIM(email)) WHERE BINARY email <> LOWER(TRIM(email));
```

## 5. Tests run
- `php artisan test tests/Feature/Auth` → `Tests: 60 passed (262 assertions)` (includes the 21 new tests).
- `php artisan test` (full) → `Tests: 257 passed (1286 assertions)` (baseline 236 + 21 new). Re-run after the final auth.js/login tweak: see section 7.
- Stray `Cache-Control: no-cache, private` line in the compact output comes from an existing test, not from these changes.

## 6. Not verified
- JS behaviour in a real browser (node and a browser aren't available). auth.js and password-toggle.js were checked by reading the code and by source-assertion tests only, including the double-submit guard, bfcache restore and error replacement.
- The user's actual mismatch (password manager / typo / other form) cannot be reproduced server-side.
- The duplicate-key race catch (no concurrent test).
- Responsive layout (visual check not possible). CSS changes are limited to one `:disabled` rule.

## 7. Final full-suite run
After the last edits (errorPlacement replaces the server message; login.blade.php no longer carries `data-server-error`, so login error behaviour is unchanged):
`php artisan test` → `Tests:    257 passed (1286 assertions)`, Duration 20.52s. No failures.
