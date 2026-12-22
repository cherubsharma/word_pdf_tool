@extends('layouts.dashboard')

@section('title', 'My Profile')
@section('topbar-title', 'My Profile')
@section('nav-profile-active', 'is-active')

@section('content')
    <div class="dash-welcome">
        <h1>My Profile</h1>
        <p>View and update your account information and password.</p>
    </div>

    {{-- ── Personal Information card ───────────────────────────────────── --}}
    <section class="dash-panel dash-form-panel">
        <h2>Personal Information</h2>
        <p class="dash-panel-sub">Update your name and email address.</p>

        @if (session('status'))
            <div class="dash-flash is-success" role="status">{{ session('status') }}</div>
        @endif

        <div class="dash-account-row">
            <span class="label">Member since</span>
            <span class="value">{{ $user->created_at?->format('M j, Y') }}</span>
        </div>

        <form id="profile-form" method="POST" action="{{ route('user.profile.update') }}" class="dash-form" style="margin-top:18px;">
            @csrf
            @method('PATCH')

            <div class="dash-field">
                <label class="dash-label" for="name">Full name</label>
                <input class="dash-input @error('name') is-invalid @enderror"
                       id="name" name="name" type="text" maxlength="255"
                       value="{{ old('name', $user->name) }}" autocomplete="name" required>
                @error('name') <span class="dash-field-error">{{ $message }}</span> @enderror
            </div>

            <div class="dash-field">
                <label class="dash-label" for="email">Email address</label>
                <input class="dash-input @error('email') is-invalid @enderror"
                       id="email" name="email" type="email" maxlength="255"
                       value="{{ old('email', $user->email) }}" autocomplete="email" required>
                @error('email') <span class="dash-field-error">{{ $message }}</span> @enderror
            </div>

            <div class="dash-form-actions">
                <button class="dash-cta" type="submit">Save Changes</button>
            </div>
        </form>
    </section>

    {{-- ── Change Password card ────────────────────────────────────────── --}}
    <section class="dash-panel dash-form-panel">
        <h2>Change Password</h2>
        <p class="dash-panel-sub">Choose a strong new password. You'll stay signed in.</p>

        @if (session('password_status'))
            <div class="dash-flash is-success" role="status">{{ session('password_status') }}</div>
        @endif

        <form id="password-form" method="POST" action="{{ route('user.profile.password') }}" class="dash-form">
            @csrf
            @method('PUT')

            <div class="dash-field">
                <label class="dash-label" for="current_password">Current password</label>
                <div class="password-field">
                    <input class="dash-input @error('current_password') is-invalid @enderror"
                           id="current_password" name="current_password" type="password"
                           autocomplete="current-password" required>
                    <x-password-toggle-button for="current_password" />
                </div>
                @error('current_password') <span class="dash-field-error">{{ $message }}</span> @enderror
            </div>

            <div class="dash-field">
                <label class="dash-label" for="password">New password</label>
                <div class="password-field">
                    <input class="dash-input @error('password') is-invalid @enderror"
                           id="password" name="password" type="password"
                           autocomplete="new-password" required>
                    <x-password-toggle-button for="password" />
                </div>
                @error('password') <span class="dash-field-error">{{ $message }}</span> @enderror
            </div>

            <div class="dash-field">
                <label class="dash-label" for="password_confirmation">Confirm new password</label>
                <div class="password-field">
                    <input class="dash-input"
                           id="password_confirmation" name="password_confirmation" type="password"
                           autocomplete="new-password" required>
                    <x-password-toggle-button for="password_confirmation" />
                </div>
            </div>

            <div class="dash-form-actions">
                <button class="dash-cta" type="submit">Save Changes</button>
            </div>
        </form>
    </section>

    {{-- ── Account Information (read-only) ─────────────────────────────── --}}
    <section class="dash-panel">
        <h2>Account Information</h2>
        <p class="dash-panel-sub">Your role and account status can't be changed here.</p>

        <div class="dash-account-row">
            <span class="label">Role</span>
            <span class="value"><span class="dash-role-pill is-user">User</span></span>
        </div>
        <div class="dash-account-row">
            <span class="label">Account status</span>
            <span class="value">Active</span>
        </div>
        <div class="dash-account-row">
            <span class="label">Member since</span>
            <span class="value">{{ $user->created_at?->format('M j, Y') }}</span>
        </div>

        <div class="ud-account-links">
            <a class="dash-btn" href="{{ route('user.conversion-history') }}">Conversion History</a>
        </div>
    </section>
@endsection
