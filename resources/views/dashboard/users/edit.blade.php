@extends('layouts.dashboard')

@section('title', 'Edit User')
@section('topbar-title', 'Edit User')
@section('nav-users-active', 'is-active')

@section('content')
    <div class="dash-welcome">
        <h1>Edit User</h1>
        <p>Update this account's name and email. Leave the password fields blank to keep the current password.</p>
    </div>

    @if ($errors->any())
        <div class="dash-flash is-error">
            <strong>Please fix the following:</strong>
            <ul style="margin:6px 0 0; padding-left:18px;">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <section class="dash-panel dash-form-panel">
        <form id="user-edit-form" method="POST" action="{{ route('owner.users.update', $user) }}" class="dash-form" novalidate>
            @csrf
            @method('PUT')

            <div class="dash-field">
                <label class="dash-label" for="name">Full name</label>
                <input class="dash-input @error('name') is-invalid @enderror"
                       id="name" name="name" type="text"
                       value="{{ old('name', $user->name) }}" autocomplete="name" required autofocus>
                @error('name') <span class="dash-field-error" data-server-error>{{ $message }}</span> @enderror
            </div>

            <div class="dash-field">
                <label class="dash-label" for="email">Email address</label>
                <input class="dash-input @error('email') is-invalid @enderror"
                       id="email" name="email" type="email"
                       value="{{ old('email', $user->email) }}" autocomplete="email" required>
                @error('email') <span class="dash-field-error" data-server-error>{{ $message }}</span> @enderror
            </div>

            <div class="dash-form-divider">
                <span>Change password (optional)</span>
            </div>

            <div class="dash-field">
                <label class="dash-label" for="password">New password</label>
                <div class="password-field">
                    <input class="dash-input @error('password') is-invalid @enderror"
                           id="password" name="password" type="password"
                           autocomplete="new-password"
                           placeholder="Leave blank to keep current password">
                    <x-password-toggle-button for="password" />
                </div>
                @error('password') <span class="dash-field-error" data-server-error>{{ $message }}</span> @enderror
            </div>

            <div class="dash-field">
                <label class="dash-label" for="password_confirmation">Confirm new password</label>
                <div class="password-field">
                    <input class="dash-input @error('password_confirmation') is-invalid @enderror"
                           id="password_confirmation" name="password_confirmation" type="password"
                           autocomplete="new-password"
                           placeholder="Leave blank to keep current password">
                    <x-password-toggle-button for="password_confirmation" />
                </div>
                @error('password_confirmation') <span class="dash-field-error" data-server-error>{{ $message }}</span> @enderror
            </div>

            <div class="dash-form-actions">
                <button class="dash-cta" type="submit">Save changes</button>
                <a class="dash-btn" href="{{ route('owner.users.index') }}">Cancel</a>
            </div>
        </form>
    </section>

    {{-- jQuery + jQuery Validation (same CDN convention as the profile/settings pages). --}}
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/jquery-validation@1.21.0/dist/jquery.validate.min.js"></script>
    <script>
        (function () {
            // UX only: Laravel validation stays authoritative. Fail open if the library did not load.
            if (!(window.jQuery && jQuery.fn.validate)) { return; }

            jQuery('#user-edit-form').validate({
                errorClass: 'is-invalid',
                errorElement: 'span',
                // Validate every field in one pass; do not stop at the first error.
                focusInvalid: false,
                highlight: function (el) { jQuery(el).addClass('is-invalid'); },
                unhighlight: function (el) {
                    jQuery(el).removeClass('is-invalid');
                    // Drop a server-rendered message once the field is valid.
                    jQuery(el).closest('.dash-field').find('[data-server-error]').remove();
                },
                errorPlacement: function (error, element) {
                    error.addClass('dash-field-error');
                    // One message per field: replace any server-rendered one.
                    element.closest('.dash-field').find('[data-server-error]').remove();
                    var wrap = element.closest('.password-field');
                    error.insertAfter(wrap.length ? wrap : element);
                },
                invalidHandler: function (event, validator) {
                    var first = validator.errorList[0];
                    if (first && first.element) { first.element.focus(); }
                },
                // Duplicate-submit guard; submits natively so values are untouched.
                submitHandler: function (form) {
                    if (form.getAttribute('data-submitting') === '1') { return; }
                    form.setAttribute('data-submitting', '1');
                    var btn = form.querySelector('button[type="submit"]');
                    if (btn) { btn.disabled = true; btn.setAttribute('aria-busy', 'true'); }
                    form.submit();
                },
                rules: {
                    name: { required: true, maxlength: 255 },
                    email: { required: true, email: true, maxlength: 255 },
                    // Optional: only checked when a new password is typed.
                    password: { minlength: 8 },
                    password_confirmation: {
                        required: function () { return jQuery('#password').val() !== ''; },
                        equalTo: '#password'
                    }
                },
                messages: {
                    name: { required: 'Please enter the full name.' },
                    email: {
                        required: 'Please enter an email address.',
                        email: 'Please enter a valid email address.'
                    },
                    password: { minlength: 'Password must be at least 8 characters.' },
                    password_confirmation: {
                        required: 'Please confirm the new password.',
                        equalTo: 'The passwords do not match.'
                    }
                }
            });

            // Re-enable the button if the page is restored from the bfcache.
            window.addEventListener('pageshow', function (e) {
                if (!e.persisted) { return; }
                var f = document.getElementById('user-edit-form');
                f.removeAttribute('data-submitting');
                var b = f.querySelector('button[type="submit"]');
                if (b) { b.disabled = false; b.removeAttribute('aria-busy'); }
            });
        })();
    </script>
@endsection
