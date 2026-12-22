<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#ffffff">
    <title>@yield('title', 'Account') — DocuLite</title>
    <meta name="csrf-token" content="{{ csrf_token() }}">

    {{-- Reuse the converter's design system, loaded the same conditional way welcome.blade.php does. --}}
    @if (file_exists(public_path('build/manifest.json')) || file_exists(public_path('hot')))
        @vite(['resources/css/app.css'])
    @else
        <link rel="stylesheet" href="{{ asset('css/app.css') }}">
    @endif
    <link rel="stylesheet" href="{{ asset('css/auth.css') }}">
</head>
<body class="auth-body">
    <header class="site-header">
        <div class="header-inner">
            <a class="brand" href="{{ url('/') }}" aria-label="DocuLite home">
                <span class="brand-mark" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none">
                        <path d="M7 3.75h7l4.25 4.5v12H7a2 2 0 0 1-2-2v-12a2.5 2.5 0 0 1 2-2.5Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"/>
                        <path d="M14 4v4.5h4M8.5 13h6M8.5 16.5h6" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/>
                    </svg>
                </span>
                <span>doculite</span>
            </a>
            <a class="header-link" href="{{ url('/') }}">Back to tools <span aria-hidden="true">↗</span></a>
        </div>
    </header>

    <main class="auth-main">
        <div class="auth-card">
            <div class="auth-card-head">
                <h1 class="auth-title">@yield('heading')</h1>
                <p class="auth-subtitle">@yield('subheading')</p>
            </div>

            @if (session('status'))
                <div class="auth-alert auth-alert--success" role="status">
                    {{ session('status') }}
                </div>
            @endif

            @yield('content')
        </div>
    </main>

    {{-- jQuery + jQuery Validation via CDN (single jQuery version), then our wiring. --}}
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/jquery-validation@1.21.0/dist/jquery.validate.min.js"></script>
    <script src="{{ asset('js/auth.js') }}"></script>
    <script src="{{ asset('js/password-toggle.js') }}"></script>
    @yield('scripts')
</body>
</html>
