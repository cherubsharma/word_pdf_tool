/* Client-side validation for the auth forms using jQuery Validation.
 *
 * This is a UX enhancement only. Laravel's server-side validation in the
 * FormRequest classes remains authoritative; these rules simply give instant
 * feedback and mirror (a subset of) the server rules. CSRF tokens and normal
 * form submission are untouched.
 */
(function () {
    'use strict';

    if (typeof window.jQuery === 'undefined' || typeof window.jQuery.fn.validate === 'undefined') {
        // Validation library failed to load (e.g. offline) — the form still
        // submits and the server validates. Fail open, not closed.
        return;
    }

    var $ = window.jQuery;

    $(function () {
        // Show the error message inside the field's container, and mark input.
        var common = {
            errorClass: 'error',
            errorElement: 'span',
            highlight: function (element) {
                $(element).addClass('input-error');
            },
            unhighlight: function (element) {
                $(element).removeClass('input-error');
                // Drop a server-rendered message once the field is valid.
                $(element).closest('.auth-field').find('[data-server-error]').remove();
            },
            // Run every rule on every field at once; never stop at the first.
            focusInvalid: false,
            // Duplicate-submit guard. Validation has already passed here; we
            // disable the button AFTER reading the form and then submit it
            // natively (a normal, non-AJAX POST). Password values are untouched.
            submitHandler: function (form) {
                if (form.getAttribute('data-submitting') === '1') { return; }
                form.setAttribute('data-submitting', '1');
                var btn = form.querySelector('button[type="submit"]');
                if (btn) {
                    btn.disabled = true;
                    btn.setAttribute('aria-busy', 'true');
                    var txt = btn.getAttribute('data-processing-text');
                    if (txt) {
                        btn.setAttribute('data-original-text', btn.textContent);
                        btn.textContent = txt;
                    }
                }
                form.submit();
            },
            errorPlacement: function (error, element) {
                error.addClass('auth-error');
                // One message per field: replace any server-rendered one.
                element.closest('.auth-field').find('[data-server-error]').remove();
                var wrap = element.closest('.password-field');
                error.insertAfter(wrap.length ? wrap : element);
            }
        };

        // Convenience only (server is authoritative): trim + lowercase the
        // email when the user leaves the field. Passwords are never touched.
        $('#register-form #email, #login-form #email').on('blur', function () {
            var v = this.value;
            var n = $.trim(v).toLowerCase();
            if (n !== v) { this.value = n; }
        });

        // Re-enable the button if the page is restored from the bfcache.
        window.addEventListener('pageshow', function (e) {
            if (!e.persisted) { return; }
            $('form[data-submitting]').removeAttr('data-submitting').find('button[type="submit"]').each(function () {
                var orig = this.getAttribute('data-original-text');
                if (orig) { this.textContent = orig; }
                this.disabled = false;
                this.removeAttribute('aria-busy');
            });
        });

        // ── Registration ────────────────────────────────────────────────
        $('#register-form').validate($.extend({}, common, {
            rules: {
                name: { required: true, maxlength: 255 },
                email: { required: true, email: true, maxlength: 255 },
                password: { required: true, minlength: 8 },
                password_confirmation: { required: true, equalTo: '#password' }
            },
            messages: {
                name: { required: 'Please enter your full name.' },
                email: {
                    required: 'Please enter your email address.',
                    email: 'Please enter a valid email address.'
                },
                password: {
                    required: 'Please choose a password.',
                    minlength: 'Password must be at least 8 characters.'
                },
                password_confirmation: {
                    required: 'Please confirm your password.',
                    equalTo: 'The passwords do not match.'
                }
            }
        }));

        // ── Login ───────────────────────────────────────────────────────
        $('#login-form').validate($.extend({}, common, {
            rules: {
                email: { required: true, email: true },
                password: { required: true }
            },
            messages: {
                email: {
                    required: 'Please enter your email address.',
                    email: 'Please enter a valid email address.'
                },
                password: { required: 'Please enter your password.' }
            }
        }));
    });
})();
