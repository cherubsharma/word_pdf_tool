# Registration Fix: Final Report

**Reviewer verdict (review.json): APPROVED.** Four low-severity findings, none blocking. One is out of scope and open (see section 5).

Sources: `coder-notes.md`, `review.md`, `review.json`, and a read of the changed files on disk. Test counts below are the coder's recorded runs. My own re-run attempt in this step returned no readable output, so those counts are not independently re-confirmed here.

---

## 1. Root cause of each issue

### 1.1 Email must be lowercase
- "The email field must be lowercase." is Laravel's default message for the `lowercase` rule.
- On disk, `RegisterRequest` already trimmed and lowercased with byte-based `strtolower` before validation. On the public form the message could therefore only appear for non-ASCII uppercase (for example `É`). `strtolower` leaves those characters alone, but the `lowercase` rule compares against `Str::lower()`, which is multibyte-aware. Fixed by switching to `mb_strtolower` in `RegisterRequest` and `LoginRequest`.
- The most likely source of the user's exact message is a form outside this task's scope. `Owner\UserManagementController::store()` and `update()` validate `lowercase` with no normalisation, and so does `Owner\ProfileController`. Typing `CherubSharma@Gmail.com` there gives exactly this message. These were not changed (restricted area). They are still open (section 5).
- Git history is unavailable. The repo has a single commit and almost everything is untracked, so the code as the user first saw it cannot be diffed.

### 1.2 Password confirmation mismatch
- **NOT REPRODUCED. The root cause is INFERRED, not proven.** No code defect was found on the public register form.
- The reported text ("The password field confirmation does not match.") is Laravel's default `confirmed` message. `RegisterRequest::messages()` overrides it to "The password confirmation does not match.", so the current public form cannot produce the reported text. It can come from forms that use the default message:
  - `Owner\UserManagementController` store/update
  - `UserProfileController::updatePassword`
  - `Owner\ProfileController::updatePassword`
  - or a version of `RegisterRequest` from before the override.
- Evidence gathered (markup and source tests, plus code read):
  - One `name="password"` and one `name="password_confirmation"`, with unique ids, `type="password"`, no `value` (no `old()`), and `autocomplete="new-password"`.
  - Each toggle button has no `name`. Its `aria-controls` and `data-pw-toggle` point at its own input.
  - `password-toggle.js` only changes `input.type` and aria/icon attributes. It never reads or writes `.value`.
  - `auth.js` uses `equalTo: '#password'`, which matches the real id. Nothing trims, copies or clears password values.
  - Laravel's `TrimStrings` excludes password fields by default. `bootstrap/app.php` was not modified.
  - A feature test posts identical passwords containing leading/trailing spaces, unicode and HTML-special characters. All pass `confirmed`.
- Inferred candidates: a password manager autofilled only one field, a typo hidden by masking, or the message came from one of the other forms above.
- Hardening added: `password_confirmation` now has its own server `required` rule, its own error slot and red styling. `confirmed` and the field name are unchanged. Confirmation validation was not removed.

### 1.3 Errors not shown together
- Server: there was no `bail` or `stopOnFirstFailure`, so all fields were already validated together. The real gaps:
  - An empty confirmation field had no message under "Confirm password". The error went to `password` through `confirmed`, and there was no `password_confirmation` rule or `@error` slot.
  - The default English messages were inconsistent with the client messages.
- Client: jQuery Validation already validates all fields on submit. Added `focusInvalid: false`, placed errors after the `.password-field` wrapper so the eye icon stays centred, and made a client message replace the server-rendered one for the same field.

### 1.4 Registration access and role policy
- Already correct before this change. `RegisterRequest` exposes only name/email/password(/confirmation). `User::$fillable` is name, email and password. The role is assigned server-side.
- Hardened by making the role the constant `PUBLIC_ROLE = 'user'`. Routes, middleware, Spatie setup and `UserManagementController` were not changed. Registration stays public and owner-only management stays protected.

---

## 2. Files modified / created

### `app/Http/Requests/Auth/RegisterRequest.php` (rules, messages, prepareForValidation)
```php
use Illuminate\Validation\Rule;

'name'     => ['required', 'string', 'max:255'],
'email'    => ['required', 'string', 'lowercase', 'email', 'max:255', Rule::unique('users', 'email')],
'password' => ['required', 'confirmed', Password::defaults()],
'password_confirmation' => ['required'],

// messages()
'name.required' => 'Please enter your full name.',
'email.required' => 'Please enter your email address.',
'email.email' => 'Please enter a valid email address.',
'email.unique' => 'An account with this email address already exists.',
'password.required' => 'Please choose a password.',
'password.confirmed' => 'The password confirmation does not match.',
'password_confirmation.required' => 'Please confirm your password.',

// prepareForValidation()
if ($this->has('email') && is_string($this->input('email'))) {
    $this->merge(['email' => mb_strtolower(trim($this->input('email')))]);
}
```

### `app/Http/Requests/Auth/LoginRequest.php`
```php
protected function prepareForValidation(): void
{
    if ($this->has('email') && is_string($this->input('email'))) {
        $this->merge(['email' => mb_strtolower(trim($this->input('email')))]);
    }
}
```
`throttleKey()` reads `$this->input('email')`, which is the merged, normalised value. Padded or differently cased variants share one rate-limit bucket.

### `app/Http/Controllers/Auth/RegisteredUserController.php`
```php
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

private const PUBLIC_ROLE = 'user';

try {
    $user = User::create([
        'name'     => $validated['name'],
        'email'    => $validated['email'],
        'password' => Hash::make($validated['password']),
    ]);
} catch (UniqueConstraintViolationException) {
    throw ValidationException::withMessages([
        'email' => 'An account with this email address already exists.',
    ]);
}

$user->assignRole(self::PUBLIC_ROLE);
...
return redirect()
    ->route('user.dashboard')
    ->with('status', 'Your account has been created. Welcome to DocuLite!');
```
The redirect used to go to `route('home')`. `HomeController` then redirects a second time to `user.dashboard`, and that second hop would drop the one-request flash. A new registrant is always a plain user, so the final page is the same.

### `resources/views/auth/register.blade.php`
- Email input: added `autocapitalize="none" spellcheck="false"`.
- Every `@error` span is now `<span class="auth-error" data-server-error>`.
- Confirmation input: `class="auth-input @error('password_confirmation') input-error @enderror"`, plus `@error('password_confirmation') <span class="auth-error" data-server-error>{{ $message }}</span> @enderror` below its `.password-field`.
- Submit button: `data-processing-text="Creating account…"`.

### `resources/views/auth/login.blade.php`
Email input: added `autocapitalize="none" spellcheck="false"`. Nothing else.

### `public/js/auth.js` (shared `common` options)
```js
unhighlight: function (element) {
    $(element).removeClass('input-error');
    $(element).closest('.auth-field').find('[data-server-error]').remove();
},
focusInvalid: false,
submitHandler: function (form) {
    if (form.getAttribute('data-submitting') === '1') { return; }
    form.setAttribute('data-submitting', '1');
    var btn = form.querySelector('button[type="submit"]');
    if (btn) {
        btn.disabled = true;
        btn.setAttribute('aria-busy', 'true');
        var txt = btn.getAttribute('data-processing-text');
        if (txt) { btn.setAttribute('data-original-text', btn.textContent); btn.textContent = txt; }
    }
    form.submit();
},
errorPlacement: function (error, element) {
    error.addClass('auth-error');
    element.closest('.auth-field').find('[data-server-error]').remove();
    var wrap = element.closest('.password-field');
    error.insertAfter(wrap.length ? wrap : element);
}
```
Also added:
- An email `blur` handler that trims and lowercases the value. It is a convenience only and never touches password fields.
- A `pageshow` handler that restores the button after a bfcache restore.

The register rules are unchanged except that `password_confirmation` messages now exist: `required` and `equalTo '#password'`.

### `public/css/auth.css` (appended)
```css
.auth-submit:disabled { opacity: .7; cursor: progress; transform: none; }
```
The file shows this as a multi-line rule at line 180.

### `resources/views/dashboard/user.blade.php` (top of `@section('content')`)
```blade
@if (session('status'))
    <div class="dash-flash is-success" role="status">{{ session('status') }}</div>
@endif
```

### Tests
- NEW `tests/Feature/Auth/RegistrationValidationTest.php` (21 tests).
- CHANGED `tests/Feature/Auth/RegistrationTest.php` (see section 4).

Not changed: `password-toggle.js`, the toggle component, routes, middleware, converters, analytics, dashboards and conversion history.

---

## 3. Validation behaviour implemented

| Field | Server (authoritative) | Client (jQuery Validation) |
|---|---|---|
| Full name | required, string, max:255. Message: "Please enter your full name." | required, maxlength 255 |
| Email | trimmed and `mb_strtolower`'d first. required, string, lowercase, email, max:255, unique:users,email. A concurrent duplicate insert becomes an email field error. | required, email, maxlength 255. Trim and lowercase on blur. |
| Password | required, confirmed, `Password::defaults()` (min 8; not overridden in AppServiceProvider per the notes) | required, minlength 8 |
| Confirm password | required (new). The match is enforced by `password.confirmed`. | required, equalTo `#password` |
| Login email | trimmed and `mb_strtolower`'d. required, string, email. | required, email |
| Login password | required, string | required |

Behaviour:
- All fields are validated in one submission, with no `bail`. Each invalid input gets `input-error` and its own message directly under the field (after the `.password-field` wrapper for password fields).
- The error styling and message clear when the field becomes valid. A client message replaces any server-rendered message for the same field, so messages do not stack.
- The submit button is disabled and relabelled after validation passes, and the form submits natively. A second click is ignored. The eye-icon toggles are unchanged.
- Role is always `user` and is never read from input.
- Uniqueness is checked on the lowercased value, so it is case-insensitive on every database driver.

---

## 4. Tests executed (counts as recorded in coder-notes.md)

| Scope | Command | Result |
|---|---|---|
| New | `tests/Feature/Auth/RegistrationValidationTest.php` | 21 new tests, all included in the passing runs below |
| Relevant regression | `php artisan test tests/Feature/Auth` | 60 passed (262 assertions) |
| Full suite | `php artisan test` | 257 passed (1286 assertions), 20.52 s, 0 failures. This is the baseline 236 + 21 new, and it was re-run after the last `auth.js` and `login.blade.php` edits. |

The new tests cover:
- Role injection: `role`, `roles`, `permissions`, `is_active`, `id` and `email_verified_at`. They assert exactly one owner exists afterwards.
- Owner-only routes return 403 for a registered user and redirect guests.
- Markup of the confirmation field and its toggles.
- The empty-form test checks that each message sits in its own `.auth-field`.
- Throttle-key normalisation.
- The success flash on a followed redirect.
- A reflection test that `stopOnFirstFailure` is off.

**Existing test changed:** `tests/Feature/Auth/RegistrationTest.php`. `assertRedirect(route('home'))` became `assertRedirect(route('user.dashboard'))`. The old assertion encoded the double redirect that lost the success flash. The review found this is not a security behaviour, so the change is legitimate.

Several tests are source-string assertions, so they check files rather than running JavaScript (section 6).

---

## 5. Reviewer findings and how they were fixed

Verdict: **APPROVED** (all four findings low severity).

| # | Finding | Status |
|---|---|---|
| 1 | The password mismatch root cause is inferred, not reproduced. | Stated honestly in the notes. Form-level causes were ruled out by markup tests. Hardening added. No further code action. **Open: monitor user reports.** |
| 2 | Owner Create/Edit User and the owner/user password forms still lack email normalisation and emit the default "must be lowercase" message (confirmed, out of scope). | **UNRESOLVED by design.** These files were restricted. The suggested follow-up is to add `$request->merge(['email' => mb_strtolower(trim(...))])` before `validate()` in those methods, as `UserProfileController` already does. It needs separate authorisation. |
| 3 | Client JS behaviour (double-submit guard, bfcache restore, error replacement) was only source-asserted. | **Not fixable without a browser.** A manual browser check is needed before release. |
| 4 | The duplicate-key race catch is untested. Legacy mixed-case emails could lock out login only on case-sensitive databases. | The race catch is implemented but untested. The legacy check is pending approval (section 6). |

Beyond the findings, the reviewer also noted that forbidden-area edits cannot be diffed because almost the whole tree is untracked. The notes state that those files were not touched, and the auth files read here are consistent with that. CDN scripts without SRI are pre-existing.

---

## 6. Not verified

- **No real browser.** Layout, responsiveness, the overlap of messages, the eye-toggle behaviour at runtime, the double-submit guard and the bfcache restore were not exercised in a browser.
- **jQuery Validation runtime behaviour** was verified by code read and source-string tests only. Node is not installed, so no JS ran.
- **MySQL collation behaviour** was not exercised. Tests run on SQLite, which is case-sensitive. The reasoning that MySQL's `*_ci` collation matches case-insensitively is analysis, not a test. Lowercasing before the unique check gives the same result on both.
- **Legacy mixed-case email rows in the live DB were not checked.** The `.env` and dev DB were not touched, and no migrations or seeders were run. Through the app, mixed-case emails could only arrive by tinker or SQL. On MySQL a lowercase lookup still matches them. On a case-sensitive DB such users could not log in.
- The duplicate-key race path has no concurrent test.
- The user's actual mismatch (password manager, typo or another form) could not be reproduced server-side.

### Suggested data fix (for user approval, NOT executed)
```sql
-- 1) Inspect: rows whose stored email is not already lowercase and trimmed
SELECT id, email FROM users WHERE BINARY email <> LOWER(email);

-- 2) Only if rows exist AND no lowercase duplicates would collide:
UPDATE users SET email = LOWER(TRIM(email)) WHERE BINARY email <> LOWER(TRIM(email));
```
Back up the `users` table first. Check for collisions before running the `UPDATE`, because the unique index would reject a collision.
