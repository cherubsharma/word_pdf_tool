<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#ffffff">
    @php
        $brandSettings = app(\App\Services\SettingsService::class)->all();
        $brandName = $brandSettings['app_name'] ?: 'DocuLite';
        $brandDisk = \Illuminate\Support\Facades\Storage::disk('public');
        $brandLogo = $brandSettings['logo_path'] && str_starts_with($brandSettings['logo_path'], 'branding/') && $brandDisk->exists($brandSettings['logo_path'])
            ? '/storage/' . $brandSettings['logo_path'] : null;
        $brandFavicon = $brandSettings['favicon_path'] && str_starts_with($brandSettings['favicon_path'], 'branding/') && $brandDisk->exists($brandSettings['favicon_path'])
            ? '/storage/' . $brandSettings['favicon_path'] : null;
    @endphp
    <title>@yield('title', 'Dashboard') — {{ $brandName }}</title>
    @if ($brandFavicon)
        <link rel="icon" href="{{ $brandFavicon }}">
    @endif
    <meta name="csrf-token" content="{{ csrf_token() }}">

    @if (file_exists(public_path('build/manifest.json')) || file_exists(public_path('hot')))
        @vite(['resources/css/app.css'])
    @else
        <link rel="stylesheet" href="{{ asset('css/app.css') }}">
    @endif
    <link rel="stylesheet" href="{{ asset('css/dashboard.css') }}">
</head>
<body class="dash-body">
    @php($authUser = auth()->user())
    @php($isOwner = $authUser?->hasRole('owner'))

    <div class="dash-shell">
        {{-- ── Sidebar ─────────────────────────────────────────────── --}}
        <aside class="dash-sidebar" id="dash-sidebar">
            <a class="dash-brand" href="{{ url('/') }}" aria-label="DocuLite home">
                @if ($brandLogo)
                    <img class="dash-brand-logo" src="{{ $brandLogo }}" alt="" width="32" height="32">
                @else
                <span class="brand-mark" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none">
                        <path d="M7 3.75h7l4.25 4.5v12H7a2 2 0 0 1-2-2v-12a2.5 2.5 0 0 1 2-2.5Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"/>
                        <path d="M14 4v4.5h4M8.5 13h6M8.5 16.5h6" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/>
                    </svg>
                </span>
                @endif
                <span>{{ $brandName === 'DocuLite' ? 'doculite' : $brandName }}</span>
            </a>

            <nav class="dash-nav" aria-label="Dashboard navigation">
                @if ($isOwner)
                    <a class="dash-nav-link @yield('nav-dashboard-active')" href="{{ route('owner.dashboard') }}">
                        Dashboard
                    </a>

                    {{-- Admin sections — implemented in later steps. Rendered as
                         non-clickable "Coming soon" items so we never link to a
                         route that does not exist yet. --}}
                    <span class="dash-nav-section">Administration</span>
                    <a class="dash-nav-link @yield('nav-users-active')" href="{{ route('owner.users.index') }}">
                        User Management
                    </a>
                    <a class="dash-nav-link @yield('nav-history-active')" href="{{ route('owner.conversion-history') }}">
                        Conversion History
                    </a>
                    <a class="dash-nav-link @yield('nav-analytics-active')" href="{{ route('owner.analytics') }}">Analytics</a>
                    <a class="dash-nav-link @yield('nav-settings-active')" href="{{ route('owner.settings.edit') }}">Application Settings</a>
                @else
                    <a class="dash-nav-link @yield('nav-dashboard-active')" href="{{ route('user.dashboard') }}">
                        Dashboard
                    </a>
                    <a class="dash-nav-link @yield('nav-history-active')" href="{{ route('user.conversion-history') }}">
                        Conversion History
                    </a>
                @endif

                <span class="dash-nav-section">General</span>
                <a class="dash-nav-link" href="{{ url('/') }}">Open Converter</a>
                {{-- My Profile: owner-only for now (user profile is a later task). --}}
                @if ($isOwner)
                    <a class="dash-nav-link @yield('nav-profile-active')" href="{{ route('owner.profile.edit') }}">My Profile</a>
                @else
                    <a class="dash-nav-link @yield('nav-profile-active')" href="{{ route('user.profile.edit') }}">My Profile</a>
                @endif
            </nav>

            <div class="dash-sidebar-foot">
                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <button class="dash-logout" type="submit">
                        <svg viewBox="0 0 20 20" fill="none" aria-hidden="true">
                            <path d="M13 14l4-4m0 0-4-4m4 4H7M9 4H6a2 2 0 0 0-2 2v8a2 2 0 0 0 2 2h3" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/>
                        </svg>
                        Log out
                    </button>
                </form>
            </div>
        </aside>

        {{-- ── Main column ─────────────────────────────────────────── --}}
        <div class="dash-main">
            <header class="dash-topbar">
                <button class="dash-menu-toggle" type="button" aria-label="Toggle navigation" onclick="document.getElementById('dash-sidebar').classList.toggle('is-open')">
                    <svg viewBox="0 0 20 20" fill="none" aria-hidden="true">
                        <path d="M3 5h14M3 10h14M3 15h14" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/>
                    </svg>
                </button>

                <div class="dash-topbar-title">@yield('topbar-title', 'Dashboard')</div>

                <div class="dash-userchip">
                    <div class="dash-userchip-info">
                        <span class="dash-userchip-name">{{ $authUser?->name }}</span>
                        <span class="dash-userchip-email">{{ $authUser?->email }}</span>
                    </div>
                    <span class="dash-role-badge {{ $isOwner ? 'is-owner' : 'is-user' }}">
                        {{ $isOwner ? 'Owner' : 'User' }}
                    </span>
                </div>
            </header>

            <main class="dash-content">
                @yield('content')
            </main>
        </div>
    </div>

    <script src="{{ asset('js/password-toggle.js') }}"></script>

    {{-- Logout confirmation (SweetAlert2, pinned; dashboard layout only) --}}
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11.14.5/dist/sweetalert2.all.min.js"></script>
    @include('partials.logout-confirm')
    {{-- Activate / Deactivate confirmation (delegated; covers any form[data-status-action]) --}}
    <script>
        (function () {
            if (window.__dlStatusConfirmBound) { return; }
            window.__dlStatusConfirmBound = true;

            var dialogs = {
                deactivate: {
                    title: 'Deactivate User?',
                    text: 'Are you sure you want to deactivate this user?',
                    icon: 'warning',
                    confirmButtonText: 'Yes, Deactivate',
                    confirmButtonColor: '#c0504d'
                },
                activate: {
                    title: 'Activate User?',
                    text: 'Are you sure you want to activate this user?',
                    icon: 'question',
                    confirmButtonText: 'Yes, Activate',
                    confirmButtonColor: '#3478f6'
                }
            };

            function lockStatusButtons() {
                Array.prototype.forEach.call(document.querySelectorAll('form[data-status-action] button'), function (b) {
                    b.disabled = true;
                });
            }

            function sendStatusForm(form) {
                form.dataset.statusConfirmed = '1';
                form.dataset.submitting = '1';
                lockStatusButtons();
                form.submit();
            }

            document.addEventListener('submit', function (event) {
                var form = event.target.closest ? event.target.closest('form[data-status-action]') : null;
                if (!form) { return; }
                if (form.dataset.statusConfirmed === '1' || form.dataset.submitting === '1') { return; }
                event.preventDefault();

                var cfg = dialogs[form.dataset.statusAction];
                if (!cfg) { return; }

                if (typeof window.Swal === 'undefined') {
                    if (window.confirm(cfg.text)) { sendStatusForm(form); }
                    return;
                }

                if (window.Swal.isVisible()) { return; }

                window.Swal.fire({
                    title: cfg.title,
                    text: cfg.text,
                    icon: cfg.icon,
                    showCancelButton: true,
                    confirmButtonText: cfg.confirmButtonText,
                    cancelButtonText: 'Cancel',
                    confirmButtonColor: cfg.confirmButtonColor,
                    cancelButtonColor: '#6b7280',
                    allowOutsideClick: true,
                    allowEscapeKey: true,
                    customClass: { popup: 'dl-swal' }
                }).then(function (result) {
                    if (!result.isConfirmed || form.dataset.submitting === '1') { return; }
                    sendStatusForm(form);
                });
            });

            window.addEventListener('pageshow', function () {
                Array.prototype.forEach.call(document.querySelectorAll('form[data-status-action]'), function (f) {
                    delete f.dataset.statusConfirmed;
                    delete f.dataset.submitting;
                    Array.prototype.forEach.call(f.querySelectorAll('button'), function (b) { b.disabled = false; });
                });
            });
        })();
    </script>
    {{-- Delete user confirmation (delegated; covers any form[data-delete-confirm]) --}}
    <script>
        (function () {
            if (window.__dlDeleteConfirmBound) { return; }
            window.__dlDeleteConfirmBound = true;

            var deleteText = 'Are you sure you want to delete this user? This action cannot be undone.';

            function sendDeleteForm(form, trigger) {
                form.dataset.deleteConfirmed = '1';
                form.dataset.submitting = '1';
                Array.prototype.forEach.call(document.querySelectorAll('form[data-delete-confirm] button'), function (b) {
                    b.disabled = true;
                });
                var btn = trigger || form.querySelector('button');
                if (btn) {
                    if (!btn.dataset.originalLabel) { btn.dataset.originalLabel = btn.textContent; }
                    btn.textContent = 'Deleting\u2026';
                    btn.setAttribute('aria-busy', 'true');
                }
                form.submit();
            }

            document.addEventListener('submit', function (event) {
                var form = event.target.closest ? event.target.closest('form[data-delete-confirm]') : null;
                if (!form) { return; }
                if (form.dataset.deleteConfirmed === '1' || form.dataset.submitting === '1') { return; }
                event.preventDefault();

                var trigger = event.submitter || null;

                if (typeof window.Swal === 'undefined') {
                    if (window.confirm(deleteText)) { sendDeleteForm(form, trigger); }
                    return;
                }

                if (window.Swal.isVisible()) { return; }

                window.Swal.fire({
                    title: 'Delete User?',
                    text: deleteText,
                    icon: 'warning',
                    showCancelButton: true,
                    focusCancel: true,
                    confirmButtonText: 'Yes, delete',
                    cancelButtonText: 'Cancel',
                    confirmButtonColor: '#c0504d',
                    cancelButtonColor: '#6b7280',
                    allowOutsideClick: true,
                    allowEscapeKey: true,
                    customClass: { popup: 'dl-swal' }
                }).then(function (result) {
                    if (!result.isConfirmed || form.dataset.submitting === '1') { return; }
                    sendDeleteForm(form, trigger);
                });
            });

            window.addEventListener('pageshow', function () {
                Array.prototype.forEach.call(document.querySelectorAll('form[data-delete-confirm]'), function (f) {
                    delete f.dataset.deleteConfirmed;
                    delete f.dataset.submitting;
                    Array.prototype.forEach.call(f.querySelectorAll('button'), function (b) {
                        b.disabled = false;
                        b.removeAttribute('aria-busy');
                        if (b.dataset.originalLabel) { b.textContent = b.dataset.originalLabel; }
                    });
                });
            });
        })();
    </script>
    <style>.swal2-popup.dl-swal{max-width:380px;border-radius:13px;font-family:inherit}</style>
</body>
</html>
