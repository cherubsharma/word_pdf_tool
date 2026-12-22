# Owner Analytics Dashboard: Final Report

Route: `GET /owner/analytics` (name `owner.analytics`), inside the existing `auth` + `active` + `role:owner` group. Review verdict: **APPROVED**.

## 1. Files created
- `app/Http/Controllers/Owner/AnalyticsController.php`: thin controller (`index`).
- `app/Services/AnalyticsService.php`: all aggregate queries.
- `app/Http/Requests/Owner/AnalyticsFilterRequest.php`: date filter validation and range resolution.
- `resources/views/dashboard/analytics/index.blade.php`: dashboard view.
- `tests/Feature/Owner/AnalyticsTest.php`: 28 feature tests.

## 2. Files modified
- `routes/web.php`: import and `owner.analytics` route in the `role:owner` group.
- `resources/views/layouts/dashboard.blade.php`: the disabled Analytics "Soon" item became an active link (`nav-analytics-active`).
- `public/css/dashboard.css`: appended `.an-*` rules with 1024/768/480px media queries (append-only per verification.md).

No migrations, seeders, dependencies, converter code, auth/role logic or Application Settings were changed. Nothing is committed. The working tree holds many other uncommitted changes, so `git diff` could not isolate the analytics hunks. The analytics lines in `routes/web.php` were confirmed by reading the file.

## 3. Conversion History schema discovered
Table `conversion_histories` (migration `2025_01_01_000002`), model `App\Models\ConversionHistory`:
- `id` bigint PK
- `user_id` nullable FK to `users.id`, `nullOnDelete`
- `tool` string
- `original_filename` string, nullable
- `output_filename` string, nullable
- `status` string
- `file_size` unsigned bigint, nullable
- `output_size` unsigned bigint, nullable
- `image_count` unsigned int, nullable
- `duration_ms` unsigned int, nullable
- `error_message` text, nullable
- `created_at`, `updated_at`

Indexes: `user_id`, `tool`, `status`, `created_at`. The model has a `user()` BelongsTo relation. Casts exist only on integer columns, and `user_id` is not fillable. Related: `users.is_active` is a boolean, default true.

`original_filename`, `output_filename` and `error_message` are never displayed.

## 4. Actual status values and tool identifiers
- `ConversionHistory::STATUSES`: `pending`, `processing`, `completed`, `failed`. Code only writes `processing`, `completed` and `failed`. `pending` is reserved and never written, so it shows 0 with a note in the UI.
- `ConversionHistory::TOOLS`: `word_to_pdf` (Word to PDF), `pdf_to_word` (PDF to Word), `image_to_pdf` (Image to PDF), `qr_generator` (QR Generator). Labels come from `toolLabelFor()`.
- All four tools create rows through `ConversionHistoryService`. QR is recorded via `POST /qr/track`.

## 5. Analytics features implemented
- Filter bar with presets (last 7, 30 and 90 days, this year, custom) and an Apply button. The default is the last 30 days. Each section is labelled "All time" or "Selected range".
- Overview (all time): total, completed, failed, pending, processing and success rate. The rate is 0 when total is 0.
- Tool-wise table (selected range): total, completed, failed and success rate for all four tools, zero-filled.
- Trend chart (selected range): dependency-free server-rendered inline SVG with completed and failed bars. It has a title, desc and legend, plus a text data table fallback. It shows daily bars up to 31 days and weekly buckets beyond that. No chart library existed, so none was added.
- Users: total registered (all time), active (all time, `is_active`), users with at least one conversion (selected range), and top 5 users by conversion count (selected range) showing name, email and count.
- Recent activity: latest 10 records overall (not date-filtered, and labelled so), showing user, tool, status and `Y-m-d H:i`. A null `user_id` shows "Deleted user".
- Empty states for each section. Validation errors show in an alert banner.
- The page notes that guests are not tracked and QR is always counted as completed.

## 6. Queries and aggregation approach
- Overview: one query using `COUNT(*)` and `SUM(CASE WHEN status = ? ...)` per status.
- By tool: one query with `groupBy tool` and CASE sums, then merged in PHP so all four tools appear.
- Trend: `selectRaw('DATE(created_at) ...')` with `groupByRaw`, CASE sums for completed and failed, zero-filled via `CarbonPeriod`, and weekly bucketing in PHP for spans over 31 days. `DATE()` works on both sqlite and MySQL.
- Range: `whereBetween('created_at', [startOfDay, endOfDay])`, inclusive, app timezone (UTC). This is index-friendly.
- Users: `User::count()`, `User::where('is_active', true)->count()`, and `distinct count(user_id)` in range.
- Top 5: inner join to `users`, selecting only id, name and email. It uses `COUNT(*)`, orders by count desc, then name, then id, and limits to 5. Null `user_id` rows are excluded.
- Recent: `with('user:id,name,email')`, safe columns only, ordered by `created_at` desc then `id` desc, limit 10. This avoids N+1.
- Validation: `range` must be a known preset. Custom dates must be `Y-m-d`, real dates, with start <= end, end not in the future, and a span of at most 366 days inclusive. Invalid input redirects to `owner.analytics` with errors and shows the default 30-day view.

## 7. Tests executed and results (from verification.md)
- `php artisan test --filter=AnalyticsTest`: **28 passed (135 assertions)**.
- `php artisan test --testsuite=Feature`: **183 passed (716 assertions), 0 failed** (155 previous + 28 new). This includes ConversionHistoryTrackingTest, DocumentConversionTest, QrTrackingTest and the converter tests.
- `php artisan test tests/Unit`: **1 passed**.
- `php artisan route:list`: the four converter POST routes (`document.convert`, `pdf.to.word.convert`, `image.to.pdf.convert`, `qr.track`) and `owner.analytics` exist.
- Tests ran on sqlite in-memory. No migrations or seeders were run against the dev DB.

## 8. Review findings and fixes
**Verdict: APPROVED** (review.json). No critical or high findings, so no code fixes were required by the review. All four findings are low or informational and are unresolved by design:
1. The trend chart counts only completed and failed rows, so processing and pending rows appear in tool totals but not in the chart (confirmed, low). The empty-state text mentions it, and the review suggested a legend note.
2. Responsive rendering was not checked in a browser (confirmed, low). Check manually at 1024, 768 and 480px.
3. Recent activity is intentionally unfiltered and labelled as such (possible, low). Confirm that is intended.
4. The analytics hunks could not be isolated in the large uncommitted tree (informational).

The reviewer could not read the analytics test output directly and relied on verification.md's counts.

## 9. Limitations and deferred functionality
- Guests are never recorded, so analytics cover signed-in usage only.
- QR tracking is client-triggered (`POST /qr/track`, throttled, debounced 3 seconds per user). Counts are tracked generations, not guaranteed ones. QR failed is always 0 and its success rate is 100% when it has any rows.
- `pending` is never written by any code path, so it is always 0.
- "Users with at least one conversion" is date-filtered, while total and active users are all time.
- Top users exclude rows from deleted users (null `user_id`).
- The existing history page says "Removed user", while analytics says "Deleted user". This is a minor wording difference.
- Visual and responsive rendering are unverified.
- MySQL was not exercised by tests (sqlite only). The queries are written to be portable, but this is not proven on MySQL.
- No tool was found untracked, so there was no inconsistency that blocked any part of the feature.
