@extends('layouts.auth')

@section('title', 'Create account')
@section('heading', 'Create your account')
@section('subheading', 'Join DocuLite to manage your document tools.')

@section('content')
    @if ($errors->any())
        <div class="auth-alert auth-alert--error" role="alert">
            <strong>Please fix the following:</strong>
            <ul>
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <form id="register-form" class="auth-form" method="POST" action="{{ route('register') }}" novalidate>
        @csrf

        <div class="auth-field">
            <label class="auth-label" for="name">Full name</label>
            <input
                class="auth-input @error('name') input-error @enderror"
                id="name" name="name" type="text"
                value="{{ old('name') }}"
                autocomplete="name" required autofocus>
            @error('name') <span class="auth-error" data-server-error>{{ $message }}</span> @enderror
        </div>

        <div class="auth-field">
            <label class="auth-label" for="email">Email address</label>
            <input
                class="auth-input @error('email') input-error @enderror"
                id="email" name="email" type="email"
                value="{{ old('email') }}"
                autocomplete="email" autocapitalize="none" spellcheck="false" required>
            @error('email') <span class="auth-error" data-server-error>{{ $message }}</span> @enderror
        </div>

        <div class="auth-field">
            <label class="auth-label" for="password">Password</label>
            <div class="password-field">
                <input
                    class="auth-input @error('password') input-error @enderror"
                    id="password" name="password" type="password"
                    autocomplete="new-password" required>
                <x-password-toggle-button for="password" />
            </div>
            @error('password') <span class="auth-error" data-server-error>{{ $message }}</span> @enderror
        </div>

        <div class="auth-field">
            <label class="auth-label" for="password_confirmation">Confirm password</label>
            <div class="password-field">
                <input
                    class="auth-input @error('password_confirmation') input-error @enderror"
                    id="password_confirmation" name="password_confirmation" type="password"
                    autocomplete="new-password" required>
                <x-password-toggle-button for="password_confirmation" />
            </div>
            @error('password_confirmation') <span class="auth-error" data-server-error>{{ $message }}</span> @enderror
        </div>

        <button class="auth-submit" type="submit" data-processing-text="Creating account…">Create account</button>
    </form>

    <p class="auth-foot">
        Already have an account?
        <a class="auth-link" href="{{ route('login') }}">Sign in</a>
    </p>
@endsection
