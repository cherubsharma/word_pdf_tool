# Password visibility toggle on every password field – report

## Inventory (grep of resources/views, app/, public/js, resources/js for type="password", Form::password, x-*password, password/current_password/password_confirmation)

| # | File | Input id / name | Page | Layout / CSS | Status |
|---|------|-----------------|------|--------------|--------|
| 1 | resources/views/auth/login.blade.php | password | Login | layouts.auth / auth.css | Already had toggle; now uses shared component + shared JS |
| 2 | resources/views/auth/register.blade.php | password | Register | layouts.auth / auth.css | Updated |
| 3 | resources/views/auth/register.blade.php | password_confirmation | Register | layouts.auth / auth.css | Updated |
| 4 | resources/views/dashboard/profile/user.blade.php | current_password | User My Profile | layouts.dashboard / dashboard.css | Updated |
| 5 | resources/views/dashboard/profile/user.blade.php | password | User My Profile | dashboard | Updated |
| 6 | resources/views/dashboard/profile/user.blade.php | password_confirmation | User My Profile | dashboard | Updated |
| 7 | resources/views/dashboard/profile/edit.blade.php | current_password | Owner My Profile | dashboard | Updated (replaced old text "Show/Hide" toggle) |
| 8 | resources/views/dashboard/profile/edit.blade.php | password | Owner My Profile | dashboard | Updated (replaced old text toggle) |
| 9 | resources/views/dashboard/profile/edit.blade.php | password_confirmation | Owner My Profile | dashboard | Updated (replaced old text toggle) |
| 10 | resources/views/dashboard/users/create.blade.php | password | User Management – Create | dashboard | Updated |
| 11 | resources/views/dashboard/users/create.blade.php | password_confirmation | User Management – Create | dashboard | Updated |
| 12 | resources/views/dashboard/users/edit.blade.php | password (optional) | User Management – Edit | dashboard | Updated |
| 13 | resources/views/dashboard/users/edit.blade.php | password_confirmation (optional) | User Management – Edit | dashboard | Updated |

Not applicable (checked, no password inputs): welcome.blade.php, dashboard/owner, dashboard/user, analytics/index, history/owner, history/user, settings/edit, users/index, users/show, layouts/*. No password inputs in public/js/app.js, public/js/auth.js (only validation rules), resources/js, app/View. No Blade components existed before this task.

Forgot / reset password: no such views and no such routes exist (routes/web.php only has `user.profile.password` and `owner.profile.password` PUT routes). Nothing was created.

## Files created
- `public/js/password-toggle.js` – the single shared handler. Binds every `[data-pw-toggle]` button; target input resolved by `aria-controls` / `data-pw-toggle` id, falling back to the input in the closest `.password-field`. Guarded by `data-pw-toggle-bound` (idempotent). On click it flips only `input.type`, `aria-pressed`, `aria-label` (Show/Hide password) and the eye/eye-off `hidden` state. Runs on DOMContentLoaded or immediately if the DOM is already parsed.
- `resources/views/components/password-toggle-button.blade.php` – anonymous component `<x-password-toggle-button for="id" />`, renders the exact login button markup (class, type=button, data-pw-toggle, aria-label="Show password", aria-pressed="false", aria-controls, same two SVGs, eye-off `hidden`, no name).
- `tests/Feature/PasswordToggleCoverageTest.php` – 6 data-provider cases (login 1, register 2, user profile 3, owner profile 3, users create 2, users edit 2). DOMDocument check for every `input[type=password]`: expected count, toggle count equals input count, id present and unique, no `value` attribute, parent has `password-field`, following sibling button with type=button, aria-label "Show password", aria-pressed "false", aria-controls == data-pw-toggle == input id, no name; `js/password-toggle.js` included exactly once; old `dash-password-toggle` gone.

## Files modified
- `resources/views/auth/login.blade.php` – inline button markup replaced with `<x-password-toggle-button for="password" />` (same rendered attributes); inline `@section('scripts')` IIFE removed (now in shared file).
- `resources/views/auth/register.blade.php` – password and password_confirmation inputs each wrapped in `<div class="password-field">` with their own toggle. `@error('password')` stays after the wrapper. Attributes, autocomplete=new-password, required unchanged; no old().
- `resources/views/layouts/auth.blade.php` – added `<script src="{{ asset('js/password-toggle.js') }}"></script>` before `@yield('scripts')`.
- `resources/views/layouts/dashboard.blade.php` – added the same script tag once, before the SweetAlert2 block.
- `resources/views/dashboard/profile/user.blade.php`, `dashboard/users/create.blade.php`, `dashboard/users/edit.blade.php` – each password input wrapped in `.password-field` + toggle; `@error` spans remain after the wrapper. No jQuery Validation on these pages.
- `resources/views/dashboard/profile/edit.blade.php` – `.dash-password-wrap` → `.password-field`, old text "Show" buttons → component; removed the page's own toggle loop from the inline script; `errorPlacement` now looks up `.password-field` (instead of `.dash-password-wrap`) so jQuery Validation errors go after the wrapper. Rules/messages unchanged.
- `public/css/dashboard.css` – appended block `/* Password visibility toggle (.password-field / .password-toggle) */`: `.password-field {position:relative}`, `.password-field .dash-input {padding-right:46px}`, `.password-toggle` (absolute, top 50%/translateY(-50%), right 5px, 38x38, transparent, grey #8a94a8), hover/focus-visible #3478f6 (dashboard primary, same as `.dash-input:focus`), focus-visible 2px outline, `.pw-icon[hidden]{display:none}`. No existing rules edited. The old `.dash-password-wrap` / `.dash-password-toggle` rules are now unused but left in place (append-only rule).
- `tests/Feature/UserDashboardTest.php` – the "no external script except SweetAlert2" assertion now also allows the local `js/password-toggle.js` tag (otherwise unchanged).

Unchanged: public/css/auth.css (existing rules already generic to `.password-field .auth-input`), public/js/auth.js (already wrapper-aware errorPlacement), controllers, routes, requests, models, config, app.js.

## Checks
- `php artisan test`: 236 passed (1146 assertions). Baseline 230 + 6 new data-provider cases. An intermediate run had 1 failure (UserDashboardTest external-script assertion), fixed as described above. Existing AuthenticationTest login-markup test, register mismatch/validation tests, UserProfileTest (password change, mismatched confirmation, "password values not rendered back"), Owner profile and UserManagement tests all pass.
- JS (node not installed, code read only): default type=password from markup; click → text, aria-pressed true, "Hide password", eye hidden / eye-off shown; second click reverts; value never read or written; each button bound to its own input via id, so register Password and Confirm toggle independently; `data-pw-toggle-bound` stops duplicate listeners if the file is included twice or init runs twice; only `document`, the button and the input are referenced. Script tag is at end of body in both layouts, so the buttons exist at load.
- CSS: padding-right applies only to inputs inside `.password-field`; no width/height changes to inputs or cards; error spans are outside the wrapper, so top:50% centers on the input in error states.

## Not verified
- No real-browser, mobile-device, or browser console check was done. Visual alignment in focus and error states was checked only by reading the CSS/markup.
