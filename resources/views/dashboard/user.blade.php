@extends('layouts.dashboard')

@section('title', 'My Dashboard')
@section('topbar-title', 'My Dashboard')
@section('nav-dashboard-active', 'is-active')

@php
    $buckets = $trend['buckets'];
    $n       = max(count($buckets), 1);
    $slot    = 28;
    $chartW  = max(560, $n * $slot + 60);
    $chartH  = 240;
    $plotH   = 180;
    $max     = max($trend['max'], 1);
    $rangeText = $trend['start']->format('M j, Y') . ' – ' . $trend['end']->format('M j, Y');
@endphp

@section('content')
    @if (session('status'))
        <div class="dash-flash is-success" role="status">{{ session('status') }}</div>
    @endif

    <div class="dash-welcome">
        <h1>Welcome, {{ $user->name }}</h1>
        <p>Here is a summary of your DocuLite activity.</p>
    </div>

    {{-- ── Overview ───────────────────────────────────────────────────── --}}
    <section class="dash-stats" aria-label="Your conversion overview">
        <div class="dash-stat-card">
            <p class="dash-stat-label">Total conversions</p>
            <p class="dash-stat-value">{{ number_format($stats['total']) }}</p>
            @if ($stats['in_progress'] > 0)
                <p class="ud-sub">{{ number_format($stats['in_progress']) }} in progress</p>
            @endif
        </div>
        <div class="dash-stat-card">
            <p class="dash-stat-label">Successful</p>
            <p class="dash-stat-value">{{ number_format($stats['completed']) }}</p>
        </div>
        <div class="dash-stat-card">
            <p class="dash-stat-label">Failed</p>
            <p class="dash-stat-value">{{ number_format($stats['failed']) }}</p>
        </div>
        <div class="dash-stat-card">
            <p class="dash-stat-label">Success rate</p>
            <p class="dash-stat-value">{{ $stats['total'] > 0 ? rtrim(rtrim(number_format($stats['success_rate'], 1), '0'), '.') . '%' : 'N/A' }}</p>
            <p class="ud-sub">Successful ÷ total</p>
        </div>
    </section>

    {{-- ── Quick access ───────────────────────────────────────────────── --}}
    <section class="dash-panel ud-section" aria-labelledby="ud-tools-h">
        <h2 id="ud-tools-h">Quick access</h2>
        <p class="dash-panel-sub">Open a tool in the converter.</p>
        <div class="ud-tools">
            @foreach ($tools as $tool)
                <a class="ud-tool-card" href="{{ url('/') }}#{{ $tool['tab'] }}">
                    <span class="dash-tool-badge is-{{ str_replace('_', '-', $tool['key']) }}">{{ $tool['label'] }}</span>
                    <span class="ud-tool-desc">{{ $tool['desc'] }}</span>
                </a>
            @endforeach
        </div>
    </section>

    {{-- ── Recent activity + usage ────────────────────────────────────── --}}
    <div class="ud-split ud-section">
        <section class="dash-panel" aria-labelledby="ud-recent-h">
            <h2 id="ud-recent-h">Recent activity</h2>
            <p class="dash-panel-sub">Your latest conversions (UTC).</p>
            @if ($recent->isEmpty())
                <div class="dash-empty">No conversions yet. Open a tool to get started.</div>
            @else
                <div class="dash-table-scroll">
                    <table class="dash-table">
                        <thead><tr><th>Tool</th><th>Status</th><th>Date / time</th></tr></thead>
                        <tbody>
                            @foreach ($recent as $row)
                                <tr>
                                    <td><span class="dash-tool-badge is-{{ str_replace('_', '-', (string) $row->tool) }}">{{ $row->toolLabel() }}</span></td>
                                    <td><span class="dash-status-pill {{ $row->status === 'completed' ? 'is-active' : 'is-inactive' }}">{{ ucfirst((string) $row->status) }}</span></td>
                                    <td>{{ $row->created_at?->format('Y-m-d H:i') }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
            <p class="an-note"><a href="{{ route('user.conversion-history') }}">View full conversion history →</a></p>
        </section>

        <section class="dash-panel" aria-labelledby="ud-usage-h">
            <h2 id="ud-usage-h">Usage, last 30 days</h2>
            <p class="dash-panel-sub">{{ $rangeText }} (UTC), grouped by day.</p>
            @if ($trend['total'] === 0)
                <div class="dash-empty">No completed or failed conversions in the last 30 days.</div>
            @else
                <ul class="an-legend">
                    <li><span class="an-swatch is-completed"></span> Completed</li>
                    <li><span class="an-swatch is-failed"></span> Failed (hatched)</li>
                </ul>
                <div class="an-chart">
                    <svg viewBox="0 0 {{ $chartW }} {{ $chartH }}" width="{{ $chartW }}" height="{{ $chartH }}" role="img" aria-labelledby="ud-chart-t ud-chart-d">
                        <title id="ud-chart-t">Your completed and failed conversions per day</title>
                        <desc id="ud-chart-d">Grouped bar chart for {{ $rangeText }}. The same values are listed in the table below.</desc>
                        <defs>
                            <pattern id="ud-hatch" width="6" height="6" patternUnits="userSpaceOnUse" patternTransform="rotate(45)">
                                <rect width="6" height="6" fill="#d64545"/>
                                <rect width="3" height="6" fill="#ffffff" fill-opacity="0.45"/>
                            </pattern>
                        </defs>
                        <line x1="40" y1="{{ 10 + $plotH }}" x2="{{ $chartW }}" y2="{{ 10 + $plotH }}" stroke="#c9d3e6"/>
                        <text x="36" y="18" text-anchor="end" font-size="10" fill="#5b6b8a">{{ $max }}</text>
                        <text x="36" y="{{ 10 + $plotH }}" text-anchor="end" font-size="10" fill="#5b6b8a">0</text>
                        @foreach ($buckets as $i => $b)
                            @php
                                $x  = 44 + $i * $slot;
                                $bw = ($slot - 6) / 2;
                                $hc = (int) round($b['completed'] / $max * $plotH);
                                $hf = (int) round($b['failed'] / $max * $plotH);
                                $showLabel = $i % 3 === 0;
                            @endphp
                            <rect x="{{ $x }}" y="{{ 10 + $plotH - $hc }}" width="{{ $bw }}" height="{{ $hc }}" fill="#3478f6"><title>{{ $b['label'] }}: {{ $b['completed'] }} completed</title></rect>
                            <rect x="{{ $x + $bw }}" y="{{ 10 + $plotH - $hf }}" width="{{ $bw }}" height="{{ $hf }}" fill="url(#ud-hatch)"><title>{{ $b['label'] }}: {{ $b['failed'] }} failed</title></rect>
                            @if ($showLabel)
                                <text x="{{ $x + $bw }}" y="{{ 10 + $plotH + 14 }}" text-anchor="middle" font-size="9" fill="#5b6b8a">{{ $b['label'] }}</text>
                            @endif
                        @endforeach
                    </svg>
                </div>
                <div class="dash-table-scroll an-trend-table">
                    <table class="dash-table">
                        <caption class="an-sr">Your completed and failed conversions per day</caption>
                        <thead><tr><th>Date</th><th>Completed</th><th>Failed</th></tr></thead>
                        <tbody>
                            @foreach ($buckets as $b)
                                <tr><td>{{ $b['label'] }}</td><td>{{ number_format($b['completed']) }}</td><td>{{ number_format($b['failed']) }}</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>
    </div>

    {{-- ── Account (only the authenticated user's own data) ───────────── --}}
    <section class="dash-panel ud-section" aria-labelledby="ud-account-h">
        <h2 id="ud-account-h">Your account</h2>
        <p class="dash-panel-sub">Your personal account details.</p>

        <div class="dash-account-row">
            <span class="label">Name</span>
            <span class="value">{{ $user->name }}</span>
        </div>
        <div class="dash-account-row">
            <span class="label">Email</span>
            <span class="value">{{ $user->email }}</span>
        </div>
        <div class="dash-account-row">
            <span class="label">Member since</span>
            <span class="value">{{ $user->created_at?->format('M j, Y') }}</span>
        </div>

        <div class="ud-account-links">
            <a class="dash-btn" href="{{ route('user.profile.edit') }}">My Profile</a>
            <a class="dash-btn" href="{{ route('user.conversion-history') }}">Conversion History</a>
        </div>
    </section>
@endsection
