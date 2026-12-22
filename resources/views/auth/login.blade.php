@extends('layouts.auth')

@section('title', 'Sign in')
@section('heading', 'Welcome back')
@section('subheading', 'Sign in to your DocuLite account.')

@section('content')
    <!-- @if ($errors->any())
        <div class="auth-alert auth-alert--error" role="alert">
            <ul>
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif -->

    <form id="login-form" class="auth-form" method="POST" action="{{ route('login') }}" novalidate>
        @csrf

        <div class="auth-field">
            <label class="auth-label" for="email">Email address</label>
            <input
                class="auth-input @error('email') input-error @enderror"
                id="email" name="email" type="email" autocapitalize="none" spellcheck="false"
                value="{{ old('email') }}"
                autocomplete="email" required autofocus>
            @error('email') <span class="auth-error">{{ $message }}</span> @enderror
        </div>

        <div class="auth-field">
            <label class="auth-label" for="password">Password</label>
            <div class="password-field">
                <input
                    class="auth-input @error('password') input-error @enderror"
                    id="password" name="password" type="password"
                    autocomplete="current-password" required>
                <x-password-toggle-button for="password" />
            </div>
            @error('password') <span class="auth-error">{{ $message }}</span> @enderror
        </div>

        <div class="auth-row-between">
            <label class="auth-checkbox" for="remember">
                <input id="remember" name="remember" type="checkbox" value="1">
                Remember me
            </label>
        </div>

        <button class="auth-submit" type="submit">Sign in</button>
    </form>

    <p class="auth-foot">
        Don't have an account?
        <a class="auth-link" href="{{ route('register') }}">Create one</a>
    </p>
@endsection

