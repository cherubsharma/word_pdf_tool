# Login password visibility toggle – report

## Files modified
1. `resources/views/auth/login.blade.php`
   - Password `<input>` wrapped in `<div class="password-field">` (input attributes unchanged: class, id, name, type=password, autocomplete=current-password, required).
   - Added `<button class="password-toggle" type="button" data-pw-toggle="password" aria-label="Show password" aria-pressed="false" aria-controls="password">` with two inline SVGs (eye / eye-off, stroke=currentColor, aria-hidden, focusable=false; eye-off starts `hidden`). No `name` attribute.
   - Added `@section('scripts')` with a small vanilla JS IIFE: per-button listener, guarded by `data-pw-toggle-bound`; flips only `input.type`, updates aria-pressed, aria-label and icon visibility.
2. `public/js/auth.js` – `errorPlacement` in the shared `common` options: inserts the error after the closest `.password-field` wrapper if present, otherwise after the element (unchanged behaviour for register/other fields).
3. `public/css/auth.css` – appended block "Password visibility toggle (login page)": `.password-field` (position:relative), `.password-field .auth-input` (padding-right:46px), `.password-toggle` (absolute, right 5px, top 50% + translateY(-50%), 38x38 target, grey #8a94a8, blue #3478f6 on hover/focus-visible, focus-visible outline 2px #3478f6), `.password-toggle .pw-icon[hidden]`. No existing rules edited; classes only match the new login markup.
4. `tests/Feature/Auth/AuthenticationTest.php` – new test `test_login_screen_renders_accessible_password_toggle` (button type=button, aria-label, aria-pressed=false, input type=password/name/id, autocomplete, CSRF `_token`).

## Checks
- `php artisan test`: 224 passed (935 assertions) – baseline 223 + 1 new test. AuthenticationTest: 8/8 pass.
- JS verified by code read only (node not installed): default hidden; click -> type=text, aria-pressed=true, label "Hide password", eye-off shown; second click reverts; value never touched; guard prevents duplicate binding; only references `document`, the button and the input (no undefined refs). Script runs after the form markup (layout yields scripts at end of body).
- CSS read: no width/height changes to card or inputs; only padding-right added to the wrapped password input. Register/forgot pages don't use `.password-field`, so unaffected.

## Not verified
- No real-browser, mobile-device, or browser console check was performed.
