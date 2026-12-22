@extends('layouts.dashboard')

@section('title', 'Owner Dashboard')
@section('topbar-title', 'Owner Dashboard')
@section('nav-dashboard-active', 'is-active')

@section('content')
    <div class="dash-welcome">
        <h1>Welcome back, {{ auth()->user()->name }}</h1>
        <p>Here's an overview of your DocuLite users and activity.</p>
    </div>

    {{-- ── Real statistics (live DB counts) ───────────────────────────── --}}
    <div class="dash-stats">
        <div class="dash-stat-card">
            <p class="dash-stat-label">Total registered users</p>
            <p class="dash-stat-value">{{ number_format($totalUsers) }}</p>
        </div>
        <div class="dash-stat-card">
            <p class="dash-stat-label">Owner accounts</p>
            <p class="dash-stat-value">{{ number_format($totalOwners) }}</p>
        </div>
        <div class="dash-stat-card">
            <p class="dash-stat-label">User accounts</p>
            <p class="dash-stat-value">{{ number_format($totalRegularUsers) }}</p>
        </div>
        <div class="dash-stat-card">
            <p class="dash-stat-label">New this month</p>
            <p class="dash-stat-value">{{ number_format($newThisMonth) }}</p>
        </div>
    </div>

    {{-- ── Recent registrations ───────────────────────────────────────── --}}
    <section class="dash-panel">
        <h2>Recent registrations</h2>
        <p class="dash-panel-sub">The most recently created accounts.</p>

        @if ($recentUsers->isEmpty())
            <div class="dash-empty">No users have registered yet.</div>
        @else
            <div class="dash-table-scroll">
            <table class="dash-table">
                <thead>
                    <tr>
                        <th>Name</th>
                        <th>Email</th>
                        <th>Role</th>
                        <th>Registered</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($recentUsers as $recent)
                        @php($roleName = $recent->roles->pluck('name')->first())
                        <tr>
                            <td>{{ $recent->name }}</td>
                            <td>{{ $recent->email }}</td>
                            <td>
                                <span class="dash-role-pill {{ $roleName === 'owner' ? 'is-owner' : 'is-user' }}">
                                    {{ ucfirst($roleName ?? '—') }}
                                </span>
                            </td>
                            <td>{{ $recent->created_at?->format('M j, Y g:i A') }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            </div>
        @endif
    </section>
@endsection
