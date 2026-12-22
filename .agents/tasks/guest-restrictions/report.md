# DocuLite guest restrictions: final report

## Outcome
- Guests are limited to 10 pages per conversion request on Word to PDF, PDF to Word and Image to PDF. There is no lifetime or per-guest counter.
- The QR Code Generator is login-only on the backend and the frontend.
- `owner` and `user` accounts skip every guest check.
- `review.json` verdict: **APPROVED**, with 1 medium (possible), 2 low and 1 info finding. None were fixed in code; they are listed under "Reviewer findings".
- Evidence for tests and timestamps comes from `verification.md` (run by the orchestrator, with the step's own isolation run). In this reporting step I tried to re-run the suite and re-read file times, but the shell returned no output and no files were written, so **those numbers were not re-confirmed here**. I read the changed files directly with file tools instead.
- Git state: most of the repository is uncommitted, including earlier tasks. `git diff` therefore mixes earlier work with this feature. This step made no code changes and no commits.

## 1. Changed files

### Created
| File | Purpose |
|---|---|
| `app/Services/PdfPageCounter.php` (439 lines) | Pure-PHP page counter. Returns `?int`; `null` means "cannot verify". |
| `app/Services/GuestPageLimitService.php` | Guest policy, constants, and the 422 JSON response. |
| `tests/Concerns/BuildsPdfFixtures.php` (147 lines) | Hand-built PDF fixtures: classic, object stream plus xref stream, incremental update, nested tree, lying `/Count`, encrypted. |
| `tests/Feature/GuestRestrictionsTest.php` (496 lines) | New tests (section 5). |

### Modified
**`app/Services/GuestPageLimitService.php`** (key parts)
```php
public const MAX_GUEST_PAGES = 10;
public const MESSAGE = 'Your document contains more than 10 pages. Please log in to convert larger documents.';
public const UNVERIFIED_MESSAGE = 'We could not verify the page count of this document. Please check the file or log in to continue.';
public function isGuest(): bool { return ! Auth::check(); }
// reject(): 422 {success:false, message, errors:{<field>:[message]}, login_required:true, login_url: route('login')}
```

**`app/Http/Controllers/DocumentConversionController.php`**: added `use App\Services\GuestPageLimitService;`, constructor arg `protected GuestPageLimitService $guestLimit`, and, right after `convertToPdf` and before `markCompleted`:
```php
// Guests: count pages of the produced PDF; never deliver oversized output.
if ($this->guestLimit->isGuest()
    && ($rejection = $this->guestLimit->checkPdfBytes($conversion['content'])) !== null) {
    unset($conversion);
    return $rejection;
```
**`app/Http/Controllers/PdfToWordController.php`**: same `use` and constructor arg; after the extension check, before the availability check and history call:
```php
// Guests: enforce the page limit before any conversion work happens.
if ($this->guestLimit->isGuest()
    && ($rejection = $this->guestLimit->checkPdfUpload($uploadedFile)) !== null) {
    return $rejection;
}
```
**`app/Http/Controllers/ImageToPdfController.php`**: same `use` and constructor arg; after the existing validation and `getimagesize` loop, before `startForAuthUser`:
```php
// ── Guest page limit (one image = one PDF page) ──
if ($this->guestLimit->isGuest()
    && ($rejection = $this->guestLimit->checkImageCount(count($files))) !== null) {
    return $rejection;
}
```
**`routes/web.php`**: `use Illuminate\Support\Facades\Auth;` and
```php
Route::get('/qr-generator', function () {
    if (Auth::check()) {
        return redirect(url('/') . '#qr-generator');
    }
    return redirect()->guest(route('login'))
        ->with('status', 'Please log in to access the QR Code Generator.');
})->name('qr.generator');
```
(`/qr/track` was already inside `['auth','active']` with `throttle:30,1` and was not changed.)

**`resources/views/welcome.blade.php`**
- `<section class="hero" id="tools" data-is-guest="{{ auth()->check() ? '0' : '1' }}" data-login-url="{{ route('login') }}" data-qr-entry-url="{{ url('/qr-generator') }}">`
- Tab: `@guest` renders `<button class="tool-tab tool-tab--locked" id="tab-qr-generator" aria-disabled="true" data-tab="qr-generator" data-requires-login="1" title="Log in to use the QR Code Generator">` plus a lock SVG. `@else` renders the original button unchanged.
- Panel: `@guest` renders only `<div class="qr-login-required"><p>Please log in to use the QR Code Generator.</p><a class="convert-button" href="{{ url('/qr-generator') }}">Log in</a></div>`. `@else` renders the original generator markup. The generator form ids (`qr-text`, `qr-generate-button`, ...) are not in the guest HTML.

**`public/css/app.css`** (additive): `.tool-tab--locked {opacity:.75; cursor:pointer}`, `.tool-tab .tab-lock` (13px), `.qr-login-required` (centered flex notice), `.qr-login-required .convert-button`.

**`public/js/app.js`** (969 to 1023 lines; backup at `app.js.before`)
- Lines 21-23: `isGuest`, `loginUrl`, `qrEntryUrl` read from `#tools` data attributes.
- `promptQrLogin()` (line 27): Swal "Please log in to use the QR Code Generator." with a Log in button that goes to `qrEntryUrl`; direct redirect if Swal is missing.
- `showLoginRequired(errorData)` (line 45): acts only when `login_required === true`; Swal button goes to the DOM `loginUrl`, never a URL from the response.
- Tab click (line 67): `data-requires-login="1"` calls `promptQrLogin()` and returns.
- `openTabFromHash` (line 90): `if (wanted === 'qr-generator' && isGuest) window.location.replace(qrEntryUrl)`.
- Converter error paths (lines 280, 481, 777): title is `'Login Required'` when `login_required` is set, otherwise the old `'Validation Error'`; each calls `showLoginRequired(errorData)`.
- QR track fetch (line 969): `.then((r) => { if (r && r.status === 401) promptQrLogin(); })`. URL, method and CSRF header are unchanged.
- Not touched: QR generation and resolution code, upload handling, request bodies, downloads, `TAB_HASH_ALLOWLIST`.

**Existing tests** (see section 5): `tests/Feature/DocumentConversionTest.php`, `tests/Feature/ConversionHistoryTrackingTest.php`, `tests/Feature/Owner/ConversionSettingsEnforcementTest.php`.

## 2. Access rules implemented
| Tool | Guest | Authenticated (`owner`, `user`) |
|---|---|---|
| Word to PDF | 10 pages max per request, counted on the converted PDF | No guest check |
| PDF to Word | 10 pages max per request, counted on the upload before conversion | No guest check |
| Image to PDF | 10 images max (one image = one page) | Existing `min(image_to_pdf_max_count, 20)` |
| QR Generator | Login required | Full access; history and tracking as before |

- Guest means `! Auth::check()` on the default web guard. The check runs at request time, so a manual POST gets the same result as the UI.
- Rejected guest requests return 422 with the exact required message, `login_required: true` and `login_url`. They contain no paths or exception text.
- A count that cannot be verified (corrupt, encrypted, unsupported) returns the same 422 shape with `UNVERIFIED_MESSAGE`. It fails closed and does not return a 500.
- Page counts sent by the browser (`pages`, `page_count`, `total_pages`) are never read; tests submit them and still see the rejection.
- Existing validation (MIME, extension, size, `getimagesize`) is unchanged and runs first. Guests get no history rows because `startForAuthUser` is already a no-op for them.

## 3. Page-count method per format
**PDF to Word.** `PdfPageCounter` runs on the uploaded bytes before the availability check and any conversion. It scans `N G obj` definitions (the highest file position wins, which matches incremental updates), reads object streams (Flate, no predictor) and xref-stream dictionaries, then walks Catalog, Pages and Kids with an explicit stack. It rejects cycles and shared nodes and applies depth and node caps. The result is `max(leaf count, declared /Count)`, so a lying `/Count` cannot lower it. Encrypted files, unsupported filters, input over 64 MB and any thrown error give `null`. No PHP PDF library exists in `vendor/`, no dependency may be added, and a Python helper would not be guaranteed in production, which is why a pure-PHP counter was chosen.
- Limitation (reviewer, medium, possible): the counter follows textual position and does not follow the xref table or `/Prev` chains. A crafted PDF could show the counter a smaller tree than the converter reads.

**Image to PDF.** `count($files)`, taken from the server-parsed upload array after validation. `ImageToPdfService::buildPdf` emits exactly one page object per image for both `a4` and `fit`. Only JPEG and PNG pass validation, so there are no multi-frame images. One test compares the counter with real service output.

**Word to PDF.** The page count of a `.docx` or `.doc` is only known after layout, so the controller converts first and counts the output PDF. Rejected options:
- File size: forbidden by the brief.
- `docProps/app.xml <Pages>`: user-editable and stale, so it is unreliable in both directions.
- Parsing the DOCX in PHP: cannot compute layout pages.

Tradeoff and resource use:
- An oversized guest Word upload still costs one full LibreOffice run before it is rejected.
- The run is bounded by the existing upload size limit and the converter's 120 s timeout.
- The output bytes stay in memory and are dropped before the 422. Nothing is delivered, stored or logged.
- `DocumentConverterService` removes its own temp dirs in `finally`, and the controller creates no files.
- No throttle on guest convert routes was added. That would be a sensible follow-up but was out of scope.
- If LibreOffice is not installed, the existing 503 comes first.
- The converter service was not modified.

## 4. QR protections by level
- **Route middleware:** `POST /qr/track` sits in `['auth','active']` with `throttle:30,1`. This predates the feature and is unchanged. No other QR endpoint exists. QR generation itself is client-side.
- **401 JSON vs redirect:** Laravel's default handling gives a 401 JSON response to requests sending `Accept: application/json` (the app.js track call does) and a 302 to `route('login')` for HTML. `bootstrap/app.php` has no custom handling.
- **`/qr-generator` route:** it sits outside the auth group so it can serve both audiences. Guests get `redirect()->guest(route('login'))` with the status "Please log in to access the QR Code Generator." and the stored intended URL `/qr-generator`. After login `redirect()->intended()` returns them to `/qr-generator`, then to `/#qr-generator`. Authenticated users go straight to `/#qr-generator`. The login controller is unchanged.
- **Frontend lock:** the tab is locked (`tool-tab--locked`, `aria-disabled`, `data-requires-login`), and a click shows the Swal and does not activate the panel. The guest panel contains no generator form.
- **Hash and JS handling:** `openTabFromHash` (page load and `hashchange`) sends guests to `qrEntryUrl` for `#qr-generator`. A 401 from the track call also calls `promptQrLogin()`.
- No guest QR history rows are created, and the history schema is untouched.

## 5. Tests
Counts are from `verification.md` and a read of the test file. I did not re-run them in this step.
- **New:** `tests/Feature/GuestRestrictionsTest.php` has 35 test methods. Seven of them (`#[DataProvider('roles')]`: `owner`, `user`) run twice, so the file reports **42 tests, 191 assertions**, all passing after the fixture fix. Coverage:
  - Counter: classic, object stream plus xref stream, incremental update, nested trees, lying `/Count`, unreadable input, and a match against real `ImageToPdfService` output.
  - Guest Word: 10 allowed, 11 rejected (no history row, temp dir listing unchanged, no `%PDF` in the body), unverifiable output, ignored client fields, three consecutive conversions, invalid uploads.
  - Guest PDF: 10 allowed, 11 rejected with `convertToDocx` never called, corrupt and encrypted files, object-stream PDF over the limit, ignored client fields, invalid uploads.
  - Guest Image: 10 allowed, 11 rejected, ignored client fields, invalid files.
  - Authenticated, for both roles: Word, PDF and Image above 10 pages succeed and create history rows. PDF to Word skips page inspection even for an unparsable PDF.
  - QR: guest `/qr-generator` redirect with status and intended URL, authenticated redirect, guest `qr.track` (401 JSON, 302 HTML, no row), authenticated `qr.track` creates a completed row, locked guest markup, full authenticated markup, and app.js source assertions.
  - CSRF (structural only): the three converter routes keep the `web` group and `bootstrap/app.php` has no CSRF exceptions. Laravel disables CSRF under test, so runtime rejection is not exercised.
- **Updated existing tests, and why:**
  - `DocumentConversionTest`: the two guest success tests now return `makePdf(1)` instead of the string `'%PDF-1.4 mock ...'`, because the guest check needs parseable PDF output. Added `use BuildsPdfFixtures`, and the body-equality assertion compares against the fixture bytes. Diff: 9 insertions, 5 deletions (this file's diff is feature-only).
  - `ConversionHistoryTrackingTest`: same mock-output change for the guest Word success test. It uses `BuildsPdfFixtures`.
  - `Owner/ConversionSettingsEnforcementTest`: the tests now run as an authenticated user, because they exercise owner-configured limits and a guest would now hit the 10-page policy (the 20-image case would be rejected).
  - The last two files are untracked, so no git diff exists to show these edits.
- **Full suite:** 366 passed (1834 assertions), 0 failures, 28.67 s, versus a baseline of 324 passing. The new file adds 42, which matches 324 + 42 = 366. `HomepageAccountMenuTest`, `QrTrackingTest`, `UserDashboardTest` and the rest passed unmodified. The PHP warning `Module "gd" is already loaded` and the PowerShell exit code -1 are cosmetic.
- **Not exercised:** real LibreOffice or Word conversion, a real browser, Node/JS execution (not installed; app.js is checked only by string assertions and a read-through), and MySQL (tests use sqlite `:memory:`).

## 6. No migrations, no converter algorithm changes
- This feature added no migration and changed no schema or config. `database/migrations/*`, `config/permission.php` and `RolePermissionSeeder` show as untracked or modified in git only because of earlier tasks.
- Timestamp evidence from `verification.md` (feature window starts no earlier than the `app.js.before` mtime, 2026-11-10 18:46:51):

| File | LastWriteTime |
|---|---|
| `app/Services/DocumentConverterService.php` | 2026-10-07 19:26:23 |
| `app/Services/PdfToWordConverterService.php` | 2026-10-20 18:55:57 |
| `app/Services/ImageToPdfService.php` | 2026-10-12 17:49:33 |
| `scripts/pdf_to_docx.py` | 2026-10-20 19:44:16 |
| `bootstrap/app.php` | 2026-10-29 17:56:48 |
| `app/Services/SettingsService.php` | 2026-11-04 17:46:17 |
| `app/Services/ConversionHistoryService.php` | 2026-11-02 17:22:05 |
| `composer.json` / `composer.lock` | 2026-10-27 17:05:09 / 17:01:06 |

- No `config/*.php` or `database/migrations/*.php` file has an mtime at or after the feature start.
- A static grep for `guest|GuestPageLimit|PdfPageCounter|login_required` found nothing in the three converter services, `pdf_to_docx.py`, `bootstrap/app.php`, `config/**` or `SettingsService.php`. The only matches in `ConversionHistoryService.php` are docblock comments from an earlier feature.
- git cannot serve as diff evidence for these files, because the whole tree is uncommitted. The mtimes and the grep are the evidence.
- No dependency was added (`composer.json` untouched by this feature).

## 7. `temp_conversions` empty-directory finding
- **Symptom:** empty GUID directories accumulated in `storage/app/temp_conversions` after test runs (+4 per full run).
- **Isolation:** each test file was run alone with the directory counted before and after. Only `GuestRestrictionsTest.php` leaked (delta 4); all other files had delta 0.
- **Cause:** 4 tests call the real `ImageToPdfService`. `UploadedFile::fake()->image()` holds a `tmpfile()` handle open. On Windows the service's `finally { removeDir() }` can unlink the file but `rmdir` then fails silently while the handle is open, leaving an empty directory.
- **Conclusion:** a test-fixture artifact. Production code creates no files or directories, and real uploads do not hold an extra handle. No service was changed.
- **Resolution:** in the test file only, `images()` now writes real PNGs with GD and wraps them in `UploadedFile(..., test: true)`, and `tearDown()` unlinks them. Four tests now assert the directory listing is unchanged. After the fix the guest file ran 25 before and 25 after, and the full suite ran 1 before and 1 after (`branding_test.txt` only). The orchestrator removed the 24 leftover empty directories and scratch files.
- A later attempt in this step to re-run the suite and list the directory returned no output, so the current directory state was not re-checked. My earlier listing in this step showed 1 entry.

## 8. Reviewer findings and fixes
`review.json` verdict: **APPROVED**. No finding was fixed in code. Each is accepted or documented.
1. **Counter vs converter parser differential** (medium, possible). Not fixed. The reviewer judged it non-blocking because the converter's own limits still apply. Suggested hardening: treat PDFs with more than one `%%EOF` or a `/Prev` entry as unverifiable for guests, or cross-check with the xref table.
2. **False rejection of LibreOffice output** (low, possible). `decodeFlate` throws on `/DecodeParms`, so predictor-compressed object streams make `count()` return `null` and a legitimate guest Word upload would get the "could not verify" 422. Not fixed. Needs one check with real LibreOffice output on the deployment version.
3. **Word tests use mocked converter output** (low, confirmed). It is the source of finding 2. It was accepted under the no-external-services rule.
4. **Oversized guest Word documents cost one LibreOffice run** (info, confirmed). This is the documented tradeoff.

Before review, the verification step found and fixed the `temp_conversions` leak (section 7). The review also notes that the 500 paths returning `'Conversion failed: ' . $e->getMessage()` predate this feature and are unreachable from the new guest rejections.

## 9. Limitations
- Word guest limit depends on LibreOffice being installed and on its page count being the authority. The counter cannot check Word's own pagination.
- After an oversized converter rejection, the "Log in" button goes to the plain login URL. An AJAX POST cannot be restored, so the user lands on their dashboard after login rather than back in the tool. Only the QR path preserves the destination. Authentication code was not changed.
- Counter hardening gaps in section 8 (findings 1 and 2).
- No rate limit on guest conversions (none requested).
- Runtime CSRF rejection is not covered by tests.
- The brief's text was truncated at section 8 in my input, so I verified against sections 1 to 7 only.

## 10. Manual testing still required
No browser was available. None of the following has been done:
1. Locked QR tab as a guest: lock icon, click shows the Swal, the panel does not open, the keyboard works.
2. Hash redirect: load `/#qr-generator` as a guest and change the hash on the page (`hashchange`). Both should land on login with the status message.
3. Swal "Log in" action, both the QR and the oversized-document versions. Check what happens when the CDN for SweetAlert2 is blocked.
4. Oversized uploads for each tool: a guest Word document over 10 pages with real LibreOffice, a guest PDF over 10 pages, and 11 images. Check the message, the "Login Required" title, and no leftover files in `storage/app/temp_conversions`. Also confirm a 10-page document still downloads.
5. Real LibreOffice or Word output through `PdfPageCounter`, including a document with images, tables and fonts, to rule out the false-reject case in section 8 (finding 2). Also run a guest PDF produced by common tools (Word, Chrome, scanners).
6. Login return destination: from the QR tab, confirm login lands on `/#qr-generator` for `user` and `owner`. From the converter Swal, confirm the post-login landing page.
7. Mobile layout: tab strip, locked-tab tap, the `.qr-login-required` notice and the Swal on a narrow viewport.
8. A real MySQL run of the guest and authenticated flows (tests used sqlite).
9. Real CSRF behaviour: a POST to the three converter routes without a token should return 419.
10. Authenticated Word, PDF and Image conversions above 10 pages, and QR generation with tracking, in a browser.
