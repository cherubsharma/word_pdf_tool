# Schema / implementation findings (read from source, not assumed)

## Table `conversion_histories` (migration 2025_01_01_000002)
- id (bigint PK), user_id (nullable FK -> users.id, `nullOnDelete`, auto-indexed),
  tool (string), original_filename (string null), output_filename (string null),
  status (string), file_size (uBigInt null), output_size (uBigInt null),
  image_count (uInt null), duration_ms (uInt null), error_message (text null),
  created_at, updated_at.
- Indexes: user_id, tool, status, created_at.
- NOT safe to display: original_filename, output_filename, error_message (never show).

## Model App\Models\ConversionHistory
- `$table = 'conversion_histories'`; user_id NOT in $fillable (set explicitly).
- `TOOLS` = word_to_pdf, pdf_to_word, image_to_pdf, qr_generator.
- `STATUSES` = pending, processing, completed, failed.
- `toolLabelFor(?string)` / `toolLabel()`: 'Word to PDF', 'PDF to Word', 'Image to PDF', 'QR Generator'. Reuse these.
- `user()` BelongsTo User. Casts only on integer columns (no datetime cast needed; timestamps default).

## Statuses actually WRITTEN by code (ConversionHistoryService)
- `processing` (on start), `completed` (markCompleted, QR), `failed` (markFailed).
- `pending` is in STATUSES and counted by the existing owner history page, but NO code path ever writes it.
  Plan: still show a Pending card (real constant, shows 0); add a small note "Pending is reserved; not currently produced by any tool".
  No other status values exist. Rows with an unknown status would count toward total only.

## Tracking per tool (all via App\Services\ConversionHistoryService)
- word_to_pdf: DocumentConversionController::convert -> start/markCompleted/markFailed (also failed row when LibreOffice unavailable).
- pdf_to_word: PdfToWordController::convert, same pattern.
- image_to_pdf: ImageToPdfController::convert, same pattern (original_filename null).
- qr_generator: QrTrackingController::store (POST /qr/track, auth + throttle:30,1) -> recordQrForAuthUser(): single row status `completed`, debounced 3 s per user. QR is ALWAYS completed, so QR failed = 0 and QR success rate is always 100% when total > 0. Tracking is client-triggered, so counts are "tracked generations", not guaranteed generations.
- GUESTS ARE NOT RECORDED for any tool (startForAuthUser/recordQr return null). Analytics therefore cover signed-in usage only. State this in the UI.
- Validation rejections before conversion (bad file type etc.) create no rows.
- Verified: all four tools DO create rows; no "not tracked" note needed, but add the guest/QR caveats.

## Existing owner history (reuse)
- Controller Owner\ConversionHistoryController: `with('user:id,name,email')`, stats via groupBy status/tool pluck. Deleted-user text in view: "Removed user" (class dash-self-note). Spec asks 'Deleted user' for null user_id; there is no guest rows in DB, so null user_id means deleted user only. Use "Deleted user" (differs from history page wording; acceptable per spec).
- View badges: `dash-tool-badge is-{tool with - }`, `dash-status-pill is-active|is-inactive` (completed vs other). Layout uses `@section('nav-history-active','is-active')`.

## Users
- users.is_active: boolean NOT NULL default true (migration 2025_01_01_000001), cast boolean, `User::scopeActive()` exists. Active users stat is valid.
- Select only id, name, email for top users. Never touch password/remember_token.

## Routes / auth
- routes/web.php: `Route::middleware(['auth','active'])` group, inner `Route::middleware('role:owner')->group(...)` holds all owner pages (users, conversion-history, profile, application-settings). Add `GET /owner/analytics` -> AnalyticsController@index name `owner.analytics` there. Guest -> redirect login; user -> 403 (Spatie).
- OwnerDashboardController is a single-action invokable (not needed for analytics).

## Layout / assets
- layouts/dashboard.blade.php sidebar: the disabled item is
  `<span class="dash-nav-link is-disabled" aria-disabled="true">Analytics <span class="dash-soon">Soon</span></span>` between Conversion History and Application Settings. Others use `<a class="dash-nav-link @yield('nav-xxx-active')">`. Use `@yield('nav-analytics-active')`.
- Page pattern: `@extends('layouts.dashboard')`, sections title, topbar-title, nav-*-active, content; `dash-welcome`, `dash-panel`, `dash-stats`/`dash-stat-card`/`dash-stat-label`/`dash-stat-value`, `dash-table-scroll`/`dash-table`, `dash-empty`, `dash-flash is-error`, `dash-field`/`dash-label`/`dash-input`/`dash-btn`.
- public/css/dashboard.css has media queries at 1100px, 860px, 560px (existing). Append new rules; new breakpoints 1024/768/480 per task.
- No chart library: package.json has only vite/tailwind/axios (build tooling). public/js has app.js, auth.js. No chart lib in CDN use. => dependency-free server-rendered inline SVG/CSS bars.
- App timezone: config/app.php `timezone` = 'UTC'. Use now() / Carbon startOfDay/endOfDay (app tz).
- Tests: sqlite :memory:, RefreshDatabase + seed RolePermissionSeeder + forgetCachedPermissions, User::factory()->create(), assignRole('owner'), actingAs.

## Inconsistencies / caveats to surface
1. `pending` never written (see above).
2. QR failed is always 0; QR tracking is client-triggered and debounced.
3. Guests untracked.
4. Existing history page says "Removed user"; analytics spec says "Deleted user".
5. Existing scopeFilter uses whereDate; analytics should use whereBetween(created_at, [start, end]) to stay index-friendly.
