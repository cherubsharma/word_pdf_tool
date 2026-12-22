# Guest Restrictions: Verification (iteration 1)

Status: COMPLETE.

`review.json` did not exist at the start, so this is the first iteration.

Who ran what: the step's own PowerShell session broke partway through and stopped running commands. The orchestrator ran the remaining shell checks (sections 3 to 6) as background PHP helper processes in `C:\xampp\htdocs\word-pdf-tool` and reported the results. Those results are recorded below as reported. The step ran the per-file leak isolation (section 1) itself, and did the code reads and the app.js review with file tools.

## 1. Empty GUID dirs in storage/app/temp_conversions: root cause

### Per-file isolation (run by the step)
For every `tests/**/*Test.php`, the script ran `php artisan test <file>` and counted the entries in `storage/app/temp_conversions` before and after:

```
start 21
ConversionHistoryPageTest.php delta=0
ConversionHistoryTrackingTest.php delta=0
DocumentConversionTest.php delta=0
EmailNormalizationTest.php delta=0
ExampleTest.php delta=0
GuestRestrictionsTest.php delta=4
HomepageAccountMenuTest.php delta=0
LogoutConfirmationTest.php delta=0
PasswordToggleCoverageTest.php delta=0
QrTrackingTest.php delta=0
UserDashboardTest.php delta=0
UserProfileTest.php delta=0
AuthenticationTest.php delta=0
DashboardTest.php delta=0
OwnerSeederTest.php delta=0
RegistrationTest.php delta=0
RegistrationValidationTest.php delta=0
RouteAccessTest.php delta=0
AnalyticsTest.php delta=0
ApplicationBrandingTest.php delta=0
ApplicationSettingTest.php delta=0
ConversionSettingsEnforcementTest.php delta=0
ProfileTest.php delta=0
UserDeleteConfirmationTest.php delta=0
UserManagementTest.php delta=0
UserManagementValidationTest.php delta=0
UserStatusConfirmationTest.php delta=0
ExampleTest.php delta=0
end 25
```

`GuestRestrictionsTest.php` is the only file that leaks, and it leaks exactly 4 dirs per run. That matches the orchestrator's +4 per full run.

### Cause
- GuestRestrictionsTest calls the real `ImageToPdfService::convertToPdf` exactly 4 times:
  - `test_counter_matches_real_image_to_pdf_output`
  - the guest 10-image success test
  - the authenticated 12-image test, once for each of the 2 roles

  Every other converter call in the suite is mocked. The rejected 11-image request returns before the service is called.
- The uploads came from `UploadedFile::fake()->image()`. In `vendor/laravel/framework/src/Illuminate/Http/Testing/FileFactory.php` and `File.php`, the fake is backed by `tmpfile()` and keeps the handle open in `File::$tempFile`.
- After the move into `temp_conversions/<uuid>/`, the service's `finally { removeDir() }` runs `@unlink` and then `@rmdir`. On Windows, a file with an open handle is only marked for deletion, so `rmdir` fails silently. When the fake is released, the file disappears and leaves an empty dir behind.
- The feature's runtime code creates no files or dirs. A grep for `mkdir|tempnam|file_put_contents|fopen|tmpfile|storage_path` returned no matches in:
  - `app/Services/PdfPageCounter.php`
  - `app/Services/GuestPageLimitService.php`
  - `app/Http/Controllers/*.php`
  - `tests/Concerns/*.php`

  `checkPdfUpload` only reads the upload's own temp file. The Word guard counts the bytes that `convertToPdf` returns in memory, and the service cleans up its own dirs in `finally`.
- Conclusion: the leak is a test-fixture artifact of the new test file. It is not a production leak. Real uploads hold no extra handle. No production code and no converter service was changed.

### Fix, in `tests/Feature/GuestRestrictionsTest.php` only
- `images()` now writes real PNG files with GD (`tempnam` + `imagepng`) and wraps them in `new UploadedFile($path, name, 'image/png', null, true)`, so no handle stays open. A new `tearDown()` unlinks those files.
- Before/after `temp_conversions` listing assertions were added to these tests:
  - `test_counter_matches_real_image_to_pdf_output`
  - `test_guest_image_request_with_10_images_is_allowed_and_yields_10_pages` (successful guest request)
  - `test_guest_image_request_with_11_images_is_rejected` (rejected guest request)
  - `test_authenticated_image_to_pdf_is_not_limited_and_creates_history`

  The Word and PDF rejection tests already had these assertions.

## 2. Static checks (step, file tools)
- **Forbidden files:** none of the following references `guest|GuestPageLimit|PdfPageCounter|login_required`:
  - `DocumentConverterService.php`
  - `PdfToWordConverterService.php`
  - `ImageToPdfService.php`
  - `scripts/pdf_to_docx.py`
  - `bootstrap/app.php`
  - `config/**`
  - `SettingsService.php`

  The only matches in `ConversionHistoryService.php` are docblock comments from the earlier history feature, and that file's mtime predates this feature (section 5).
- **Rejection response:** `GuestPageLimitService::MESSAGE` is exactly `Your document contains more than 10 pages. Please log in to convert larger documents.`. The 422 response contains `success:false`, `message`, `errors.<field>`, `login_required:true` and `login_url` (`route('login')`), and no paths or exception text. Unverifiable counts (null) return the same 422 shape with `UNVERIFIED_MESSAGE` (fail closed, no 500).

## 3. Syntax: `php -l` (orchestrator)
No syntax errors in:
- `app/Services/PdfPageCounter.php`
- `app/Services/GuestPageLimitService.php`
- `app/Http/Controllers/DocumentConversionController.php`
- `app/Http/Controllers/PdfToWordController.php`
- `app/Http/Controllers/ImageToPdfController.php`
- `app/Http/Controllers/QrTrackingController.php`
- `routes/web.php`
- `tests/Feature/GuestRestrictionsTest.php`
- `tests/Concerns/BuildsPdfFixtures.php`

## 4. Tests (orchestrator)

| Command | Result | temp_conversions before / after |
|---|---|---|
| `php artisan test tests/Feature/GuestRestrictionsTest.php` (after the fixture fix) | 42 passed (191 assertions) | 25 / 25 (0 new) |
| `php artisan test` (full suite) | 366 passed (1834 assertions), 0 failures, 28.67s | 1 / 1 (only `branding_test.txt`) |

The pre-feature baseline was 324 passing. The earlier orchestrator full run gave 366 passed (1829 assertions). The extra 5 assertions are the new listing checks. QrTrackingTest, DocumentConversionTest, ConversionHistoryTrackingTest, HomepageAccountMenuTest, UserDashboardTest and ConversionSettingsEnforcementTest are all covered by the full-suite pass. The per-file runs in section 1 also executed each of them (there they were checked for temp-dir leaks, not for pass/fail).

The PowerShell exit code -1 and `PHP Warning: Module "gd" is already loaded` are cosmetic.

## 5. Forbidden files: LastWriteTime evidence (orchestrator)
The feature window starts after `.agents/tasks/guest-restrictions/app.js.before` was created. Its mtime is 2026-11-10 18:46:51, and Copy-Item keeps the source mtime, so that is the latest point at which the feature could have started. Every forbidden file was last written earlier:

| File | LastWriteTime |
|---|---|
| app/Services/DocumentConverterService.php | 2026-10-07 19:26:23 |
| app/Services/PdfToWordConverterService.php | 2026-10-20 18:55:57 |
| app/Services/ImageToPdfService.php | 2026-10-12 17:49:33 |
| scripts/pdf_to_docx.py | 2026-10-20 19:44:16 |
| bootstrap/app.php | 2026-10-29 17:56:48 |
| app/Services/SettingsService.php | 2026-11-04 17:46:17 |
| app/Services/ConversionHistoryService.php | 2026-11-02 17:22:05 |
| app/Models/ConversionHistory.php | 2026-11-02 17:21:39 |
| composer.json / composer.lock | 2026-10-27 17:05:09 / 17:01:06 |
| package.json | 2026-10-07 19:26:22 |

No `config/*.php` or `database/migrations/*.php` file has an mtime at or after the feature start. The diffs these files show against git HEAD come from earlier, uncommitted tasks, not from this feature.

## 6. public/js/app.js vs app.js.before
- **Orchestrator diff:** 969 lines became 1023. The diff tool counted 48 added and 3 removed. That count does not exactly match the 54-line net growth, probably because of how the tool grouped hunks; this does not change the conclusion. The 3 removed lines are exactly the old error-title assignments: two `errTitle = 'Validation Error';` and one `const errTitle = response.status === 422 ? 'Validation Error' : 'Conversion Failed';`.
- **Step review of the current file (read_file / grep):** every addition is guest/login UX:
  - Lines ~20-57: `isGuest` / `loginUrl` / `qrEntryUrl` read from `#tools` data attributes. `promptQrLogin()` shows a Swal with "Please log in to use the QR Code Generator." and sends the user to `/qr-generator`; if Swal is missing it redirects directly. `showLoginRequired(errorData)` shows a Swal only when `login_required === true`. It always uses the login URL from the DOM, never one from the response.
  - Tab click handler: an early return to `promptQrLogin()` when `data-requires-login="1"` is set. Otherwise the code is unchanged.
  - `openTabFromHash`: `if (wanted === 'qr-generator' && isGuest) window.location.replace(qrEntryUrl)`. `TAB_HASH_ALLOWLIST` itself is unchanged; it already contained `qr-generator`.
  - The 3 converter error paths (Word ~280, PDF ~481, Image ~777): the 422 title becomes `'Login Required'` when `login_required` is set, else `'Validation Error'` as before. Each path also calls `showLoginRequired(errorData);` once (3 total).
  - The QR track fetch now has `.then((r) => { if (r && r.status === 401) promptQrLogin(); })`. The request itself (URL, method, CSRF header, no payload) is unchanged.
- **Untouched:** upload handling, client validation, conversion request bodies, download handling, and the QR generation/rendering algorithm and resolution.

## 7. Cleanup (orchestrator)
- Removed 24 EMPTY GUID-named dirs from `storage/app/temp_conversions`. Only `branding_test.txt` remains, which matches `temp_baseline.txt`.
- Deleted the scratch files `storage/logs/_probe.ps1`, `_probe.txt`, `_probe2.ps1`, `_p2.txt`, `_p3.txt` and `_ls.txt`. `_t.txt` was already gone. The orchestrator's own helper files were deleted too.
- No git operations, no `.env`/DB access, no migrations or seeders were run against the dev DB.

## 8. Requirements check

| Requirement | Status |
|---|---|
| Guest 10-page limit per request, no lifetime counter; exact message plus `login_required` | Met. Tests: 10 pages allowed / 11 rejected for Word, PDF and Image; 3 guest conversions in a row allowed; client page fields ignored |
| Page count is never taken from the client | Met |
| Word pages are not estimated from file size | Met. Pages are counted from the real LibreOffice output via `PdfPageCounter` |
| Image page count follows the real service rules | Met. Checked that one image produces one page |
| Unknown page count fails closed with a safe 422, never a 500 | Met |
| Rejected requests leave no temp files and no history rows | Met |
| QR is login-only | Met. Backend: `qr.track` returns 401 JSON / 302 to login; `/qr-generator` redirects guests to login with status and intended URL. Frontend: locked tab, form not rendered, hash and click redirect to login |
| `owner` and `user` have full access to all four tools | Met. No guest limit for them; history and QR tracking still work |
| CSRF intact | Met. Routes are in the `web` group and `bootstrap/app.php` has no exceptions |
| No forbidden files changed, no new dependencies | Met |

## Known tradeoff (by design)
Oversized guest Word documents still use one LibreOffice run before they are rejected. The run is bounded by the existing upload size limit and the 120 s timeout. Pages are counted on the real output, and the result is never delivered.
