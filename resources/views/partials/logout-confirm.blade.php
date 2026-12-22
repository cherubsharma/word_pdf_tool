    <script>
        (function () {
            var message = 'You will be logged out of your DocuLite account.';
            var logoutUrl = '{{ route('logout') }}';
            var forms = Array.prototype.filter.call(document.querySelectorAll('form'), function (f) {
                return f.getAttribute('action') === logoutUrl;
            });

            forms.forEach(function (form) {
                if (form.dataset.logoutBound === '1') { return; }
                form.dataset.logoutBound = '1';

                form.addEventListener('submit', function (event) {
                    if (form.dataset.logoutConfirmed === '1') { return; }
                    event.preventDefault();

                    if (typeof window.Swal === 'undefined') {
                        if (window.confirm(message)) {
                            form.dataset.logoutConfirmed = '1';
                            form.submit();
                        }
                        return;
                    }

                    if (window.Swal.isVisible()) { return; }

                    window.Swal.fire({
                        title: 'Are you sure?',
                        text: message,
                        icon: 'question',
                        showCancelButton: true,
                        confirmButtonText: 'Yes, log out',
                        cancelButtonText: 'Cancel',
                        confirmButtonColor: '#3478f6',
                        cancelButtonColor: '#6b7280',
                        allowOutsideClick: true,
                        allowEscapeKey: true,
                        customClass: { popup: 'dl-swal' }
                    }).then(function (result) {
                        if (!result.isConfirmed || form.dataset.logoutConfirmed === '1') { return; }
                        form.dataset.logoutConfirmed = '1';
                        var btn = form.querySelector('button');
                        if (btn) { btn.disabled = true; }
                        form.submit();
                    });
                });
            });
        })();
    </script>
