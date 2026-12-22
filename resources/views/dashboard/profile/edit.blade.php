@extends('layouts.dashboard')

@section('title', 'My Profile')
@section('topbar-title', 'My Profile')
@section('nav-profile-active', 'is-active')

@section('content')
    <div class="dash-welcome">
        <h1>My Profile</h1>
        <p>View and update your account information and password.</p>
    </div>

    {{-- ── Profile Information card ────────────────────────────────────── --}}
    <section class="dash-panel dash-form-panel">
        <h2>Profile information</h2>
        <p class="dash-panel-sub">Update your name and email address.</p>

        @if (session('status'))
            <div class="dash-flash is-success">{{ session('status') }}</div>
        @endif

        {{-- Read-only account facts --}}
        <div class="dash-account-row">
            <span class="label">Role</span>
            <span class="value">
                <span class="dash-role-pill is-owner">Owner</span>
            </span>
        </div>
        <div class="dash-account-row">
            <span class="label">Member since</span>
            <span class="value">{{ $user->created_at?->format('M j, Y') }}</span>
        </div>
        <div class="dash-account-row">
            <span class="label">Last updated</span>
            <span class="value">{{ $user->updated_at?->format('M j, Y g:i A') }}</span>
        </div>

        <form id="profile-form" method="POST" action="{{ route('owner.profile.update') }}" class="dash-form" novalidate style="margin-top:18px;">
            @csrf
            @method('PATCH')

            <div class="dash-field">
                <label class="dash-label" for="name">Full name</label>
                <input class="dash-input @error('name') is-invalid @enderror"
                       id="name" name="name" type="text"
                       value="{{ old('name', $user->name) }}" autocomplete="name" required>
                @error('name') <span class="dash-field-error">{{ $message }}</span> @enderror
            </div>

            <div class="dash-field">
                <label class="dash-label" for="email">Email address</label>
                <input class="dash-input @error('email') is-invalid @enderror"
                       id="email" name="email" type="email"
                       value="{{ old('email', $user->email) }}" autocomplete="email" required>
                @error('email') <span class="dash-field-error">{{ $message }}</span> @enderror
            </div>

            <div class="dash-form-actions">
                <button class="dash-cta" type="submit">Save changes</button>
            </div>
        </form>
    </section>

    {{-- ── Change Password card ────────────────────────────────────────── --}}
    <section class="dash-panel dash-form-panel">
        <h2>Change password</h2>
        <p class="dash-panel-sub">Choose a strong new password. You'll stay signed in.</p>

        @if (session('password_status'))
            <div class="dash-flash is-success">{{ session('password_status') }}</div>
        @endif

        <form id="password-form" method="POST" action="{{ route('owner.profile.password') }}" class="dash-form" novalidate>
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
                <button class="dash-cta" type="submit">Update password</button>
            </div>
        </form>
    </section>

    {{-- jQuery + jQuery Validation (same CDN convention as the auth pages). --}}
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/jquery-validation@1.21.0/dist/jquery.validate.min.js"></script>
    <script>
        (function () {
            if (window.jQuery && jQuery.fn.validate) {
                var common = {
                    errorClass: 'is-invalid',
                    errorElement: 'span',
                    highlight: function (el) { jQuery(el).addClass('is-invalid'); },
                    unhighlight: function (el) { jQuery(el).removeClass('is-invalid'); },
                    errorPlacement: function (error, element) {
                        error.addClass('dash-field-error');
                        // place after the input or its wrapper
                        var wrap = element.closest('.password-field');
                        error.insertAfter(wrap.length ? wrap : element);
                    }
                };

                jQuery('#profile-form').validate(jQuery.extend({}, common, {
                    rules: {
                        name: { required: true, maxlength: 255 },
                        email: { required: true, email: true, maxlength: 255 }
                    },
                    messages: {
                        name: { required: 'Please enter your name.' },
                        email: { required: 'Please enter your email.', email: 'Please enter a valid email address.' }
                    }
                }));

                jQuery('#password-form').validate(jQuery.extend({}, common, {
                    rules: {
                        current_password: { required: true },
                        password: { required: true, minlength: 8 },
                        password_confirmation: { required: true, equalTo: '#password' }
                    },
                    messages: {
                        current_password: { required: 'Please enter your current password.' },
                        password: { required: 'Please choose a new password.', minlength: 'Password must be at least 8 characters.' },
                        password_confirmation: { required: 'Please confirm your new password.', equalTo: 'The passwords do not match.' }
                    }
                }));
            }
        })();
    </script>
@endsection
