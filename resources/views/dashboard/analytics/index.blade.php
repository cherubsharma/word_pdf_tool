@extends('layouts.dashboard')

@section('title', 'Analytics')
@section('topbar-title', 'Analytics')
@section('nav-analytics-active', 'is-active')

@php
    $rangeText = $range['start']->format('M j, Y') . ' – ' . $range['end']->format('M j, Y');
    $buckets   = $trend['buckets'];
    $n         = max(count($buckets), 1);
    $slot      = $trend['granularity'] === 'weekly' ? 44 : 28;
    $chartW    = max(560, $n * $slot + 60);
    $chartH    = 240;
    $plotH     = 180;
    $max       = max($trend['max'], 1);
@endphp

@section('content')
    <div class="dash-header-row">
        <div class="dash-welcome">
            <h1>Analytics</h1>
            <p>Usage insights from Conversion History. Only signed-in activity is tracked; guests are not recorded.</p>
        </div>
    </div>

    {{-- ── Filter ─────────────────────────────────────────────────────── --}}
    <section class="dash-panel an-filter-panel">
        @if ($errors->any())
            <div class="dash-flash is-error" role="alert">
                <strong>The date filter was not applied. Showing the default (Last 30 days).</strong>
                <ul>
                    @foreach ($errors->all() as $message)
                        <li>{{ $message }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <form class="dash-filter-row an-filter" method="GET" action="{{ route('owner.analytics') }}">
            <div class="dash-field">
                <label class="dash-label" for="an-range">Date range</label>
                <select class="dash-input" id="an-range" name="range">
                    @foreach ($presets as $key => $label)
                        <option value="{{ $key }}" @selected($range['key'] === $key)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="dash-field">
                <label class="dash-label" for="an-start">Start date (custom range)</label>
                <input class="dash-input" id="an-start" type="date" name="start_date"
                       max="{{ now()->format('Y-m-d') }}"
                       value="{{ old('start_date', $range['key'] === 'custom' ? $range['start']->format('Y-m-d') : '') }}">
            </div>
            <div class="dash-field">
                <label class="dash-label" for="an-end">End date (custom range)</label>
                <input class="dash-input" id="an-end" type="date" name="end_date"
                       max="{{ now()->format('Y-m-d') }}"
                       value="{{ old('end_date', $range['key'] === 'custom' ? $range['end']->format('Y-m-d') : '') }}">
            </div>
            <div class="dash-form-actions">
                <button class="dash-cta" type="submit">Apply</button>
                <a class="dash-btn" href="{{ route('owner.analytics') }}">Reset</a>
            </div>
        </form>
        <p class="an-note">Selected range: <strong>{{ $range['label'] }}</strong> ({{ $rangeText }}). Sections marked “Selected range” use these dates; the overview below is always all time.</p>
    </section>

    {{-- ── A. Overview (all time) ─────────────────────────────────────── --}}
    <section class="an-section" aria-labelledby="an-overview-h">
        <h2 id="an-overview-h" class="an-heading">Overview <span class="an-scope">All time</span></h2>
        <div class="dash-stats an-stats">
            <div class="dash-stat-card"><p class="dash-stat-label">Total conversions</p><p class="dash-stat-value">{{ number_format($overview['total']) }}</p></div>
            <div class="dash-stat-card"><p class="dash-stat-label">Completed</p><p class="dash-stat-value">{{ number_format($overview['completed']) }}</p></div>
            <div class="dash-stat-card"><p class="dash-stat-label">Failed</p><p class="dash-stat-value">{{ number_format($overview['failed']) }}</p></div>
            <div class="dash-stat-card"><p class="dash-stat-label">Pending</p><p class="dash-stat-value">{{ number_format($overview['pending']) }}</p></div>
            <div class="dash-stat-card"><p class="dash-stat-label">Processing</p><p class="dash-stat-value">{{ number_format($overview['processing']) }}</p></div>
            <div class="dash-stat-card">
                <p class="dash-stat-label">Success rate</p>
                <p class="dash-stat-value">{{ $overview['total'] > 0 ? rtrim(rtrim(number_format($overview['success_rate'], 1), '0'), '.') . '%' : 'N/A' }}</p>
            </div>
        </div>
        @if ($overview['total'] === 0)
            <div class="dash-empty">No conversions have been recorded yet.</div>
        @endif
        <p class="an-note">Success rate = completed ÷ total. “Pending” is a reserved status that no tool currently produces, so it is normally 0.</p>
    </section>

    {{-- ── B. Tool-wise ───────────────────────────────────────────────── --}}
    <section class="dash-panel an-section" aria-labelledby="an-tools-h">
        <h2 id="an-tools-h" class="an-heading">Tool-wise performance <span class="an-scope is-range">Selected range</span></h2>
        <div class="dash-table-scroll">
            <table class="dash-table">
                <thead>
                    <tr><th>Tool</th><th>Total</th><th>Completed</th><th>Failed</th><th>Success rate</th></tr>
                </thead>
                <tbody>
                    @foreach ($tools as $t)
                        <tr>
                            <td><span class="dash-tool-badge is-{{ str_replace('_', '-', $t['tool']) }}">{{ $t['label'] }}</span></td>
                            <td>{{ number_format($t['total']) }}</td>
                            <td>{{ number_format($t['completed']) }}</td>
                            <td>{{ number_format($t['failed']) }}</td>
                            <td>{{ $t['total'] > 0 ? rtrim(rtrim(number_format($t['success_rate'], 1), '0'), '.') . '%' : 'No data' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <p class="an-note">QR Generator usage is recorded from signed-in users when a QR code is generated and is always counted as completed, so its failed count is 0.</p>
    </section>

    {{-- ── C. Trends ──────────────────────────────────────────────────── --}}
    <section class="dash-panel an-section" aria-labelledby="an-trend-h">
        <h2 id="an-trend-h" class="an-heading">Conversion trends <span class="an-scope is-range">Selected range</span></h2>
        @if ($trend['total'] === 0)
            <div class="dash-empty">No completed or failed conversions in this date range.</div>
        @else
            <ul class="an-legend">
                <li><span class="an-swatch is-completed"></span> Completed</li>
                <li><span class="an-swatch is-failed"></span> Failed (hatched)</li>
                <li>{{ $trend['granularity'] === 'weekly' ? 'Grouped by week' : 'Grouped by day' }}</li>
            </ul>
            <div class="an-chart">
                <svg viewBox="0 0 {{ $chartW }} {{ $chartH }}" width="{{ $chartW }}" height="{{ $chartH }}" role="img" aria-labelledby="an-chart-t an-chart-d">
                    <title id="an-chart-t">Completed and failed conversions over time</title>
                    <desc id="an-chart-d">Grouped bar chart for {{ $rangeText }}, {{ $trend['granularity'] }}. The same values are listed in the table below.</desc>
                    <defs>
                        <pattern id="an-hatch" width="6" height="6" patternUnits="userSpaceOnUse" patternTransform="rotate(45)">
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
                            $showLabel = $n <= 16 || $i % (int) ceil($n / 12) === 0;
                        @endphp
                        <rect x="{{ $x }}" y="{{ 10 + $plotH - $hc }}" width="{{ $bw }}" height="{{ $hc }}" fill="#3478f6"><title>{{ $b['label'] }}: {{ $b['completed'] }} completed</title></rect>
                        <rect x="{{ $x + $bw }}" y="{{ 10 + $plotH - $hf }}" width="{{ $bw }}" height="{{ $hf }}" fill="url(#an-hatch)"><title>{{ $b['label'] }}: {{ $b['failed'] }} failed</title></rect>
                        @if ($showLabel)
                            <text x="{{ $x + $bw }}" y="{{ 10 + $plotH + 14 }}" text-anchor="middle" font-size="9" fill="#5b6b8a">{{ $b['label'] }}</text>
                        @endif
                    @endforeach
                </svg>
            </div>
            <div class="dash-table-scroll an-trend-table">
                <table class="dash-table">
                    <caption class="an-sr">Completed and failed conversions per {{ $trend['granularity'] === 'weekly' ? 'week' : 'day' }}</caption>
                    <thead><tr><th>{{ $trend['granularity'] === 'weekly' ? 'Week' : 'Date' }}</th><th>Completed</th><th>Failed</th></tr></thead>
                    <tbody>
                        @foreach ($buckets as $b)
                            <tr><td>{{ $b['label'] }}</td><td>{{ number_format($b['completed']) }}</td><td>{{ number_format($b['failed']) }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    {{-- ── D. Users ───────────────────────────────────────────────────── --}}
    <section class="dash-panel an-section" aria-labelledby="an-users-h">
        <h2 id="an-users-h" class="an-heading">Users</h2>
        <div class="dash-stats an-stats">
            <div class="dash-stat-card"><p class="dash-stat-label">Registered users <span class="an-scope">All time</span></p><p class="dash-stat-value">{{ number_format($users['registered']) }}</p></div>
            <div class="dash-stat-card"><p class="dash-stat-label">Active users <span class="an-scope">All time</span></p><p class="dash-stat-value">{{ number_format($users['active']) }}</p></div>
            <div class="dash-stat-card"><p class="dash-stat-label">Users with 1+ conversion <span class="an-scope is-range">Selected range</span></p><p class="dash-stat-value">{{ number_format($users['with_conversions']) }}</p></div>
        </div>

        <h3 class="an-subheading">Top 5 users by conversions <span class="an-scope is-range">Selected range</span></h3>
        @if ($topUsers->isEmpty())
            <div class="dash-empty">No user activity in this date range.</div>
        @else
            <div class="dash-table-scroll">
                <table class="dash-table">
                    <thead><tr><th>#</th><th>Name</th><th>Email</th><th>Conversions</th></tr></thead>
                    <tbody>
                        @foreach ($topUsers as $i => $u)
                            <tr>
                                <td>{{ $i + 1 }}</td>
                                <td>{{ $u->name }}</td>
                                <td>{{ $u->email }}</td>
                                <td>{{ number_format($u->conversions) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    {{-- ── E. Recent activity ─────────────────────────────────────────── --}}
    <section class="dash-panel an-section" aria-labelledby="an-recent-h">
        <h2 id="an-recent-h" class="an-heading">Recent conversion activity <span class="an-scope">Latest 10, not filtered</span></h2>
        @if ($recent->isEmpty())
            <div class="dash-empty">No conversion activity yet.</div>
        @else
            <div class="dash-table-scroll">
                <table class="dash-table">
                    <thead><tr><th>User</th><th>Tool</th><th>Status</th><th>Date / time</th></tr></thead>
                    <tbody>
                        @foreach ($recent as $row)
                            <tr>
                                <td>
                                    @if ($row->user)
                                        <div>{{ $row->user->name }}</div>
                                        <div class="dash-userchip-email">{{ $row->user->email }}</div>
                                    @else
                                        <span class="dash-self-note">Deleted user</span>
                                    @endif
                                </td>
                                <td><span class="dash-tool-badge is-{{ str_replace('_', '-', (string) $row->tool) }}">{{ $row->toolLabel() }}</span></td>
                                <td><span class="dash-status-pill {{ $row->status === 'completed' ? 'is-active' : 'is-inactive' }}">{{ ucfirst((string) $row->status) }}</span></td>
                                <td>{{ $row->created_at?->format('Y-m-d H:i') }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
@endsection
