# User status confirmation (SweetAlert2)

- Status form found only in `dashboard/users/index.blade.php` (show.blade.php has none).
- Approach: one delegated block in `layouts/dashboard.blade.php`, after the existing SweetAlert2 tag and logout block (logout untouched).
- index: removed inline `onsubmit="return confirm(...)"` on the status form, added `data-status-action="deactivate|activate"` (from `$u->is_active`). Delete form untouched.
- Layout block: guarded by `window.__dlStatusConfirmBound`; single `document` `submit` listener filtered by `form[data-status-action]`; `Swal.isVisible()` guard; `result.isConfirmed` only; `form.submit()` sets `data-status-confirmed`/`data-submitting` and disables all status buttons; `pageshow` resets; falls back to `window.confirm` if Swal is undefined.
- Colours: deactivate confirm `#c0504d` (dashboard `.dash-btn.is-danger` red), activate confirm `#3478f6`, cancel `#6b7280`.
- Tests: new `tests/Feature/Owner/UserStatusConfirmationTest.php` (6). Updated `UserManagementValidationTest::test_index_shows_activate_and_deactivate_never_reactivate` (old `confirm('...this account?')` asserts replaced with `data-status-action` asserts). Full suite: 309 passed (303 + 6).
- Not verified: real browser (dialog rendering, Escape/outside click, button colour, mobile layout); JS checked by code read only.
