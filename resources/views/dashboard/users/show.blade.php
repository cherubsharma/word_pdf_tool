@extends('layouts.dashboard')

@section('title', 'User Details')
@section('topbar-title', 'User Details')
@section('nav-users-active', 'is-active')

@section('content')
    @php($roleName = $user->roles->pluck('name')->first())

    <div class="dash-welcome">
        <h1>{{ $user->name }}</h1>
        <p>Account details.</p>
    </div>

    <section class="dash-panel">
        <div class="dash-account-row">
            <span class="label">Name</span>
            <span class="value">{{ $user->name }}</span>
        </div>
        <div class="dash-account-row">
            <span class="label">Email</span>
            <span class="value">{{ $user->email }}</span>
        </div>
        <div class="dash-account-row">
            <span class="label">Role</span>
            <span class="value">
                <span class="dash-role-pill {{ $roleName === 'owner' ? 'is-owner' : 'is-user' }}">
                    {{ ucfirst($roleName ?? '—') }}
                </span>
            </span>
        </div>
        <div class="dash-account-row">
            <span class="label">Registered</span>
            <span class="value">{{ $user->created_at?->format('M j, Y g:i A') }}</span>
        </div>
        <div class="dash-account-row">
            <span class="label">Status</span>
            <span class="value">
                <span class="dash-status-pill {{ $user->is_active ? 'is-active' : 'is-inactive' }}">
                    {{ $user->is_active ? 'Active' : 'Inactive' }}
                </span>
            </span>
        </div>

        <div class="dash-actions dash-actions-foot">
            <a class="dash-btn" href="{{ route('owner.users.index') }}">&larr; Back to list</a>
        </div>
    </section>
@endsection
