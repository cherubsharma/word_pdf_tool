# Homepage header: auth-aware My Account

## Where the button was
resources/views/welcome.blade.php, lines 37-42 (inside `<nav class="main-nav">`, after Tools/Pricing/About; Get started is a separate `a.header-link` after the nav). Before: guests saw `Log in` (route('login')), authenticated users saw `My Account` (route('home')). Styled by `.nav-auth-link` in public/css/app.css (~line 1511). The page uses public/css/app.css + public/js/app.js (no Vite build present), and already loads `<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11" defer>` in `<head>`. No hamburger menu: on mobile the nav shrinks its gap (<=760px, <=520px) and `.header-link` (Get started) is hidden at <=520px; the auth pill stays inside `.main-nav`.

## Changes
- welcome.blade.php header: `@auth` → `div.acct-menu` with `button.nav-auth-link.acct-trigger` (aria-haspopup="menu", aria-expanded="false", aria-controls="acct-dropdown", title="{{ name }}", `span.acct-name` + inline SVG chevron) and `div#acct-dropdown[role=menu][hidden]` containing either `Owner Dashboard` → route('owner.dashboard') (if `$user->hasRole('owner')`) or `My Dashboard` → route('user.dashboard'), plus `<form method="POST" action="{{ route('logout') }}">@csrf <button type=submit role=menuitem>Log out</button></form>`. `@else`: `<a class="nav-auth-link" href="{{ route('login') }}">My Account</a>` (guest label changed from "Log in" to "My Account" as requested).
- welcome.blade.php before `</body>` (inside `@auth`): `@include('partials.logout-confirm')` + small dropdown script (bind-once via `data-acct-bound`; click toggle, outside click closes, Escape closes and refocuses trigger, link click closes; Enter/Space work natively on `<button>`).
- NEW resources/views/partials/logout-confirm.blade.php: the logout-confirm `<script>` block moved verbatim from the dashboard layout.
- resources/views/layouts/dashboard.blade.php: the inline block replaced by `@include('partials.logout-confirm')` at the same spot (after the pinned Swal tag). Nothing else.
- public/css/app.css: appended `/* Header account menu (.acct-*) */` block (ellipsis 160px / 120px mobile, right-aligned dropdown, max-width calc(100vw - 32px), z-index 50, shadow, hover/focus-visible) plus `.swal2-popup.dl-swal` popup style (same as dashboard's inline style). Existing rules untouched.
- NEW tests/Feature/HomepageAccountMenuTest.php (8 tests).

## Reuse approach
Partial extraction: the block was self-contained and only depends on `route('logout')` and `window.Swal`; Swal lib tag stays in each page (dashboard: pinned 11.14.5; homepage: existing `@11` tag in head with `defer`). Inline include at end of body runs before deferred scripts execute, but Swal is only accessed at submit time, so it's loaded by then; if absent, window.confirm fallback applies.

## Tests
- New: 8 tests, 66+ assertions, all pass.
- Existing tests updated: none (no test asserted the old header markup).
- Full suite: 324 passed (316 baseline + 8), 45 s, sqlite :memory:.

## Not verified
No real browser: visual look, mobile layout, dropdown positioning/viewport containment, Escape/outside-click behaviour, long-name rendering and the SweetAlert dialog on the homepage were verified only by code reading.
