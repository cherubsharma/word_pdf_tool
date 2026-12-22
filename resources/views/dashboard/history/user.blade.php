@extends('layouts.dashboard')

@section('title', 'Conversion History')
@section('topbar-title', 'Conversion History')
@section('nav-history-active', 'is-active')

@section('content')
    <div class="dash-header-row">
        <div class="dash-welcome">
            <h1>Your Conversion History</h1>
            <p>A record of your own conversions across the DocuLite tools.</p>
        </div>
    </div>

    {{-- ── Personal statistics ────────────────────────────────────────── --}}
    <section class="dash-stats">
        <div class="dash-stat-card">
            <p class="dash-stat-label">Total conversions</p>
            <p class="dash-stat-value">{{ number_format($stats['total']) }}</p>
        </div>
        <div class="dash-stat-card">
            <p class="dash-stat-label">Completed</p>
            <p class="dash-stat-value">{{ number_format($stats['completed']) }}</p>
        </div>
        <div class="dash-stat-card">
            <p class="dash-stat-label">Failed</p>
            <p class="dash-stat-value">{{ number_format($stats['failed']) }}</p>
        </div>
        <div class="dash-stat-card">
            <p class="dash-stat-label">QR codes</p>
            <p class="dash-stat-value">{{ number_format($stats['tools']['qr_generator']) }}</p>
        </div>
    </section>

    <section class="dash-stats">
        <div class="dash-stat-card">
            <p class="dash-stat-label">Word to PDF</p>
            <p class="dash-stat-value">{{ number_format($stats['tools']['word_to_pdf']) }}</p>
        </div>
        <div class="dash-stat-card">
            <p class="dash-stat-label">PDF to Word</p>
            <p class="dash-stat-value">{{ number_format($stats['tools']['pdf_to_word']) }}</p>
        </div>
        <div class="dash-stat-card">
            <p class="dash-stat-label">Image to PDF</p>
            <p class="dash-stat-value">{{ number_format($stats['tools']['image_to_pdf']) }}</p>
        </div>
        <div class="dash-stat-card">
            <p class="dash-stat-label">Total files</p>
            <p class="dash-stat-value">{{ number_format($stats['total']) }}</p>
        </div>
    </section>

    <section class="dash-panel">
        {{-- ── Filters (no user search — always your own records) ──────── --}}
        <form class="dash-filter-row" method="GET" action="{{ route('user.conversion-history') }}">
            <div class="dash-field">
                <label class="dash-label" for="filter-tool">Tool</label>
                <select class="dash-input" id="filter-tool" name="tool">
                    <option value="">All tools</option>
                    @foreach (\App\Models\ConversionHistory::TOOLS as $t)
                        <option value="{{ $t }}" @selected($tool === $t)>
                            {{ \App\Models\ConversionHistory::toolLabelFor($t) }}
                        </option>
                    @endforeach
                </select>
            </div>
            <div class="dash-field">
                <label class="dash-label" for="filter-status">Status</label>
                <select class="dash-input" id="filter-status" name="status">
                    <option value="">All statuses</option>
                    @foreach (\App\Models\ConversionHistory::STATUSES as $s)
                        <option value="{{ $s }}" @selected($status === $s)>{{ ucfirst($s) }}</option>
                    @endforeach
                </select>
            </div>
            <div class="dash-field">
                <label class="dash-label" for="filter-from">From</label>
                <input class="dash-input" id="filter-from" type="date" name="date_from" value="{{ $date_from }}">
            </div>
            <div class="dash-field">
                <label class="dash-label" for="filter-to">To</label>
                <input class="dash-input" id="filter-to" type="date" name="date_to" value="{{ $date_to }}">
            </div>
            <div class="dash-form-actions">
                <button class="dash-cta" type="submit">Filter</button>
                <a class="dash-btn" href="{{ route('user.conversion-history') }}">Clear</a>
            </div>
        </form>

        @if ($rows->isEmpty())
            <div class="dash-empty">You haven't converted anything yet.</div>
        @else
            <div class="dash-table-scroll">
                <table class="dash-table">
                    <thead>
                        <tr>
                            <th>Tool</th>
                            <th>Original file</th>
                            <th>Status</th>
                            <th>Date / time</th>
                            <th>Duration</th>
                            <th>Size</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr>
                                <td>
                                    <span class="dash-tool-badge is-{{ str_replace('_', '-', $row->tool) }}">
                                        {{ $row->toolLabel() }}
                                    </span>
                                </td>
                                <td>{{ $row->original_filename ?? '—' }}</td>
                                <td>
                                    <span class="dash-status-pill {{ $row->status === 'completed' ? 'is-active' : 'is-inactive' }}">
                                        {{ ucfirst($row->status) }}
                                    </span>
                                </td>
                                <td>{{ $row->created_at?->format('M j, Y g:i A') }}</td>
                                <td>{{ \App\Models\ConversionHistory::humanDuration($row->duration_ms) }}</td>
                                <td>{{ \App\Models\ConversionHistory::humanSize($row->output_size ?? $row->file_size) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <div class="dash-pagination">
                {{ $rows->links() }}
            </div>
        @endif
    </section>
@endsection
