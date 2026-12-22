/* Shared password visibility toggle. Idempotent: safe if included or run twice. */
(function () {
    'use strict';

    function bind(btn) {
        if (btn.hasAttribute('data-pw-toggle-bound')) { return; }
        var id = btn.getAttribute('aria-controls') || btn.getAttribute('data-pw-toggle');
        var input = id ? document.getElementById(id) : null;
        if (!input) {
            var wrap = btn.closest('.password-field');
            input = wrap ? wrap.querySelector('input') : null;
        }
        if (!input) { return; }
        btn.setAttribute('data-pw-toggle-bound', '1');
        btn.addEventListener('click', function () {
            var show = input.type === 'password';
            input.type = show ? 'text' : 'password';
            btn.setAttribute('aria-pressed', show ? 'true' : 'false');
            btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
            var eye = btn.querySelector('.pw-icon--show');
            var eyeOff = btn.querySelector('.pw-icon--hide');
            if (eye) { eye.hidden = show; }
            if (eyeOff) { eyeOff.hidden = !show; }
        });
    }

    function init() {
        document.querySelectorAll('[data-pw-toggle]').forEach(bind);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
