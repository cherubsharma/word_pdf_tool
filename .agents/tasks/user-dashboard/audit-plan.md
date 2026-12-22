# DocuLite User Dashboard: Audit and Implementation Plan (Step 1, read-only)

Status: AUDIT ONLY. No project file was changed (this report is the only file written). Awaiting human approval before any code.

## Summary answer

- The current user dashboard (`UserDashboardController` + `resources/views/dashboard/user.blade.php`) is a thin shell: it shows name, email, "member since", and one link to `/`. It runs **no** database queries. Its "Conversion history" and "Usage statistics" panels are static "will appear here once tracking is enabled" placeholders, even though tracking is already live.
- Everything needed for the 5 proposed features already exists in the data layer. `conversion_histories` has `user_id`, `tool`, `status`, `created_at`, indexed for this. `UserConversionHistoryController::stats()` already computes scoped totals. `AnalyticsService` has the aggregate/zero-fill/SVG patterns to copy.
- **Plan:** 1 new service (`app/Services/UserDashboardService.php`), 1 rewritten controller, 1 rewritten view, an appended CSS block, 1 new test file. No migrations, seeders, dependencies, auth/role config, converter code, or Conversion History changes. `User.php` does not need to be touched.
- **One real gap:** regular users have **no profile page**. `Owner\ProfileController` is owner-only, its view is hard-wired to `owner.profile.*` routes, and the sidebar shows a disabled "My Profile / Soon" for users. A working "Link to My Profile" is not possible without building a user profile feature, which is out of scope. See Decision 1.
- Authorization is already correct: owner-only routes are in a `role:owner` group; `/user/dashboard` and `/user/conversion-history` are `role:user`. The existing tests prove the 403s. The new dashboard inherits this with no routing change.

---

## 1. Existing User Dashboard functionality

| Item | Evidence | What it does |
|---|---|---|
| Route | `routes/web.php:46-48` | `GET /user/dashboard` -> `UserDashboardController`, `role:user`, name `user.dashboard`, inside `['auth','active']` group (`web.php:33`) |
| Controller | `app/Http/Controllers/UserDashboardController.php` | `__invoke(Request)` passes only `$request->user()` to the view. No queries. |
| View | `resources/views/dashboard/user.blade.php` | Welcome with `$user->name`; "Your account" panel (name, email, member since); "Document tools" panel (plain text list of tool names + one CTA to `url('/')`); two static `dash-empty` placeholders ("Conversion history", "Usage statistics") |
| Post-login redirect | `Auth/HomeController.php` | owner -> `owner.dashboard`, everyone else -> `user.dashboard`. `/home` and `/dashboard` both use it. |
| Existing user history page | `UserConversionHistoryController@index` (`web.php:51-53`, `role:user`) | Scoped by `Auth::id()` (line 22/`where('user_id', $userId)`); filters; paginate 15; private `stats()` gives total/completed/failed + per-tool counts |
| Layout | `resources/views/layouts/dashboard.blade.php` | Sidebar branches on `$isOwner` (hasRole owner). Non-owner nav: Dashboard, Conversion History, then GENERAL: Open Converter, My Profile (disabled). Branding via `SettingsService`. Inline JS only for the mobile menu toggle (`onclick`). |

Already satisfied from the 5 requested features: welcome with name (partial), account name/email (done), a link to the converter (not per-tool). Everything else is missing.

## 2. Missing functionality (gap list)

| # | Feature | Exists? | Gap |
|---|---|---|---|
| 1 | Overview: total / successful / failed / success rate | No (only on the history page) | Compute and render 4 stat cards on dashboard; success rate zero-safe |
| 2 | Quick access to the 4 tools | Only one generic "Open the converter" link | 4 link cards. See tool-URL finding below |
| 3 | Recent activity (5-10 own rows, tool/status/date-time, link to history) | Placeholder only | Query latest 8 own rows; table; link to `user.conversion-history` |
| 4 | Usage over time, no chart dependency | Placeholder only | Per-user zero-filled daily series + inline SVG + text table |
| 5 | Account info + My Profile + Conversion History links | Name/email/member-since done; no links | Add history link. My Profile link: **no destination exists** (Decision 1) |

**Tool URLs (verified):** the four tools are tabs on a single public page, `welcome.blade.php` served at `/` (`web.php:21`). The tool section is `<section class="hero" id="tools">` (`welcome.blade.php:48`). Tabs: `data-tab` = `word-to-pdf`, `pdf-to-word`, `image-to-pdf`, `qr-generator` (`welcome.blade.php:62-108`). Tab switching is a plain click handler in `public/js/app.js:~21-36`; **it does not read `location.hash` or a query string**. So a link can reach `/#tools` but cannot pre-select a specific tab without editing converter-page JS (which the constraints forbid). Also note the converter routes (`/convert`, `/pdf-to-word`, `/image-to-pdf`) are POST/JSON endpoints, not pages. Recommendation: Quick Access = four cards, each linking to `url('/') . '#tools'`, labelled per tool. Honest limitation: all four open the same page on the default (Word to PDF) tab. Pre-selecting tabs from a hash is a small follow-up (Decision 3).

**Tracking confirmed (grep of controllers):** each tool writes `ConversionHistory` rows attributed to `Auth::id()` via `ConversionHistoryService`:

| Tool | Controller | Statuses written |
|---|---|---|
| Word to PDF | `DocumentConversionController` (lines 77, 92, 100, 115) | `processing` -> `completed` / `failed` |
| PDF to Word | `PdfToWordController` (lines 77, 92, 100, 115) | same |
| Image to PDF | `ImageToPdfController` (lines 100, 109, 126) | same |
| QR Generator | `QrTrackingController@store` -> `recordQrForAuthUser()` | only `completed` (never failed), debounced 3 s |

`pending` is in `ConversionHistory::STATUSES` but is never written by the current code. `processing` rows can linger if a request dies before `markCompleted/markFailed`. Guests are not recorded.

## 3. Exact files that would need modification

| File | Change | Risk |
|---|---|---|
| `app/Http/Controllers/UserDashboardController.php` | Inject `UserDashboardService`; pass `stats`, `recent`, `trend`, `tools` to view. User comes from `$request->user()` only. | Low |
| `resources/views/dashboard/user.blade.php` | Rebuild: welcome, 4 stat cards, quick access, recent activity, usage SVG + table, account panel. Keep the three `@section`s (`title`, `topbar-title`, `nav-dashboard-active`). | Low |
| `public/css/dashboard.css` | **Append** a `/* User Dashboard (.ud-*) */` block at the end (file is 948 lines). No edits to existing rules. | Low (owner pages unaffected; only new class names) |
| `tests/Feature/Auth/DashboardTest.php` | Optional: leave as is. Its two privacy tests (lines 207-238) must keep passing. | None |

Not modified (and why): `routes/web.php` (existing route/middleware is sufficient), `layouts/dashboard.blade.php` (nav already correct for users; only revisit if Decision 1 chooses a profile page), `app/Models/User.php`, `ConversionHistory.php`, `UserConversionHistoryController.php`, `AnalyticsService.php`, any converter code, `bootstrap/app.php`, seeders, migrations.

## 4. Exact new files required

| File | Justification |
|---|---|
| `app/Services/UserDashboardService.php` | Holds the user-scoped queries. Takes `int $userId` as a method argument, supplied by the controller from the session. |
| `tests/Feature/UserDashboardTest.php` | New feature tests (section 9). Separate file so the 183-test suite is untouched. |

Optional: `resources/views/dashboard/partials/*` is NOT recommended; keep one view file like the owner analytics view.

**Service decision: add `UserDashboardService`, do not extend `AnalyticsService`.**
- `AnalyticsService` is explicitly documented as "Read-only aggregate queries for the Owner Analytics dashboard". Every method is global (no user filter); adding an optional `$userId` to `overview/trend/recent` would change signatures used by the owner page and risks leaking global data if the arg is forgotten. Owner Analytics must stay untouched.
- Reuse what is safe: call `AnalyticsService::rate(int,int)` (public static, zero-safe) rather than re-implementing the rate; copy the SUM(CASE)/DATE()/CarbonPeriod pattern (the shape, not the code). The small duplication is deliberate. Alternative (not recommended): extract a shared trait; it would modify owner code.
- Stats are currently also computed privately in `UserConversionHistoryController::stats()` with a different query shape (two GROUP BYs). That is "Conversion History functionality", so it is left alone. The dashboard's service will not call it (it is private).

**`User::conversionHistories()` relation: do not add.** No such relation exists today (`User.php` has only `scopeActive`). `User.php` is already modified in the working tree (see risks), and the brief says not to touch auth/roles. The relation is only a convenience: `ConversionHistory::where('user_id', $id)` is the established pattern in both user-facing controllers and the service, and is explicit about scoping. Not needed.

## 5. Existing DB columns and relationships

`conversion_histories` (`database/migrations/2025_01_01_000002_create_conversion_histories_table.php`):

| Column | Type | Notes |
|---|---|---|
| `id` | bigint PK | |
| `user_id` | FK nullable -> `users.id`, **nullOnDelete** | Auto-indexed by `constrained()`. Deleted users' history survives with null. A null `user_id` never matches `where user_id = X`, so it can never show to a user. |
| `tool` | string, indexed | `word_to_pdf`, `pdf_to_word`, `image_to_pdf`, `qr_generator` |
| `original_filename`, `output_filename` | string nullable | basename only |
| `status` | string, indexed | `processing`, `completed`, `failed` actually written; `pending` reserved |
| `file_size`, `output_size` | unsigned bigint nullable | |
| `image_count`, `duration_ms` | unsigned int nullable | |
| `error_message` | text nullable | generic sanitized string |
| `created_at`, `updated_at` | timestamps; `created_at` indexed | |

Indexes: `user_id` (FK), `tool`, `status`, `created_at`. No composite `(user_id, created_at)` index. Adding one needs a migration (forbidden). Per-user row counts are small, so single-column `user_id` index is adequate; note as a scaling caveat only.

Model (`app/Models/ConversionHistory.php`): `TOOLS`, `STATUSES` consts, `toolLabelFor()`, `toolLabel()`, `user()` BelongsTo, `scopeFilter`, `humanSize`, `humanDuration`. `user_id` is NOT fillable. No casts for `created_at` beyond Eloquent default datetime.

`users`: `name`, `email`, `password` (hidden, hashed), `remember_token` (hidden), `is_active` (boolean, `$attributes` default true, not fillable), `email_verified_at`, timestamps. Roles via Spatie `HasRoles` (`owner`, `user`). Role `user` has seeded permissions `view-user-dashboard`, `manage-own-profile`, `view-own-conversion-history`, `use-document-tools` (`RolePermissionSeeder`); routes use `role:` middleware, not permission middleware.

## 6. How user-specific statistics will be calculated

All queries start with `ConversionHistory::query()->where('user_id', $userId)` where `$userId = $request->user()->id`. No request input is read anywhere in the controller (the dashboard route takes no parameters and no query string is consulted).

**Overview (one query):**
```php
ConversionHistory::query()
  ->where('user_id', $userId)
  ->selectRaw("COUNT(*) as total,
     SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) as completed,
     SUM(CASE WHEN status = 'failed'    THEN 1 ELSE 0 END) as failed")
  ->first();
```
Cast results to `int` (SUM over zero rows returns NULL; `(int) null` = 0). Plain portable SQL, works on sqlite (tests) and MySQL.

**Status handling:** Total = every row. Successful = `completed`. Failed = `failed`. "In progress" = `total - completed - failed` (covers `processing`/`pending`); show it as a small muted note on the card only when > 0, so the numbers visibly add up. Only real status values are used.

**Success rate:** `AnalyticsService::rate($completed, $total)` = `completed / total * 100`, rounded to 1 decimal, 0.0 when total is 0. This matches the Owner Analytics definition (consistency), but it counts stuck/in-progress rows as non-successes. Alternative `completed / (completed + failed)` is fairer to users with stuck rows. Decision 4.

**Recent activity:** `->where('user_id', $userId)->select('id','tool','status','created_at')->latest('created_at')->latest('id')->limit(8)->get()`. Selecting only these columns means filenames, error messages and sizes cannot reach the view.

**Usage over time:** fixed window **last 30 days**, daily buckets (matches Owner Analytics default `now()->subDays(29)->startOfDay()` to `now()->endOfDay()`, `AnalyticsFilterRequest.php:95-102`, and `trend()`'s daily granularity for <=31 days). Query:
```php
->where('user_id', $userId)->whereBetween('created_at', [$start, $end])
->selectRaw("DATE(created_at) as d, COUNT(*) as total,
   SUM(CASE WHEN status='completed' THEN 1 ELSE 0 END) as completed,
   SUM(CASE WHEN status='failed' THEN 1 ELSE 0 END) as failed")
->groupBy(DB::raw('DATE(created_at)'))
```
Then zero-fill with `CarbonPeriod` over 30 days so empty days appear. `DATE()` works on both sqlite and MySQL. Recommend charting **completed vs failed** (same two series as Owner Analytics, so visual language is identical); total for the window is shown in the caption. A preset selector is NOT recommended (adds request input, more tests, little value). One fixed window keeps the page parameterless.

**Timezone:** `config/app.php:68` is `'timezone' => 'UTC'`; timestamps are stored and bucketed in UTC, same as Owner Analytics. Boundaries use `now()`. Day-boundary "today" is therefore UTC. Not user-local. Caveat to mention in the UI note or accept.

**Per-tool breakdown (optional, cheap):** a `GROUP BY tool` count could feed Quick Access cards ("N conversions"). Optional; include only if approved (adds one query).

## 7. How authorization and privacy will be enforced

**Verified existing protection** (`routes/web.php`):

| Route | Middleware | Normal user |
|---|---|---|
| `owner.dashboard` | auth, active, `role:owner` | 403 |
| `owner.users.*` (7 routes) | `role:owner` group (line 70) | 403 |
| `owner.conversion-history` | `role:owner` | 403 |
| `owner.analytics` | `role:owner` | 403 |
| `owner.profile.*` | `role:owner` | 403 |
| `owner.settings.*` | `role:owner` | 403 |
| `user.dashboard`, `user.conversion-history` | `role:user` | OK (owner gets 403) |
| guest on any of the above | `auth` | redirect to login |
| deactivated user | `active` (`EnsureAccountIsActive`) | logged out, redirect to login |

Existing tests that already prove these: `Auth/DashboardTest` (owner 403 line 45-51, user dashboard 54-72, guest 74-80), `Owner/AnalyticsTest:67`, `Owner/ApplicationSettingTest:66`, `Owner/ProfileTest:51-53`, `Owner/UserManagementTest` (several), `ConversionHistoryPageTest:74` (owner history 403), `:89/:97/:112` (user history guest/own-only/param tampering).

**Enforcement design for the new dashboard:**
1. No route change: keep `role:user` + `auth` + `active`. The controller takes `Request $request` with no `$request->input()` / route parameters / query reads. The user id is always `$request->user()->id`.
2. Service methods require `int $userId` and every query begins with `where('user_id', $userId)`. A code review checklist item: no un-scoped `ConversionHistory::` call in the service.
3. Display allow-list: stats numbers; recent rows show only tool label, status, date/time; the trend shows counts; the account panel shows own name, email and member-since. No `original_filename`, `output_filename`, `error_message`, sizes, durations, IDs of other users, password or remember_token.
4. **Filenames:** the existing user history page DOES show the user's own `original_filename` (`history/user.blade.php`, "Original file" column), but does NOT show `error_message` or `output_filename`. The dashboard will show **neither** (minimum exposure; the full table is one click away). Escaped via Blade `{{ }}` anyway.
5. No JSON/API endpoint is added, so there is no new request surface. No state-changing route is added.
6. Owner behavior unchanged: owner still gets 403 on `/user/dashboard` and redirects to the owner dashboard through `HomeController`.

## 8. Responsive design approach

Reuse (no changes): `.dash-welcome`, `.dash-stats` + `.dash-stat-card` + `.dash-stat-label/value`, `.dash-panel` (+`h2`, `.dash-panel-sub`), `.dash-grid-2`, `.dash-account-row`, `.dash-table-scroll` + `.dash-table`, `.dash-tool-badge.is-*` (colored per tool), `.dash-status-pill.is-active/.is-inactive`, `.dash-empty`, `.dash-cta`, `.dash-btn`, `.an-chart`, `.an-legend`, `.an-swatch`, `.an-sr`, `.an-trend-table`, `.an-note`. The sidebar/topbar/user chip are from the layout and are already responsive.

Layout (top to bottom): welcome -> 4 stat cards -> Quick Access (grid of 4 cards) -> two-column row: Recent activity | Usage (30 days) -> Account panel.

New CSS, appended in a dedicated block, `.ud-*` prefix (mirrors the `.an-*` convention): `.ud-tools` (grid of 4 link cards), `.ud-tool-card` (+hover/focus-visible), `.ud-split` (2-column grid), `.ud-sub` (muted note under stat value).

Breakpoints: the existing file has base queries at **1100 / 860 / 560** (stats 4->2->1, drawer sidebar at 860) and analytics-only ones at **1024 / 768 / 480**. The requested 1024/768/480 map to the same behavior; the new block follows the `.an-*` pattern with its own 1024/768/480 queries:
- >1024: `.ud-tools` 4 cols; `.ud-split` 2 cols.
- <=1024: `.ud-tools` 2 cols; `.ud-split` 1 col.
- <=768: tighter padding; table wrapper scrolls horizontally inside `.dash-table-scroll`.
- <=480: `.ud-tools` 1 col.
Use `minmax(0,1fr)` tracks (as the existing code does) to prevent overflow. The base `.dash-stats` already goes 4 -> 2 (<=1100) -> 1 (<=560), so it is reused as is.

Chart: inline SVG as in `analytics/index.blade.php:111-151` (viewBox, `role="img"`, `<title>`/`<desc>`, `.an-chart` for horizontal scroll, hatched fill for failed so it is not color-only). 30 daily buckets -> `chartW = max(560, 30*28+60)`. A text fallback table (`.dash-table` with `.an-sr` caption) holds the same values. Zero state: `.dash-empty` instead of the SVG when the 30-day total is 0. The hatch `<pattern id>` must be unique if the same page were ever to include two charts (only one here, but keep ids `ud-*`).

JavaScript: none needed. Do not add scripts. Mobile menu already works via the layout's inline handler.

## 9. Testing strategy

Env: PHPUnit on sqlite in-memory (`phpunit.xml`: `DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:`, array session/cache). Baseline per the brief: 183 Feature tests + 1 Unit pass (I did not run them; read-only audit). Run: `php artisan test` (or `composer test`, `composer.json:48`).

Helpers to copy from `ConversionHistoryPageTest` (lines ~14-55): `setUp()` seeding `RolePermissionSeeder` + `forgetCachedPermissions()`, `makeUser($role, $overrides)`, `makeRow($userId, $attrs)` (sets `user_id` explicitly because it is not fillable; also set `created_at` explicitly for boundary tests).

New `tests/Feature/UserDashboardTest.php`:

| Test | Proves |
|---|---|
| guest redirected to login | `auth` |
| owner gets 403 on `user.dashboard`, user gets 403 on `owner.dashboard`/`owner.analytics`/`owner.users.index`/`owner.settings.edit`/`owner.conversion-history`/`owner.profile.edit` | role isolation (new combined sweep; existing ones stay) |
| inactive user is logged out and redirected | `active` middleware applies to the new page |
| zero state: new user sees 0/0/0, success rate 0 (no division error), empty recent and empty trend messages | zero-division safety, empty states |
| stats math: e.g. 3 completed + 1 failed + 1 processing -> total 5, completed 3, failed 1, rate 60.0, in-progress note | status handling, rate definition |
| isolation with two users: user A's stats/rows exclude B's; B's names/emails/filenames not in response (`assertDontSee`) | privacy |
| query-string tampering: `?user_id=B`, `?user=B` ignored (page identical to without) | no trust of client ids |
| no filenames / error messages / output filenames in HTML | allow-list |
| recent activity: newest first, capped at 8 (create 12), shows tool label + status + formatted time, link to `route('user.conversion-history')` present | feature 3 |
| trend window boundaries: row at `now()->subDays(29)->startOfDay()` included, `subDays(30)` excluded; today's row included; zero-filled 30 buckets | feature 4 |
| trend SVG present and `<table>` fallback present; no `<script>` / external chart lib | no-dependency |
| quick access: 4 links present with correct labels and `url('/')#tools` href | feature 2 |
| account panel shows own name/email, history link; password hash not rendered | feature 5 |
| rows with `user_id = null` (deleted user) never counted | FK nullOnDelete |
| deleted/other user's data after switching `actingAs` | session scoping |
| owner dashboard unchanged | `owner.dashboard` still renders for owner (regression; existing tests cover) |

Also add a service unit-style test (or keep it inside the feature test) calling `UserDashboardService` for two users directly.

Regression: run the full suite; the existing `DashboardTest` privacy tests (`assertSee('me@example.com')`, `assertDontSee` other user, password hash) must still pass. Note one risk there: `assertSee('Logged In User')` etc. remain true as long as the account panel stays.

Manual (not automatable here): visual check at 1280 / 1024 / 768 / 480 widths and a keyboard/screen-reader pass on the SVG; full WCAG validation needs manual testing with assistive tech, which this plan does not claim.

## 10. Recommended implementation sequence

1. Create `UserDashboardService` (overview, recent, trend; all take `int $userId`). Verify: new service tests green.
2. Update `UserDashboardController` to call it with `$request->user()->id` and pass data. Verify: `php artisan test --filter=DashboardTest` still green.
3. Append `.ud-*` CSS block to `public/css/dashboard.css`.
4. Rebuild `resources/views/dashboard/user.blade.php` (stat cards, quick access, recent, SVG + table, account, links). Keep section names.
5. Write `tests/Feature/UserDashboardTest.php` (section 9).
6. Run the full suite (`php artisan test`): expect 183 + the new tests + 1 unit, all passing; confirm owner pages' tests unchanged.
7. Manual responsive/accessibility check against a running dev server (not part of the automated run; never against the dev MySQL from tests).
8. Review diff against the constraints in the checklist below; commit locally on a feature branch; no push.

**Run as a reviewed workflow:** after approval, one `wf-coder` FEAT (service + controller + CSS + view + tests are one coherent unit, ~5 files) in the existing worktree, followed by a convergence loop of a fixer (full test run, fix seams) and a `semantic_reviewer` (reviews whole diff against the privacy rules and the constraints checklist, writes the verdict file), then a merge/finalize step. One FEAT, not several: the pieces cannot be verified independently of each other.

**Constraints checklist for the reviewer (the plan respects all):**
- [x] No auth/role config changes (bootstrap/app.php, seeders, Spatie untouched)
- [x] No converter service/controller/logic changes
- [x] No Conversion History feature/schema changes (`UserConversionHistoryController`, model, migration untouched)
- [x] No new dependencies (inline SVG; no JS added; no composer/npm change)
- [x] No migrations or seeders
- [x] No duplication of existing features beyond a documented small query-shape copy; `AnalyticsService::rate()` reused
- [x] Owner Dashboard and Analytics files untouched; CSS is append-only with new class names

---

## Risks, open questions and decisions needed from the user

| # | Question | Recommendation |
|---|---|---|
| 1 | **My Profile link.** Users have no profile page. `Owner\ProfileController` + `profile/edit.blade.php` are owner-only and hard-coded to `owner.profile.*`. Seeder already defines `manage-own-profile` for users, so a user profile is clearly planned. | In this task: show the same disabled "My Profile (Soon)" treatment as the sidebar, so no dead link. Build a real user profile as a separate task (new routes/controller/view, own tests). Alternative: widen the owner profile routes to all roles (touches authorization config, not recommended here). |
| 2 | Does the owner also get a user-style dashboard? | No. Owner keeps `owner.dashboard`; `role:user` stays on the user route (matches existing 403 test). |
| 3 | Quick Access deep-links to a specific tab | All four go to `/#tools` (default Word to PDF tab) because the tab JS ignores hash. Optional follow-up: small hash-to-tab handler in `public/js/app.js` (converter page JS; needs your OK because it is outside the dashboard). |
| 4 | Success rate definition | `completed / total` (matches Owner Analytics; shows an "in progress" count). Alternative `completed / (completed + failed)` hides stuck `processing` rows. |
| 5 | Trend window | Fixed last 30 days, daily, completed vs failed. No selector. |
| 6 | Show filenames in recent activity? | No (tool, status, date/time only). The history page already shows own filenames if more detail is wanted. |
| 7 | Timezone | Everything is UTC (`config/app.php`), including "today" and day buckets. Accept, or user-local time is a separate feature. |
| 8 | Recent activity count | 8 rows (inside the requested 5-10). |

**Things I could not verify / caveats**
- I did not run the test suite (read-only, no installs/server); the "183 + 1" baseline is from the brief.
- The git working tree is already dirty before this work (`git status` shows `M` on `app/Models/User.php`, `DocumentConversionController.php`, `bootstrap/app.php`, `public/js/app.js`, `composer.*`, etc.). I did not inspect those diffs. Whoever implements should confirm the baseline is green and commit or stash those first so the feature diff is reviewable.
- `public/js/app.js` (954 lines) is the script the converter page actually uses (`welcome.blade.php:17`); `resources/js/app.js` (290 lines) is the Vite one. I only read the tab-switcher and found no hash handling.
- I did not open `resources/views/dashboard/history/owner.blade.php`, `users/*`, or `settings/edit.blade.php`; they are not relevant to the user dashboard.
- Accessibility of the SVG is based on copying the analytics pattern; it has not been tested with assistive technology.
- Missing composite index `(user_id, created_at)`: acceptable for per-user volumes; adding one requires a migration (out of scope).
