# Guest page limits and login-only QR Generator

Guests are now limited to 10 pages per request on Word to PDF, PDF to Word and Image to PDF. The QR Code Generator is login-only on both the backend and the frontend. Page counts are computed on the server with a new pure-PHP `PdfPageCounter`. For PDFs the counter reads the upload. For Word it reads the PDF that LibreOffice produces, and that PDF is discarded if it is oversized. For images the count is the number of images. Authenticated users (`owner` and `user`) skip every check. No converter service, schema, config, dependency or auth logic was touched.

Watch for: (1) the PDF counter is a scan-based parser, not an xref-driven reader, so a hand-crafted PDF could be counted differently from how the converter reads it (possible, medium). (2) Oversized guest Word documents still cost one LibreOffice run before rejection (confirmed, documented tradeoff). (3) Legitimate LibreOffice output that uses predictor-compressed object streams would be rejected as unverifiable (possible, low).

**Verdict**: APPROVED

## High-level view

Enforcement sits in the three conversion controllers behind a `GuestPageLimitService` that checks `Auth::check()` at request time. It never reads a client-supplied page count. A rejection is a 422 JSON response with the exact required message, `login_required: true` and the login URL. Unverifiable input (corrupt, encrypted, unparsable) is rejected with a separate safe 422 message, so the feature fails closed and never returns a 500. PDF to Word is checked before conversion. Image to PDF is checked after the existing validation and before the service runs. Word is checked on the real converter output.

The page counter walks the real page tree through the catalog. It handles incremental updates, object streams, xref streams and nested trees, and it takes `max(leaves, /Count)`. A cyclic or shared node, an encrypted file, or an unsupported filter makes it return null. The tests build realistic fixtures for each of these cases.

For QR, `qr.track` was already behind `auth` (the controller predates this feature). The new `/qr-generator` route sends guests to login with the intended URL and the status message, and sends authenticated users to the tab. On the frontend the guest tab is locked, the generator form is not rendered for guests, and the hash and click paths redirect through `/qr-generator`. A 401 from the track call also prompts login.

Forbidden files are untouched. Their mtimes all predate the feature window (the earliest feature artefact is 2026-11-10). The only existing test edit swaps mock Word output to a parseable PDF, which the new guest check needs.

<details>
<summary>Issues (3)</summary>

1. **Counter vs converter parser differential (possible, medium)**: the counter takes the last textual definition of each object and the last trailer. It ignores xref offsets, `/Prev` chains and free entries. A crafted PDF could show a small tree to the counter and a larger one to the PDF-to-Word converter. Consider treating any PDF with more than one `%%EOF` or a `/Prev` entry as unverifiable for guests, or cross-checking with the xref. Not blocking, because the converter's own limits still apply and the crafted-file path is narrow.
2. **Possible false rejection of LibreOffice output (possible, low)**: `decodeFlate` throws on `/DecodeParms`. Object streams that use predictors make `count()` return null, and a legitimate guest Word document would then get the "could not verify" 422. Run one real LibreOffice-produced PDF through the counter on the deployment's LibreOffice version.
3. **Word fixtures are mocked (confirmed, low)**: Word tests feed generated PDFs and never exercise real LibreOffice output. This is acceptable given the no-external-services requirement, but it is the reason for issue 2.

</details>

<details>
<summary>Details</summary>

## PdfPageCounter reliability

The counter scans every `N G obj` in the file, parses the value, and records stream ranges so that `trailer` text inside stream data is not mistaken for a trailer. Objects inside `ObjStm` streams are added unless a later top-level definition overrides them. The newest trailer or XRef dictionary carrying `/Root` wins, and any `/Encrypt` key means null. The tree walk uses an explicit stack with depth and node caps, and it rejects cycles and shared nodes. Taking the larger of the leaf count and the declared `/Count` stops a lying `/Count` from lowering the result. Input over 64 MB is null. Any thrown error is caught in `count()` and returns null.

The weakness is the one in issue 1. The result depends on textual position, whereas a conforming reader follows the xref chain. An attacker who crafts a PDF with a shadow Pages object defined after the real one could get a lower count than a reader sees. Reliability for ordinary and generator-produced PDFs is well covered by the tests: classic, object stream plus xref stream, incremental update, nested tree, lying count, and garbage input.

## Word, PDF and image paths

Word cannot be counted from the `.docx` without estimating, so the controller converts first and counts the output PDF. The page count is therefore exact for what LibreOffice renders. The cost is one LibreOffice run per oversized guest upload, bounded by the existing size limit and timeout. The output bytes are dropped before the 422 is returned, and no history row is written because guest `startForAuthUser` is a no-op. The conversion service cleans its own temp directory in its `finally` block, and the feature creates no files.

PDF to Word is checked straight after validation and before the availability check and any history call. Authenticated requests skip the byte read entirely. The field name is fixed server-side, and the `file` rule already rejects arrays, so field-name tricks and multiple-file submissions do not apply.

Image to PDF counts `count($files)` after the existing `max`, `mimes` and `getimagesize` checks. `ImageToPdfService::buildPdf` emits exactly one page object per image, and one test compares the counter against the real service output. The existing 20-image hard cap still applies.

## Temp directory finding

The empty GUID directories in `storage/app/temp_conversions` came from the new test file. `UploadedFile::fake()->image()` keeps a `tmpfile()` handle open, so on Windows the service's `rmdir` fails silently. The fixtures now write real PNG files, a `tearDown` removes them, and four tests assert that the directory listing is unchanged. Per-file isolation in the evidence shows only this test file leaked, with delta 4 before the fix. The directory currently holds one entry, which matches the baseline. This is a test artefact, not a production leak.

## QR protections and UX

`qr.track` sits in the `auth` and `active` group and keeps `throttle:30,1`. Laravel's default handling gives 401 JSON to requests that send `Accept: application/json` (the app.js track call does) and a redirect to login for HTML. The `/qr-generator` route lives outside the auth group so that it can store the intended URL with `redirect()->guest()`. The status text is exactly "Please log in to access the QR Code Generator." and is displayed by the auth layout. After login, `redirect()->intended()` returns the user to `/qr-generator`, then to `/#qr-generator`. The login controller itself was not changed. The guest panel shows "Please log in to use the QR Code Generator." and omits the generator markup, so the hash and JavaScript paths have nothing to unlock. The authenticated markup is rendered as before. Tests assert the locked tab, the absent form, and the full generator for both roles.

## Scope and tests

CSRF is intact: the routes stay in the `web` group, and `bootstrap/app.php` is unchanged (its git diff comes from earlier tasks). The test file asserts structural CSRF membership because Laravel skips CSRF under testing. Tests cover each guest and authenticated case in the brief, parameterised over `owner` and `user`. The only existing test change is the mock Word output in `DocumentConversionTest`. The evidence records a full suite of 366 passing tests, with no re-run done in this review.

Pre-existing and out of scope: the 500 paths still return `'Conversion failed: ' . $e->getMessage()`. That behaviour predates this feature and is not reachable by the new guest rejections.

</details>

<details>
<summary>File map</summary>

- `app/Services/PdfPageCounter.php` (new): pure-PHP page counter.
- `app/Services/GuestPageLimitService.php` (new): guest policy and 422 response.
- `app/Http/Controllers/DocumentConversionController.php`, `PdfToWordController.php`, `ImageToPdfController.php`: guest checks.
- `routes/web.php`: `/qr-generator` route.
- `resources/views/welcome.blade.php`, `public/js/app.js`, `public/css/app.css`: QR lock, login-required UX.
- `tests/Feature/GuestRestrictionsTest.php`, `tests/Concerns/BuildsPdfFixtures.php`: new tests and fixtures.
- `tests/Feature/DocumentConversionTest.php`: mock output now a parseable PDF.

Full diff: `git diff` plus the untracked files above (most of the repository is uncommitted).

</details>
