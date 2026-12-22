# Implementation Plan: Owner Analytics Dashboard

Work in C:\xampp\htdocs\word-pdf-tool directly (no worktree, no commits, no migrations, do not touch dev DB, .env).
Facts: see C:\xampp\htdocs\word-pdf-tool\.agents\tasks\analytics\schema-findings.md.
Decomposition decision: single coherent feature, so no FEAT restructure; existing implement/review loop runs this plan.

Design decisions
- AnalyticsService (app/Services/AnalyticsService.php) holds all queries so controller stays thin and tests can target it. Reason: queries are numerous; mirrors existing service convention.
- Chart: server-rendered inline SVG grouped bars (completed vs failed) plus a text summary table in a `<details open>`-free visible table below (accessible alternative). No JS, no libs.
- Portable day grouping: `selectRaw('DATE(created_at) as d, SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as completed, ...')->groupBy('d')`. DATE() works on MySQL and sqlite. Use `groupByRaw('DATE(created_at)')`. Fill zero days in PHP via CarbonPeriod. Stored times are app tz (UTC) so DATE() matches.
- Range: whereBetween('created_at', [$start, $end]) with startOfDay/endOfDay.
- Chart density: if span > 31 days, bucket in PHP into weekly bars (sum daily results) to keep SVG readable; summary table shows the same buckets. Keep simple: <=31 days daily, else weekly.
- Success rate = round(completed/total*100, 1), 0.0 when total = 0 (display "0%" / "N/A" label "No data").
- Statuses: use ConversionHistory::STATUSES; Pending shown (always 0 today, note in UI). Tools: ConversionHistory::TOOLS with toolLabelFor().

## Items

- [ ] 1. Create FormRequest app/Http/Requests/Owner/AnalyticsFilterRequest.php (authorize() returns true; auth is route middleware).
      Rules: `range` nullable in:last_7_days,last_30_days,last_90_days,this_year,custom; `start_date`,`end_date` nullable date_format:Y-m-d, required_if range=custom, `end_date` before_or_equal:today, `start_date` before_or_equal:end_date. withValidator/after hook: span (inclusive days) <= 366. Override failedValidation/`validate` handling so invalid input does NOT redirect-loop on GET: override `failedValidation` to throw a ValidationException with redirectTo route('owner.analytics') (default GET redirect back is fine when no previous URL: set `$redirectRoute = 'owner.analytics'`). Redirect lands on default 30-day view with errors flashed (`$errors`). Provide `resolvedRange(): array{key,label,start,end}` helper used by controller. Unknown preset -> validation error.
      Files: app/Http/Requests/Owner/AnalyticsFilterRequest.php
      Verify: covered by item 6 tests (`php artisan test --filter=AnalyticsTest`).

- [ ] 2. Create app/Services/AnalyticsService.php (depends on 1 only via Carbon start/end args).
      Methods: `overview(): array` (single query: COUNT(*), SUM(CASE status...) per STATUSES, all-time); `byTool(Carbon $s, Carbon $e): array` (one query groupBy tool; ensure all four TOOLS present with zeros; total/completed/failed/success_rate/label); `trend(Carbon $s, Carbon $e): array` (grouped by DATE(created_at), zero-filled, weekly bucket when >31 days, with chart max); `userStats(Carbon $s, Carbon $e): array` (User::count(); User::where('is_active', true)->count(); users with conversion in range = `ConversionHistory::whereBetween(...)->whereNotNull('user_id')->distinct()->count('user_id')`); `topUsers(Carbon $s, Carbon $e): Collection` (join users, select users.id,name,email, COUNT(*) as conversions, groupBy users.id,name,email, orderByDesc('conversions')->orderBy('users.name')->orderBy('users.id')->limit(5); inner join excludes null user_id); `recent(): Collection` (ConversionHistory::with('user:id,name,email')->select id,user_id,tool,status,created_at->latest('created_at')->latest('id')->limit(10)).
      NOTE: "users with >=1 conversion" is date-filtered (state scope in UI); total/active registered users are all-time.
      Files: app/Services/AnalyticsService.php
      Verify: `php artisan test --filter=AnalyticsTest` after item 6.

- [ ] 3. Create app/Http/Controllers/Owner/AnalyticsController.php with `index(AnalyticsFilterRequest $request, AnalyticsService $svc): View`. Resolve range (default last_30_days), call service, return view('dashboard.analytics.index', [...]). Add route in routes/web.php INSIDE the `role:owner` group next to owner.conversion-history: `Route::get('/owner/analytics', [AnalyticsController::class, 'index'])->name('owner.analytics');` plus `use` import. No other route changes.
      Files: app/Http/Controllers/Owner/AnalyticsController.php, routes/web.php
      Verify: `php artisan route:list --name=owner.analytics` shows route with auth, active, role:owner middleware.

- [ ] 4. Sidebar + view. In resources/views/layouts/dashboard.blade.php replace ONLY the disabled Analytics span with `<a class="dash-nav-link @yield('nav-analytics-active')" href="{{ route('owner.analytics') }}">Analytics</a>`. Create resources/views/dashboard/analytics/index.blade.php (extends layouts.dashboard; sections title/topbar-title 'Analytics', nav-analytics-active 'is-active'). Layout, in order:
      a) Header + filter form (GET, `<label>` + `<select name=range>` presets, start/end `<input type=date max=today>` shown always but labeled "used for Custom range", Apply button; validation errors via `$errors` in `dash-flash is-error` role=alert; show selected range label and dates).
      b) "Overview (all time)" stat cards: Total, Completed, Failed, Pending, Processing, Success rate; note about pending reserved + guests/untracked.
      c) "Tool-wise performance (selected range)" table/cards for 4 tools; note QR is always counted completed and tracked from signed-in users only.
      d) "Conversion trends (selected range)" inline SVG with role="img" + aria-label/<title>/<desc>, legend (completed vs failed with distinct colors AND patterns/labels), plus visible table of buckets as text alternative in a `dash-table-scroll`; empty state when no data in range.
      e) "Users": registered (all-time), active (all-time), with >=1 conversion (selected range); "Top 5 users (selected range)" table name/email/count, empty state.
      f) "Recent activity (latest 10 overall, not filtered)": user name or "Deleted user" (null user_id; NOT "Guest": guests are never recorded), tool via toolLabelFor with existing `dash-tool-badge` classes, status via `dash-status-pill`, created_at `Y-m-d H:i`. No filenames/errors. All output escaped with {{ }}.
      Files: resources/views/layouts/dashboard.blade.php, resources/views/dashboard/analytics/index.blade.php
      Verify: `php artisan test --filter=AnalyticsTest` (HTML asserts) and `php artisan view:cache` then `php artisan view:clear` compiles.

- [ ] 5. Append CSS to public/css/dashboard.css (end of file; do not edit existing rules): `.an-*` prefixed classes (filter bar flex-wrap, stat grid `grid-template-columns: repeat(auto-fit,minmax(...))`, tool grid, chart wrapper `overflow-x:auto` with svg `max-width:100%;height:auto`, legend, scope badge ".an-scope" for "All time"/"Selected range", mobile table behavior). Media queries @media (max-width: 1024px), (max-width: 768px), (max-width: 480px): fewer columns, stacked filter fields full width, ensure `min-width:0` to prevent horizontal overflow. Reuse existing colors/variables of dashboard.css (read its :root first).
      Files: public/css/dashboard.css
      Verify: tests still pass; manually confirm file diff is append-only (git diff shows only additions).

- [ ] 6. Create tests/Feature/Owner/AnalyticsTest.php (RefreshDatabase; setUp seeds RolePermissionSeeder + forgetCachedPermissions; helper to make owner/user; helper creating ConversionHistory via `new ConversionHistory([...fillable])` then `->user_id = ..`, set `created_at` explicitly then save — user_id and created_at are guarded/not fillable so use forceFill or setAttribute). Cover: owner 200 and sees "Analytics"; normal user 403; guest redirect to login; all-time overview matches DB and is unaffected by range; presets last_7/30/90/this_year counts incl. boundary days (row at start 00:00:00 and end 23:59:59 included, one second outside excluded; use Carbon::setTestNow); custom range inclusive; tool-wise counts per actual identifiers incl. QR; success rate (e.g. 3/4 = 75, zero total = 0 no error); top users ordering with tie-break name then id, max 5, null user excluded, no password/hash in HTML; users stats (is_active false excluded from active); empty DB zero states (no 500, empty state text); invalid inputs (bad date format, start>end, span>366, unknown preset, future end) each -> no 500, redirect to owner.analytics with session errors, and following the redirect gives 200 with default 30-day label; recent activity max 10, latest first, 'Deleted user' for null user_id, original_filename/output_filename/error_message strings absent from HTML; HTML: labels "all time"/range scope text, nav link href to owner.analytics with `is-active`, no "Soon" text adjacent to Analytics in sidebar (assertDontSee a regex via `assertDoesNotMatchRegularExpression('/Analytics\s*<span class="dash-soon">/', $html)`).
      Files: tests/Feature/Owner/AnalyticsTest.php
      Verify: `php artisan test --filter=AnalyticsTest` all pass.

- [ ] 7. Regression: run `php artisan test --testsuite=Feature` (expect 155 + new analytics tests passing) and `php artisan test` full suite (1 unit extra). Fix any failures caused by layout change (e.g. tests asserting "Soon" on dashboard layout: grep tests for 'Soon' and update only if they assert Analytics Soon; report it).
      Files: none expected
      Verify: all tests pass, 0 failures.

- [ ] 8. Write reviewer-facing notes at the end (for final report.md by later steps): files created/modified, statuses used (processing, completed, failed; pending reserved), tool identifiers, caveats from schema-findings.md.
