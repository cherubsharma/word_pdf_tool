# User delete confirmation (SweetAlert2)

## Where the delete form lives
Only `resources/views/dashboard/users/index.blade.php` (rows rendered inside `@unless ($isSelf)`). `show.blade.php` has no delete form. The form had an inline `onsubmit="return confirm('Delete this account permanently? This cannot be undone.');"`.

## Changes
- `resources/views/dashboard/users/index.blade.php`: replaced the inline `onsubmit` with a `data-delete-confirm` attribute. Method POST, `@csrf`, `@method('DELETE')`, route `owner.users.destroy`, and the button (`dash-btn is-danger`, label "Delete") are unchanged.
- `resources/views/layouts/dashboard.blade.php`: added one delegated `<script>` block, right after the activate/deactivate block. The logout and status blocks were not touched, and the Swal script tag still appears once.
  - It is bound once via `window.__dlDeleteConfirmBound`, with one document `submit` listener filtered by `closest('form[data-delete-confirm]')`.
  - Swal options: title `Delete User?`; text `Are you sure you want to delete this user? This action cannot be undone.`; icon `warning`; `showCancelButton: true`; `focusCancel: true`; `Yes, delete` and `Cancel`; confirm colour `#c0504d`, cancel colour `#6b7280`; `allowOutsideClick` and `allowEscapeKey` set to true; `customClass.popup: 'dl-swal'`.
  - The form is submitted only when `result.isConfirmed` is true. It then sets the `data-delete-confirmed` and `data-submitting` flags, disables every delete button on the page, sets the clicked button to "Deleting…" with `aria-busy="true"`, and calls the native `form.submit()` once.
  - If a dialog is already open, `Swal.isVisible()` makes the handler ignore the new event. If `window.Swal` is undefined it falls back to `window.confirm` with the same text. A `pageshow` handler resets the flags, buttons and label.
- `tests/Feature/Owner/UserDeleteConfirmationTest.php` (new): 7 tests covering the form markup, the dialog strings and handler source, the delete itself with the success flash and a 404 on a repeat DELETE, a GET of the index deleting nothing, the self/last-owner guards with no delete form on the self row, the 403 for a normal user and login redirect for a guest, and the status confirmation still being present.

No existing tests needed changes; none of them asserted the old inline confirm. Controllers, routes, CSS and JS files were not modified.

## Results
- New test file: 7 tests pass.
- Full suite (`php artisan test`): 316 passed (baseline was 309, plus 7 new), 0 failed.

## Not verified
No real-browser check was done (node and a browser were not available). The dialog rendering, Escape and outside-click dismissal, focus on Cancel, the loading label, and the mobile layout were checked by reading the code only.
