# Guest Restrictions: Investigation and Design

Worktree/workspace: `C:\xampp\htdocs\word-pdf-tool` (no separate worktree; tree is large and uncommitted. Do NOT commit, revert, or reformat unrelated changes. Never touch `.env` or the dev MySQL DB).
Test command: `php artisan test` (baseline 324 passing). Tests use sqlite `:memory:` (phpunit.xml). PHP has `zlib`, `zip`, `gd`, `fileinfo`, `mbstring`.

## 1. Findings (read from code)

### Routes (`C:\xampp\htdocs\word-pdf-tool\routes\web.php`)
- Converter routes are PUBLIC and sit OUTSIDE the `['auth','active']` group: `POST /convert` (document.convert), `GET /convert/status`, `POST /pdf-to-word` (pdf.to.word.convert), `GET /pdf-to-word/status`, `POST /image-to-pdf` (image.to.pdf.convert). They are in the `web` group (session, CSRF).
- `POST /qr/track` (`qr.track`) is ALREADY inside `Route::middleware(['auth','active'])` with `throttle:30,1`. `QrTrackingTest` already asserts guest POST: JSON 401, HTML 302 to `route('login')`, no history row. No other route/controller mentions QR. So the QR backend is already protected; this task only adds regression tests plus the `/qr-generator` entry route.
- `bootstrap/app.php` has no CSRF exceptions, no custom auth redirect. Do not edit it.
- Guest detection: `Auth::check()` (default `web` guard; `ConversionHistoryService` uses the same). Guest = `! Auth::check()`.

### Controllers (validation-error JSON shape)
All three return on validation failure: `422 {"success":false,"message":"<first error>","errors":{...}}`. Other errors: 503 (`error_code: LIBREOFFICE_NOT_INSTALLED`), 500 `{"success":false,"message":"Conversion failed: ..."}` (existing; leave).
- `DocumentConversionController::convert`: validates `file` (doc,docx, max `word_to_pdf_max_kb`), extension check, `isAvailable()` (503), `history->startForAuthUser`, `converterService->convertToPdf($file)` returns `['content' => <PDF bytes in memory>, 'original_name', 'pdf_name']`, then `markCompleted` and return `response($content, 200, attachment headers)`.
- `PdfToWordController::convert`: validates `file` (`extensions:pdf`, `mimes:pdf`, max `pdf_to_word_max_kb`), extension check, `isAvailable()` (503), startForAuthUser, `convertToDocx($file)`.
- `ImageToPdfController::convert`: input name is `images` (array, `images.*`), NOT `files[]`; `max` = `min(image_to_pdf_max_count, ImageToPdfService::MAX_IMAGES=20)`, per-file `jpg,jpeg,png` + `mimes:jpeg,png`, `getimagesize` loop (JPEG/PNG only), then `startForAuthUser`, `$this->service->convertToPdf($files, $pageSize)`.
- `QrTrackingController::store` only calls `history->recordQrForAuthUser()` (no payload).

### History
`ConversionHistoryService::startForAuthUser` returns null for guests; `markCompleted/markFailed` are no-ops on null; `recordQrForAuthUser` returns null for guests. So guests are never recorded and a guest page-limit rejection creates no row automatically. Authenticated users must skip the guest check entirely, so their history behaviour is untouched.

### Services (READ ONLY; forbidden to modify)
- `DocumentConverterService::convertToPdf(UploadedFile)`: creates `storage/app/temp_conversions/<uuid>` plus an OS temp `lo_profiles/<uuid>`, moves the upload in, runs LibreOffice, reads `document.pdf` into memory, and removes BOTH dirs in `finally`. It returns the PDF as a string and never stores or delivers anything. So the controller can count pages of `$conversion['content']` and simply not deliver it. No extra temp file is needed by the guard.
- `ImageToPdfService::convertToPdf`: JPEG/PNG only (`getimagesize` type check). `buildPdf` emits EXACTLY ONE page per image (`/Count = count($pageIds)`), both `a4` and `fit` page sizes; no multi-frame, no splitting, no rotation that adds pages. `MAX_IMAGES = 20`. So resulting pages = number of uploaded images. Multi-frame formats (GIF/TIFF) are already rejected by the controller validation, so no frame accounting is needed.
- `PdfToWordConverterService::convertToDocx`: validates header `%PDF-`, moves the file into the temp dir, uses `scripts/pdf_to_docx.py` (pdfplumber) via a bat/sentinel pattern on Windows, else LibreOffice. Python here has pdfplumber, fitz, pdfminer, but Python is NOT guaranteed in production (LibreOffice fallback exists), and spawning subprocesses from a web request on Windows needs the fragile bat/sentinel pattern (see comments in the service).
- No PHP PDF/DOCX library is installed (`vendor/` has no fpdf/tcpdf/dompdf/fpdi/smalot/phpword). `composer.json` requires only laravel/framework, tinker, spatie/laravel-permission. No new dependency is allowed or needed.

### Frontend
- `resources/views/welcome.blade.php`: `<section class="hero" id="tools">` (line ~72) contains `.tool-tabs` with four `button.tool-tab` (`id="tab-<name>"`, `data-tab`, `aria-controls="panel-<name>"`). Panel 4 `#panel-qr-generator` (lines ~462-527) holds the QR form (`#qr-text`, `#qr-color`, `#qr-bg-color`, `#qr-generate-button`, `#qr-preview`, `#qr-download-button`). Auth state: `@auth ... @else ... @endauth` in the nav. SweetAlert2 is loaded once via CDN (`defer`) and `public/js/app.js` is loaded via `asset('js/app.js')` when no vite manifest exists (else `resources/js/app.js` via vite; `resources/js/app.js` does NOT contain the tab code, only `public/js/app.js` does).
- `public/js/app.js` (969 lines, one IIFE): tab click handler (lines ~22-37); `TAB_HASH_ALLOWLIST` / `openTabFromHash` / `hashchange` (lines ~43-54); converter error display uses per-panel in-page error cards through `showError(title, message, instructions)`, `ptwShowError`, `itpShowError`, with `status === 422` mapped to "Validation Error" (lines ~225-236, ~425-435, ~727-731). Swal is only used in the QR panel via `qrNotify` (with `alert()` fallback) and the logout confirm. QR tracking is a fire-and-forget `fetch('/qr/track')` at ~913, guarded by `if (qrText && qrGenerateButton && qrCodeBox)`.
- `resources/views/layouts/auth.blade.php` (used by `login.blade.php`) already renders `session('status')` as `.auth-alert--success`. No change to the login view is needed. (The `errors` block in `login.blade.php` is inside an HTML comment; leave it.)
- `AuthenticatedSessionController::store` ends with `redirect()->intended($this->redirectPath())`, so intended URLs ARE honoured. `redirect()->guest()` stores `url.intended` for GET requests.
- CSS: `public/css/app.css` (`.tool-tab` at ~1082, `.tool-panel` ~1117). Additive rules only.

### Existing tests that encode now-changing guest behaviour (must get minimal updates)
- `tests\Feature\DocumentConversionTest.php`: `test_conversion_succeeds_and_returns_pdf_download`, `test_conversion_accepts_doc_files` (guest, mock returns the non-PDF string `'%PDF-1.4 mock pdf content'`; the first asserts the body equals it).
- `tests\Feature\ConversionHistoryTrackingTest.php`: `test_guest_word_to_pdf_success_creates_no_row` (guest, content `'%PDF-1.4 fake'`).
- `tests\Feature\Owner\ConversionSettingsEnforcementTest.php`: guest `postJson` calls expecting 200 for word `ok.docx` (fake content `'%PDF-1.4 fake'`), pdf `ok.pdf` (zero-content fake file), image `images(1)` and `images(20)` (20 images now rejected for guests).
- `tests\Feature\HomepageAccountMenuTest.php::test_navigation_and_converter_tabs_preserved_for_guest_and_auth` asserts `id="tab-qr-generator"` for guest and auth: keep that id for guests (done by design below).
- Fix approach: where the test is about settings/history rather than guest policy, make the request as an authenticated user (`actingAs(User::factory()->create())`; public routes do not need a role). Where it is explicitly a guest test (`test_guest_word_to_pdf_success_creates_no_row`, DocumentConversionTest success tests), keep it as guest and return a valid 1-page PDF from the mock (use the new fixture trait; for the body-equality assertion compare against the same fixture bytes). Run the full suite after the change to catch any other guest test.
- Tests do NOT run real conversion: they mock `DocumentConverterService` / `PdfToWordConverterService` / `ImageToPdfService` with Mockery and `$this->app->instance(...)`. Follow that for Word/PDF; for Image the real service is cheap and pure PHP, so GuestRestrictionsTest may run it for real with `UploadedFile::fake()->image('a.png')` (GD loaded, already used by existing tests).
- Laravel skips CSRF verification when `runningUnitTests()`, so tests cannot prove CSRF rejection at runtime; see test plan for the structural check.
- `storage/app/temp_conversions/branding_test.txt` is a stray pre-existing file. Temp-cleanup tests must compare the directory listing before and after, never assert it is empty. `.agents/tasks/guest-restrictions/temp_baseline.txt` and `app.js.before` were created by the setup step; leave them uncommitted/untouched.

## 2. Page-count methods (decisions)

### (a) PDF: new pure-PHP `App\Services\PdfPageCounter` (no Python, no dependency)
Decision: a small PDF object parser that walks the real page tree; NOT a regex on `/Type /Page`.
Rationale:
- No PHP PDF library is installed and none may be added.
- A Python helper would depend on Python + pdfplumber being present (production may use the LibreOffice fallback only) and on the fragile Windows subprocess pattern; fail-closed would then block all guest PDFs on such hosts. Pure PHP is deterministic, testable in CI, and has no subprocess.
- It must be correct for object streams and incremental updates, which is what makes the naive regex unacceptable.
Algorithm (`PdfPageCounter::count(string $pdfBytes): ?int`, returns null when it cannot be determined; never throws, wraps everything in try/catch Throwable and returns null):
1. Require `%PDF-` within the first 1024 bytes and size cap (e.g. 64 MB; the validation cap is 25 MB by default). Else null.
2. Scan for indirect objects `N G obj ... endobj` with a tokenizer (a small recursive-descent parser for dict/array/name/number/ref/string/hex-string/bool/null; strings with escapes and nesting handled, comments skipped). For each object record the byte position of its definition. For duplicate object numbers the definition at the HIGHEST file position wins (this is exactly incremental-update semantics).
3. For objects whose dict has `/Type /ObjStm`: read stream bytes (use a direct integer `/Length` if the data at that offset is followed by `endstream`, else search for `endstream`), decode with `FlateDecode` via `zlib_decode`/`gzuncompress` (only `FlateDecode` without predictor is supported for ObjStm; anything else makes the result null), parse the `N` pairs of `objnum offset` plus `/First`, and register each contained object with the ObjStm's file position so that precedence still follows position.
4. Trailer data: take the LAST `trailer << ... >>` dictionary and any `/Type /XRef` stream dictionaries (decode not needed; only the dict), choose the one latest in the file that has `/Root`. If ANY trailer/XRef dict (anywhere) contains `/Encrypt`, return null (encrypted: content/objstms are unreadable and the converter cannot read them either). No `/Root` or unresolved Root returns null.
5. Resolve `Root` to Catalog, then `/Pages`. Walk the tree depth-first: a node with `/Kids` recurses into each reference; a node without `/Kids` is a leaf page (count 1). Guards: visited-set (cycles), max depth 64, max node count (e.g. 100000), missing/unresolvable kid returns null (fail closed, never silently skip).
6. Page count = number of leaves. If the root Pages node also has an integer `/Count`, use `max(leaves, count)` (conservative: a PDF lying low cannot sneak under the limit). Return null if the result is 0.
Why this is reliable: it counts the same structure that renderers (pdfminer/pdfplumber, MuPDF, LibreOffice import) traverse (Catalog to Pages to Kids), reads compressed object streams, honours the latest incremental revision, and refuses (null) anything it cannot read instead of guessing. Known residual risk: a deliberately malformed file could parse differently from the downstream engine; acceptable for a soft guest quota and still fail-closed on every unparsable construct.
Validation of the parser against real files (manual, one-off, not committed): generate PDFs with PyMuPDF (`fitz`, available locally) saved plain, with `garbage=4, deflate=True` (xref/object streams), with incremental save after deleting a page, and encrypted; compare `PdfPageCounter` with `fitz` `page_count`; then delete the script and files. Also run it on the output of the real `ImageToPdfService`.
- Corrupt/encrypted/garbage PDFs: `null` means the guard returns a safe 422 (below), never a 500.

### (b) Image to PDF
`pages = count($files)` (one image = one page; see service). Guard in controller AFTER the existing validation + GD loop (so invalid files keep existing errors) and BEFORE `startForAuthUser`/conversion: if guest and `count($files) > 10`, return the page-limit rejection. The count is derived from the server-parsed `$request->file('images')` array, never from a client field. Authenticated users keep `min(image_to_pdf_max_count, 20)`.

### (c) Word to PDF: conversion-first with the existing service, count pages of the RESULTING PDF
Evaluated:
- `docProps/app.xml <Pages>`: user-editable and stale; rejected as the gate. A cheap early reject based on it is NOT included (stale high values would wrongly reject real guests; low values would be bypassable), so it is not implemented at all.
- File size estimate: forbidden.
- PHP docx structure parsing: cannot compute layout pages.
- Run the existing conversion (LibreOffice lays the document out, which is the only authority on pages) then count pages of the produced PDF with `PdfPageCounter`. Chosen. It needs no change to `DocumentConverterService` because `convertToPdf` returns the PDF bytes in memory and cleans its own temp dirs in `finally`.
Flow for guests only (authenticated users skip the whole block, no overhead): after validation and the availability check, call `convertToPdf` inside the existing try; `$pages = $guestLimit->pdfPages($conversion['content'])`; if null or `> 10`, `unset($conversion)` and `return` the 422 rejection BEFORE `markCompleted`/response; the converted bytes are never delivered, stored, or logged. Guests are not recorded in history, so nothing misleading is created (for authenticated users the code path is untouched).
Tradeoff (state in the final report): oversized guest documents still consume one LibreOffice run (bounded by the existing upload size limit and the converter's 120 s timeout). Optional mitigation (NOT in scope, mention only): a `throttle` on the guest convert routes. Temp cleanup is owned by the service's `finally`; the controller creates no files. If the check cannot determine the count (parser returns null, e.g. an encrypted-output edge case) the guest is rejected with the friendly "could not verify" message (fail closed).
No Word limitation requiring a warning to the user: the accurate method is available without modifying the converter service. The ONLY caveat to report is the extra LibreOffice cost for oversized guest uploads and that LibreOffice must be installed (as already required; when absent the existing 503 occurs first).

## 3. Server design

### New: `C:\xampp\htdocs\word-pdf-tool\app\Services\GuestPageLimitService.php`
```php
class GuestPageLimitService
{
    public const MAX_GUEST_PAGES = 10;
    public const MESSAGE = 'Your document contains more than 10 pages. Please log in to convert larger documents.';
    public const UNVERIFIED_MESSAGE = 'We could not verify the page count of this document. Please check the file or log in to continue.';

    public function __construct(private PdfPageCounter $counter) {}
    public function isGuest(): bool                       // ! Auth::check()
    public function pdfPages(string $bytes): ?int         // delegates to counter
    public function checkPdfBytes(string $bytes, string $field = 'file'): ?JsonResponse   // null => OK
    public function checkPdfUpload(UploadedFile $f, string $field = 'file'): ?JsonResponse // reads getRealPath() bytes
    public function checkImageCount(int $count, string $field = 'images'): ?JsonResponse
}
```
Each `check*` returns null when allowed. Otherwise a 422:
```json
{"success": false, "message": "Your document contains more than 10 pages. Please log in to convert larger documents.",
 "errors": {"<field>": ["<same message>"]}, "login_required": true, "login_url": "<route('login')>"}
```
(Unverifiable: same shape, `UNVERIFIED_MESSAGE`, `login_required: true`.) Messages never contain paths, exception text or tool output. File read failures return the unverified response. Page counts from request input are never read.

### Controller edits (minimal, additive; inject `GuestPageLimitService` via constructor)
- `DocumentConversionController`: inside the existing try, after `convertToPdf`: `if ($this->guestLimit->isGuest() && ($v = $this->guestLimit->checkPdfBytes($conversion['content'])) !== null) { unset($conversion); return $v; }` placed before `markCompleted`.
- `PdfToWordController`: after the extension belt-and-braces check and BEFORE the availability check and `startForAuthUser`: `if (isGuest) { if (($v = checkPdfUpload($uploadedFile)) !== null) return $v; }`. The check reads the uploaded temp file only; nothing is moved, so there is nothing to clean up.
- `ImageToPdfController`: after the validation/GD loop, before `$totalSize`/`startForAuthUser`: `if (isGuest) { if (($v = checkImageCount(count($files))) !== null) return $v; }`.
- Do NOT change validation rules, messages, MIME/size checks, or the 503/500 branches.

## 4. QR design

### Backend
- `qr.track` already under `auth` + `active` (+ throttle): no change; add regression tests. No other QR endpoint exists.
- New tiny entry route in `routes/web.php`, OUTSIDE the `guest` and `auth` groups (it must serve both):
```php
Route::get('/qr-generator', function () {
    if (Auth::check()) {
        return redirect(url('/') . '#qr-generator');
    }
    return redirect()->guest(route('login'))
        ->with('status', 'Please log in to access the QR Code Generator.');
})->name('qr.generator');
```
(add `use Illuminate\Support\Facades\Auth;` at top). `redirect()->guest()` stores `url.intended = /qr-generator` (GET); after login `redirect()->intended(...)` goes to `/qr-generator`, which sends the now-authenticated user to `/#qr-generator`. Authentication code is untouched. `layouts/auth.blade.php` already shows the flash `status`.
- Guest HTML to qr.track: 302 to login; AJAX: 401 JSON (existing).

### Frontend (`welcome.blade.php`, `public/js/app.js`, `public/css/app.css`)
- `<section class="hero" id="tools" ...>`: add `data-is-guest="{{ auth()->check() ? '0' : '1' }}" data-login-url="{{ route('login') }}" data-qr-entry-url="{{ url('/qr-generator') }}"`.
- Tab button for guests (`@guest`): keep `id="tab-qr-generator"`, `data-tab`, `aria-controls`; add class `tool-tab--locked`, `aria-disabled="true"`, `data-requires-login="1"`, `title="Log in to use the QR Code Generator"` and a small lock SVG. `@auth` markup stays byte-identical.
- Panel for guests (`@guest`): keep `#panel-qr-generator` (hidden) but replace the generator form with `<div class="upload-card"><div class="qr-login-required"><p>Please log in to use the QR Code Generator.</p><a class="convert-button" href="{{ url('/qr-generator') }}">Log in</a></div></div>`. The QR form ids (`qr-text`, etc.) are NOT rendered for guests; `@auth` branch keeps the existing markup unchanged (use `@auth ... @else ... @endauth` around the panel body).
- `app.js` (small, additive):
  1. `const toolsRoot = document.getElementById('tools'); const isGuest = toolsRoot?.dataset.isGuest === '1'; const loginUrl = toolsRoot?.dataset.loginUrl || '/login'; const qrEntryUrl = toolsRoot?.dataset.qrEntryUrl || loginUrl;`
  2. `promptQrLogin()`: if `typeof Swal !== 'undefined'` then `Swal.fire({icon:'info', title:'Login Required', text:'Please log in to use the QR Code Generator.', showCancelButton:true, confirmButtonText:'Log in', confirmButtonColor:'#2563eb'}).then(r => { if (r.isConfirmed) window.location.href = qrEntryUrl; })` else `window.location.href = qrEntryUrl` (it redirects to the login page through the server route, which also stores the intended destination).
  3. Tab click handler: first lines `if (tab.getAttribute('data-requires-login') === '1') { promptQrLogin(); return; }` (the tab never activates).
  4. `openTabFromHash`: after the allow-list check: `if (wanted === 'qr-generator' && isGuest) { window.location.replace(qrEntryUrl); return; }`. Covers load and `hashchange`; authenticated behaviour (incl. Quick Access `/#qr-generator`) unchanged.
  5. `showLoginRequired(errorData)` helper near the shared utilities: when `errorData?.login_required` is true, in addition to the existing per-panel `showError`/`ptwShowError`/`itpShowError` (which already display `errorData.message`), show a Swal (fallback: nothing extra since the inline card already shows the message) titled "Login Required" with a "Log in" button going to `loginUrl` (use the DOM `data-login-url`, never the response's `login_url`, to avoid redirecting to a server-provided URL). Call it from the three non-OK branches right after `errorData` is parsed. Titles for these cases: "Login Required" instead of "Validation Error".
  6. In the `/qr/track` fetch: `.then((r) => { if (r && r.status === 401) promptQrLogin(); })` before the existing `.catch`.
- CSS additive in `public/css/app.css`: `.tool-tab--locked` (reduced opacity, `cursor: pointer`, keep focus ring), `.tool-tab--locked svg.tab-lock` size, `.qr-login-required` (centered notice, padding). No refactors.

### Intended destination
Honoured by `AuthenticatedSessionController` (confirmed). QR: via `/qr-generator` as above. Converters: the oversize rejection stays on the page (AJAX), and the "Log in" button goes to the plain login URL, so after login the user lands on their dashboard (no intended URL is set, because an AJAX POST cannot be restored). Report this as a limitation; do NOT touch authentication.

## 5. Exact file list

New:
- `C:\xampp\htdocs\word-pdf-tool\app\Services\PdfPageCounter.php`
- `C:\xampp\htdocs\word-pdf-tool\app\Services\GuestPageLimitService.php`
- `C:\xampp\htdocs\word-pdf-tool\tests\Concerns\BuildsPdfFixtures.php` (hand-built PDF builder trait; classic xref, optional ObjStm/xref-stream variant, incremental update, encrypted, nested Pages tree, liar `/Count`)
- `C:\xampp\htdocs\word-pdf-tool\tests\Feature\GuestRestrictionsTest.php`

Modified:
- `C:\xampp\htdocs\word-pdf-tool\app\Http\Controllers\DocumentConversionController.php`
- `C:\xampp\htdocs\word-pdf-tool\app\Http\Controllers\PdfToWordController.php`
- `C:\xampp\htdocs\word-pdf-tool\app\Http\Controllers\ImageToPdfController.php`
- `C:\xampp\htdocs\word-pdf-tool\routes\web.php` (add `/qr-generator` and the `Auth` import only)
- `C:\xampp\htdocs\word-pdf-tool\resources\views\welcome.blade.php`
- `C:\xampp\htdocs\word-pdf-tool\public\js\app.js`
- `C:\xampp\htdocs\word-pdf-tool\public\css\app.css`
- Existing tests, minimal: `tests\Feature\DocumentConversionTest.php`, `tests\Feature\ConversionHistoryTrackingTest.php`, `tests\Feature\Owner\ConversionSettingsEnforcementTest.php` (plus any other guest test the full run proves broken).

FORBIDDEN (do not edit): `DocumentConverterService.php`, `PdfToWordConverterService.php`, `ImageToPdfService.php`, `scripts/pdf_to_docx.py`, QR generation algorithm/resolution in app.js, ConversionHistory model/schema/service logic, migrations, Analytics, owner/user dashboards, role policies, Spatie config, auth controllers/requests/middleware, `SettingsService`/converter limits, `bootstrap/app.php`, `config/`, composer/npm files, `.env`, `resources/views/auth/login.blade.php`.

## 6. Test plan (`tests\Feature\GuestRestrictionsTest.php`, RefreshDatabase + RolePermissionSeeder like `QrTrackingTest`)
Counter (real fixtures from `BuildsPdfFixtures`, no mocks): 1, 10 and 11 page classic PDFs; ObjStm-compressed (page tree inside a Flate object stream and an XRef-stream trailer); incremental update that replaces the Pages node (latest wins); nested `/Pages` kids; liar `/Count` (says 3, has 12 leaves => 12; says 50, has 2 => 50 conservative); truncated/corrupt/random garbage/empty => null; `/Encrypt` trailer => null; non-PDF => null; real output of `ImageToPdfService` for 3 images => 3.
Guest, Word (mock `DocumentConverterService` returning fixture PDFs): 10 pages => 200 with PDF body; 11 pages => 422 with exact message, `login_required: true`, `login_url` = `route('login')`, body has no `%PDF`, no path strings; unverifiable/garbage content => 422 unverified message; client fields `pages=1`, `page_count=1`, `total_pages=1` ignored (still rejected when 11); no history row; temp dir listing of `storage/app/temp_conversions` unchanged; three consecutive guest 10-page requests all 200; invalid/missing/bad-extension uploads keep existing 422 messages.
Guest, PDF to Word (mock `PdfToWordConverterService`, upload real fixture bytes via `UploadedFile::fake()->createWithContent`): 10 => 200, 11 => 422 and `convertToDocx` never called (`shouldNotReceive`), corrupt and encrypted fixtures => 422 safe message (not 500), client fields ignored, no history row, `isAvailable` not required for rejection ordering.
Guest, Image to PDF (real `ImageToPdfService`, `UploadedFile::fake()->image('a.png')`): 10 => 200 PDF whose counted pages = 10; 11 => 422; client `pages` field ignored; invalid files keep existing messages.
Authenticated user AND owner (roles `user`, `owner`): 11-page Word PDF => 200; 11-page PDF => 200; 12 images => 200; history rows created as before; `qr.track` => 200 and a completed `qr_generator` row; owner and user can load `/` with the full QR form markup.
Guests and QR: `GET /qr-generator` => redirect to `route('login')`, session `status` = 'Please log in to access the QR Code Generator.', session `url.intended` ends with `/qr-generator`; authenticated `GET /qr-generator` => redirect to `url('/').'#qr-generator'`; `POST /qr/track` guest: JSON 401, HTML 302 login, no history row (also covered by `QrTrackingTest`, keep).
Markup: guest `/` has `data-is-guest="1"`, `data-login-url`, `data-qr-entry-url`, locked tab (`id="tab-qr-generator"`, `data-requires-login="1"`, `tool-tab--locked`, title), the notice text, and does NOT contain `id="qr-text"`, `id="qr-generate-button"`; authenticated `/` has `data-is-guest="0"`, the full form, no `data-requires-login`. `public/js/app.js` source asserts: contains the guest hash branch (`wanted === 'qr-generator' && isGuest`), `Please log in to use the QR Code Generator.`, `login_required`, and that `TAB_HASH_ALLOWLIST` still includes `'qr-generator'`.
CSRF: Laravel disables CSRF in tests, so assert structurally that `document.convert`, `pdf.to.word.convert`, `image.to.pdf.convert` routes still have `web` middleware (`$route->gatherMiddleware()`), and `bootstrap/app.php` source has no `validateCsrfTokens`/`except` entries; state in the report that runtime CSRF rejection cannot be exercised in the test environment.
Existing tests: apply the minimal updates in section 1 and then run `php artisan test` (baseline 324 passing; expect 324 + new).
Manual (not committed): compare `PdfPageCounter` with PyMuPDF on generated PDFs as in 2(a); if LibreOffice is installed, run one real guest conversion of a short docx; otherwise state it was not run.

## 7. Risks
- Parser correctness is the main risk; mitigated by fail-closed null, conservative `max(leaves, /Count)`, and real-file comparison with PyMuPDF.
- Word oversize guests still cost one LibreOffice run (bounded by size limit and 120 s timeout).
- Converter-page login redirect cannot restore the tool (AJAX POST); QR can (via `/qr-generator`). Reported as a limitation.
- Updating three existing test files is required because they encoded guest behaviour that is now policy-changed; keep edits minimal.
- Runtime CSRF cannot be asserted in tests.
- The dev machine has no LibreOffice on PATH (not found by `Get-Command`); real Word conversion could not be exercised here.

## 8. Decomposition
Two sequential, independent-in-code FEATs (shared test file `GuestRestrictionsTest.php`, FEAT-002 appends):
- FEAT-001: server-side page limits (counter, guard service, 3 controllers, fixtures, existing-test fixes, tests).
- FEAT-002: QR login-only (route, Blade, JS, CSS) plus front-end login-required handling, tests.
