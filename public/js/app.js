(() => {
    // ═══════════════════════════════════════════════════════════════════════
    // SHARED UTILITIES
    // ═══════════════════════════════════════════════════════════════════════

    const formatBytes = (bytes) => {
        if (bytes === 0) return '0 Bytes';
        const k = 1024;
        const sizes = ['Bytes', 'KB', 'MB', 'GB'];
        const i = Math.floor(Math.log(bytes) / Math.log(k));
        return parseFloat((bytes / Math.pow(k, i)).toFixed(1)) + ' ' + sizes[i];
    };

    const getCsrfToken = () => {
        const metaTag = document.querySelector('meta[name="csrf-token"]');
        return metaTag ? metaTag.getAttribute('content') : '';
    };

    // Guest / login handling. The server enforces access; this is UX only.
    const toolsRoot   = document.getElementById('tools');
    const isGuest     = !!toolsRoot && toolsRoot.dataset.isGuest === '1';
    const loginUrl    = (toolsRoot && toolsRoot.dataset.loginUrl) || '/login';
    const qrEntryUrl  = (toolsRoot && toolsRoot.dataset.qrEntryUrl) || loginUrl;

    // Guests are sent through /qr-generator, which redirects to login and
    // remembers the destination.
    const promptQrLogin = () => {
        if (typeof Swal !== 'undefined') {
            Swal.fire({
                icon: 'info',
                title: 'Login Required',
                text: 'Please log in to use the QR Code Generator.',
                showCancelButton: true,
                confirmButtonText: 'Log in',
                confirmButtonColor: '#2563eb',
            }).then((r) => { if (r.isConfirmed) window.location.href = qrEntryUrl; });
        } else {
            window.location.href = qrEntryUrl;
        }
    };

    // Shown for converter responses flagged login_required (page limit).
    // The inline error card still displays the message; this adds a Log in
    // action. Always uses the DOM login URL, never one from the response.
    const showLoginRequired = (errorData) => {
        if (!errorData || errorData.login_required !== true) return;
        if (typeof Swal === 'undefined') return;
        Swal.fire({
            icon: 'info',
            title: 'Login Required',
            text: errorData.message || 'Please log in to convert larger documents.',
            showCancelButton: true,
            confirmButtonText: 'Log in',
            confirmButtonColor: '#2563eb',
        }).then((r) => { if (r.isConfirmed) window.location.href = loginUrl; });
    };

    // ═══════════════════════════════════════════════════════════════════════
    // TAB SWITCHER  (handles all three tabs)
    // ═══════════════════════════════════════════════════════════════════════

    const tabs    = document.querySelectorAll('.tool-tab');
    const panels  = document.querySelectorAll('.tool-panel');

    tabs.forEach((tab) => {
        tab.addEventListener('click', () => {
            if (tab.getAttribute('data-requires-login') === '1') {
                promptQrLogin();
                return;
            }
            tabs.forEach((t) => {
                t.classList.remove('tool-tab--active');
                t.setAttribute('aria-selected', 'false');
            });
            panels.forEach((p) => p.classList.add('hidden'));

            tab.classList.add('tool-tab--active');
            tab.setAttribute('aria-selected', 'true');
            const target = document.getElementById(tab.getAttribute('aria-controls'));
            if (target) target.classList.remove('hidden');
        });
    });

    // Deep link (e.g. /#pdf-to-word from the User Dashboard Quick Access):
    // strict allow-list; the raw hash is only compared, never used as a selector.
    const TAB_HASH_ALLOWLIST = ['word-to-pdf', 'pdf-to-word', 'image-to-pdf', 'qr-generator'];
    const openTabFromHash = () => {
        const wanted = (window.location.hash || '').replace(/^#/, '');
        if (TAB_HASH_ALLOWLIST.indexOf(wanted) === -1) return;
        if (wanted === 'qr-generator' && isGuest) {
            window.location.replace(qrEntryUrl);
            return;
        }
        const match = Array.from(tabs).find((t) => t.getAttribute('data-tab') === wanted);
        if (!match) return;
        match.click(); // same code path as a user click
        const toolsSection = document.getElementById('tools');
        if (toolsSection && toolsSection.scrollIntoView) toolsSection.scrollIntoView();
    };
    openTabFromHash();
    window.addEventListener('hashchange', openTabFromHash);

    // ═══════════════════════════════════════════════════════════════════════
    // PANEL 1 — WORD → PDF  (original logic, unchanged)
    // ═══════════════════════════════════════════════════════════════════════

    const fileInput          = document.querySelector('#file-input');
    const dropZone           = document.querySelector('#drop-zone');
    const chooseButton       = document.querySelector('#choose-button');
    const fileStatus         = document.querySelector('#file-status');

    const selectedCard       = document.querySelector('#selected-card');
    const selectedFilename   = document.querySelector('#selected-filename');
    const selectedFilesize   = document.querySelector('#selected-filesize');
    const convertButton      = document.querySelector('#convert-button');
    const changeFileButton   = document.querySelector('#change-file-button');

    const convertingCard     = document.querySelector('#converting-card');
    const successCard        = document.querySelector('#success-card');
    const successFilename    = document.querySelector('#success-filename');
    const downloadLink       = document.querySelector('#download-link');
    const convertAnotherButton = document.querySelector('#convert-another-button');

    const errorCard          = document.querySelector('#error-card');
    const errorTitle         = document.querySelector('#error-title');
    const errorMessage       = document.querySelector('#error-message');
    const errorInstructions  = document.querySelector('#error-instructions');
    const instructionsList   = document.querySelector('#instructions-list');
    const tryAgainButton     = document.querySelector('#try-again-button');

    if (fileInput && dropZone && chooseButton) {
        let currentFile    = null;
        let activeBlobUrl  = null;
        const MAX_FILE_SIZE = 25 * 1024 * 1024;

        const setStatusLive = (msg) => {
            if (fileStatus) fileStatus.textContent = msg;
        };

        const showView = (view) => {
            dropZone.classList.add('hidden');
            if (selectedCard)   selectedCard.classList.add('hidden');
            if (convertingCard) convertingCard.classList.add('hidden');
            if (successCard)    successCard.classList.add('hidden');
            if (errorCard)      errorCard.classList.add('hidden');

            if (view === 'drop') {
                dropZone.classList.remove('hidden');
                setStatusLive('Ready to accept Word document.');
            } else if (view === 'selected') {
                if (selectedCard) selectedCard.classList.remove('hidden');
                setStatusLive(`${currentFile?.name} selected. Ready to convert.`);
            } else if (view === 'converting') {
                if (convertingCard) convertingCard.classList.remove('hidden');
                setStatusLive('Converting document. Please wait.');
            } else if (view === 'success') {
                if (successCard) successCard.classList.remove('hidden');
                setStatusLive('Conversion complete. PDF ready to download.');
            } else if (view === 'error') {
                if (errorCard) errorCard.classList.remove('hidden');
                setStatusLive('Conversion failed.');
            }
        };

        const resetSelection = () => {
            currentFile = null;
            fileInput.value = '';
            if (activeBlobUrl) {
                URL.revokeObjectURL(activeBlobUrl);
                activeBlobUrl = null;
            }
            showView('drop');
        };

        const showError = (title, message, instructions = []) => {
            if (errorTitle)   errorTitle.textContent   = title   || 'Conversion Error';
            if (errorMessage) errorMessage.textContent = message || 'An error occurred.';

            if (errorInstructions && instructionsList) {
                if (instructions && instructions.length > 0) {
                    instructionsList.innerHTML = '';
                    instructions.forEach((step) => {
                        const li = document.createElement('li');
                        li.textContent = step;
                        instructionsList.appendChild(li);
                    });
                    errorInstructions.classList.remove('hidden');
                } else {
                    instructionsList.innerHTML = '';
                    errorInstructions.classList.add('hidden');
                }
            }
            showView('error');
        };

        const handleFile = (file) => {
            if (!file) return;
            const lowerName = file.name.toLowerCase();
            if (!lowerName.endsWith('.docx') && !lowerName.endsWith('.doc')) {
                showError('Invalid File Format', 'Please upload a Word document with a .doc or .docx extension.');
                return;
            }
            if (file.size > MAX_FILE_SIZE) {
                showError('File Too Large', `The selected file is ${formatBytes(file.size)}. Maximum allowed size is 25MB.`);
                return;
            }
            currentFile = file;
            if (selectedFilename) selectedFilename.textContent = file.name;
            if (selectedFilesize) selectedFilesize.textContent = formatBytes(file.size);
            showView('selected');
        };

        const convertDocument = async () => {
            if (!currentFile) {
                showError('No File Selected', 'Please select a Word file to convert.');
                return;
            }
            showView('converting');

            const formData = new FormData();
            formData.append('file', currentFile);

            try {
                const response = await fetch('/convert', {
                    method: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': getCsrfToken(),
                        'Accept': 'application/pdf, application/json',
                    },
                    body: formData,
                });

                if (response.ok) {
                    const contentType = response.headers.get('content-type') || '';
                    if (contentType.includes('application/pdf')) {
                        const blob = await response.blob();
                        if (activeBlobUrl) URL.revokeObjectURL(activeBlobUrl);
                        activeBlobUrl = URL.createObjectURL(blob);

                        let targetFilename = 'document.pdf';
                        const disposition = response.headers.get('content-disposition');
                        if (disposition && disposition.includes('filename=')) {
                            const matches = /filename[^;=\n]*=((['"]).*?\2|[^;\n]*)/.exec(disposition);
                            if (matches?.[1]) targetFilename = matches[1].replace(/['"]/g, '');
                        } else if (currentFile?.name) {
                            targetFilename = currentFile.name.replace(/\.[^/.]+$/, '') + '.pdf';
                        }

                        if (downloadLink) {
                            downloadLink.href = activeBlobUrl;
                            downloadLink.setAttribute('download', targetFilename);
                        }
                        if (successFilename) {
                            successFilename.textContent = `${targetFilename} is ready to download.`;
                        }

                        const autoDownload = document.createElement('a');
                        autoDownload.href = activeBlobUrl;
                        autoDownload.download = targetFilename;
                        document.body.appendChild(autoDownload);
                        autoDownload.click();
                        autoDownload.remove();

                        showView('success');
                        return;
                    }
                }

                let errorData = null;
                try { errorData = await response.json(); } catch (_) {}

                const status = response.status;
                let errTitle   = 'Conversion Failed';
                let errMessage = errorData?.message || 'Could not convert document. Please verify the file and try again.';
                let instructions = errorData?.instructions || [];

                if (status === 503 || errorData?.error_code === 'LIBREOFFICE_NOT_INSTALLED') {
                    errTitle = 'Server Setup Required';
                } else if (status === 422) {
                    errTitle = errorData?.login_required ? 'Login Required' : 'Validation Error';
                }
                showError(errTitle, errMessage, instructions);
                showLoginRequired(errorData);
            } catch (_) {
                showError('Network Error', 'Unable to communicate with the server. Please check your connection and try again.');
            }
        };

        // Events
        chooseButton.addEventListener('click', (e) => { e.stopPropagation(); fileInput.click(); });
        dropZone.addEventListener('click', (e) => { if (e.target === dropZone) fileInput.click(); });
        dropZone.addEventListener('keydown', (e) => {
            if (e.target === dropZone && (e.key === 'Enter' || e.key === ' ')) {
                e.preventDefault(); fileInput.click();
            }
        });
        fileInput.addEventListener('change', () => {
            if (fileInput.files?.[0]) handleFile(fileInput.files[0]);
        });
        dropZone.addEventListener('dragover', (e) => { e.preventDefault(); dropZone.classList.add('is-dragging'); });
        dropZone.addEventListener('dragleave', (e) => {
            if (!dropZone.contains(e.relatedTarget)) dropZone.classList.remove('is-dragging');
        });
        dropZone.addEventListener('drop', (e) => {
            e.preventDefault();
            dropZone.classList.remove('is-dragging');
            if (e.dataTransfer?.files?.[0]) handleFile(e.dataTransfer.files[0]);
        });

        if (convertButton)        convertButton.addEventListener('click', convertDocument);
        if (changeFileButton)     changeFileButton.addEventListener('click', resetSelection);
        if (convertAnotherButton) convertAnotherButton.addEventListener('click', resetSelection);
        if (tryAgainButton)       tryAgainButton.addEventListener('click', resetSelection);
    }

    // ═══════════════════════════════════════════════════════════════════════
    // PANEL 2 — PDF → WORD  (original logic, unchanged)
    // ═══════════════════════════════════════════════════════════════════════

    const ptwFileInput           = document.querySelector('#ptw-file-input');
    const ptwDropZone            = document.querySelector('#ptw-drop-zone');
    const ptwChooseButton        = document.querySelector('#ptw-choose-button');
    const ptwFileStatus          = document.querySelector('#ptw-file-status');

    const ptwSelectedCard        = document.querySelector('#ptw-selected-card');
    const ptwSelectedFilename    = document.querySelector('#ptw-selected-filename');
    const ptwSelectedFilesize    = document.querySelector('#ptw-selected-filesize');
    const ptwConvertButton       = document.querySelector('#ptw-convert-button');
    const ptwChangeFileButton    = document.querySelector('#ptw-change-file-button');

    const ptwConvertingCard      = document.querySelector('#ptw-converting-card');
    const ptwSuccessCard         = document.querySelector('#ptw-success-card');
    const ptwSuccessFilename     = document.querySelector('#ptw-success-filename');
    const ptwDownloadLink        = document.querySelector('#ptw-download-link');
    const ptwConvertAnotherButton = document.querySelector('#ptw-convert-another-button');

    const ptwErrorCard           = document.querySelector('#ptw-error-card');
    const ptwErrorTitle          = document.querySelector('#ptw-error-title');
    const ptwErrorMessage        = document.querySelector('#ptw-error-message');
    const ptwTryAgainButton      = document.querySelector('#ptw-try-again-button');

    if (ptwFileInput && ptwDropZone && ptwChooseButton) {
        let ptwCurrentFile   = null;
        let ptwActiveBlobUrl = null;
        const PTW_MAX_SIZE   = 25 * 1024 * 1024;

        const ptwSetStatusLive = (msg) => {
            if (ptwFileStatus) ptwFileStatus.textContent = msg;
        };

        const ptwShowView = (view) => {
            ptwDropZone.classList.add('hidden');
            if (ptwSelectedCard)   ptwSelectedCard.classList.add('hidden');
            if (ptwConvertingCard) ptwConvertingCard.classList.add('hidden');
            if (ptwSuccessCard)    ptwSuccessCard.classList.add('hidden');
            if (ptwErrorCard)      ptwErrorCard.classList.add('hidden');

            if (view === 'drop') {
                ptwDropZone.classList.remove('hidden');
                ptwSetStatusLive('Ready to accept PDF file.');
            } else if (view === 'selected') {
                if (ptwSelectedCard) ptwSelectedCard.classList.remove('hidden');
                ptwSetStatusLive(`${ptwCurrentFile?.name} selected. Ready to convert.`);
            } else if (view === 'converting') {
                if (ptwConvertingCard) ptwConvertingCard.classList.remove('hidden');
                ptwSetStatusLive('Converting PDF. Please wait.');
            } else if (view === 'success') {
                if (ptwSuccessCard) ptwSuccessCard.classList.remove('hidden');
                ptwSetStatusLive('Conversion complete. Word document ready to download.');
            } else if (view === 'error') {
                if (ptwErrorCard) ptwErrorCard.classList.remove('hidden');
                ptwSetStatusLive('Conversion failed.');
            }
        };

        const ptwResetSelection = () => {
            ptwCurrentFile = null;
            ptwFileInput.value = '';
            if (ptwActiveBlobUrl) {
                URL.revokeObjectURL(ptwActiveBlobUrl);
                ptwActiveBlobUrl = null;
            }
            ptwShowView('drop');
        };

        const ptwShowError = (title, message) => {
            if (ptwErrorTitle)   ptwErrorTitle.textContent   = title   || 'Conversion Error';
            if (ptwErrorMessage) ptwErrorMessage.textContent = message || 'An error occurred.';
            ptwShowView('error');
        };

        const ptwHandleFile = (file) => {
            if (!file) return;
            if (!file.name.toLowerCase().endsWith('.pdf')) {
                ptwShowError('Invalid File Format', 'Please upload a PDF file with a .pdf extension.');
                return;
            }
            if (file.size > PTW_MAX_SIZE) {
                ptwShowError('File Too Large', `The selected file is ${formatBytes(file.size)}. Maximum allowed size is 25MB.`);
                return;
            }
            if (file.size === 0) {
                ptwShowError('Empty File', 'The selected PDF file appears to be empty.');
                return;
            }
            ptwCurrentFile = file;
            if (ptwSelectedFilename) ptwSelectedFilename.textContent = file.name;
            if (ptwSelectedFilesize) ptwSelectedFilesize.textContent = formatBytes(file.size);
            ptwShowView('selected');
        };

        const ptwConvertDocument = async () => {
            if (!ptwCurrentFile) {
                ptwShowError('No File Selected', 'Please select a PDF file to convert.');
                return;
            }
            ptwShowView('converting');

            const formData = new FormData();
            formData.append('file', ptwCurrentFile);

            const DOCX_MIME = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

            try {
                const response = await fetch('/pdf-to-word', {
                    method: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': getCsrfToken(),
                        'Accept': DOCX_MIME + ', application/json',
                    },
                    body: formData,
                });

                if (response.ok) {
                    const contentType = response.headers.get('content-type') || '';
                    if (contentType.includes('wordprocessingml') || contentType.includes('application/zip')) {
                        const blob = await response.blob();
                        if (ptwActiveBlobUrl) URL.revokeObjectURL(ptwActiveBlobUrl);
                        ptwActiveBlobUrl = URL.createObjectURL(blob);

                        let targetFilename = 'document.docx';
                        const disposition = response.headers.get('content-disposition');
                        if (disposition && disposition.includes('filename=')) {
                            const matches = /filename[^;=\n]*=((['"]).*?\2|[^;\n]*)/.exec(disposition);
                            if (matches?.[1]) targetFilename = matches[1].replace(/['"]/g, '');
                        } else if (ptwCurrentFile?.name) {
                            targetFilename = ptwCurrentFile.name.replace(/\.[^/.]+$/, '') + '.docx';
                        }

                        if (ptwDownloadLink) {
                            ptwDownloadLink.href = ptwActiveBlobUrl;
                            ptwDownloadLink.setAttribute('download', targetFilename);
                        }
                        if (ptwSuccessFilename) {
                            ptwSuccessFilename.textContent = `${targetFilename} is ready to download.`;
                        }

                        const autoDownload = document.createElement('a');
                        autoDownload.href = ptwActiveBlobUrl;
                        autoDownload.download = targetFilename;
                        document.body.appendChild(autoDownload);
                        autoDownload.click();
                        autoDownload.remove();

                        ptwShowView('success');
                        return;
                    }
                }

                let errorData = null;
                try { errorData = await response.json(); } catch (_) {}

                const status = response.status;
                let errTitle   = 'Conversion Failed';
                let errMessage = errorData?.message || 'Could not convert the PDF. Please verify the file and try again.';

                if (status === 503 || errorData?.error_code === 'LIBREOFFICE_NOT_INSTALLED') {
                    errTitle   = 'Server Setup Required';
                    errMessage = 'The conversion engine is not available on the server.';
                } else if (status === 422) {
                    errTitle = errorData?.login_required ? 'Login Required' : 'Validation Error';
                }
                ptwShowError(errTitle, errMessage);
                showLoginRequired(errorData);
            } catch (_) {
                ptwShowError('Network Error', 'Unable to communicate with the server. Please check your connection and try again.');
            }
        };

        // Events
        ptwChooseButton.addEventListener('click', (e) => { e.stopPropagation(); ptwFileInput.click(); });
        ptwDropZone.addEventListener('click', (e) => { if (e.target === ptwDropZone) ptwFileInput.click(); });
        ptwDropZone.addEventListener('keydown', (e) => {
            if (e.target === ptwDropZone && (e.key === 'Enter' || e.key === ' ')) {
                e.preventDefault(); ptwFileInput.click();
            }
        });
        ptwFileInput.addEventListener('change', () => {
            if (ptwFileInput.files?.[0]) ptwHandleFile(ptwFileInput.files[0]);
        });
        ptwDropZone.addEventListener('dragover', (e) => { e.preventDefault(); ptwDropZone.classList.add('is-dragging'); });
        ptwDropZone.addEventListener('dragleave', (e) => {
            if (!ptwDropZone.contains(e.relatedTarget)) ptwDropZone.classList.remove('is-dragging');
        });
        ptwDropZone.addEventListener('drop', (e) => {
            e.preventDefault();
            ptwDropZone.classList.remove('is-dragging');
            if (e.dataTransfer?.files?.[0]) ptwHandleFile(e.dataTransfer.files[0]);
        });

        if (ptwConvertButton)         ptwConvertButton.addEventListener('click', ptwConvertDocument);
        if (ptwChangeFileButton)      ptwChangeFileButton.addEventListener('click', ptwResetSelection);
        if (ptwConvertAnotherButton)  ptwConvertAnotherButton.addEventListener('click', ptwResetSelection);
        if (ptwTryAgainButton)        ptwTryAgainButton.addEventListener('click', ptwResetSelection);
    }

    // ═══════════════════════════════════════════════════════════════════════
    // PANEL 3 — IMAGE → PDF  (new)
    // ═══════════════════════════════════════════════════════════════════════

    const itpDropZone          = document.querySelector('#itp-drop-zone');
    const itpFileInput         = document.querySelector('#itp-file-input');
    const itpChooseButton      = document.querySelector('#itp-choose-button');
    const itpFileStatus        = document.querySelector('#itp-file-status');

    const itpListCard          = document.querySelector('#itp-list-card');
    const itpThumbnailGrid     = document.querySelector('#itp-thumbnail-grid');
    const itpCountLabel        = document.querySelector('#itp-count-label');
    const itpPageSize          = document.querySelector('#itp-page-size');
    const itpAddMoreButton     = document.querySelector('#itp-add-more-button');
    const itpConvertButton     = document.querySelector('#itp-convert-button');
    const itpClearButton       = document.querySelector('#itp-clear-button');

    const itpConvertingCard    = document.querySelector('#itp-converting-card');
    const itpSuccessCard       = document.querySelector('#itp-success-card');
    const itpSuccessLabel      = document.querySelector('#itp-success-label');
    const itpDownloadLink      = document.querySelector('#itp-download-link');
    const itpConvertAnother    = document.querySelector('#itp-convert-another-button');

    const itpErrorCard         = document.querySelector('#itp-error-card');
    const itpErrorTitle        = document.querySelector('#itp-error-title');
    const itpErrorMessage      = document.querySelector('#itp-error-message');
    const itpTryAgainButton    = document.querySelector('#itp-try-again-button');

    if (itpDropZone && itpFileInput && itpChooseButton) {
        // Ordered list of File objects — order must be preserved for PDF page order
        let itpFiles       = [];
        let itpBlobUrl     = null;
        let itpConverting  = false;

        const ITP_MAX_PER_FILE = 10 * 1024 * 1024;   // 10 MB
        const ITP_MAX_COUNT    = 20;
        const ITP_ALLOWED_EXT  = ['jpg', 'jpeg', 'png'];

        const itpSetStatus = (msg) => {
            if (itpFileStatus) itpFileStatus.textContent = msg;
        };

        // ── View switching ────────────────────────────────────────────────
        const itpShowView = (view) => {
            itpDropZone.classList.add('hidden');
            if (itpListCard)       itpListCard.classList.add('hidden');
            if (itpConvertingCard) itpConvertingCard.classList.add('hidden');
            if (itpSuccessCard)    itpSuccessCard.classList.add('hidden');
            if (itpErrorCard)      itpErrorCard.classList.add('hidden');

            if (view === 'drop') {
                itpDropZone.classList.remove('hidden');
                itpSetStatus('Ready to accept images.');
            } else if (view === 'list') {
                if (itpListCard) itpListCard.classList.remove('hidden');
                itpSetStatus(`${itpFiles.length} image(s) selected.`);
            } else if (view === 'converting') {
                if (itpConvertingCard) itpConvertingCard.classList.remove('hidden');
                itpSetStatus('Building PDF. Please wait.');
            } else if (view === 'success') {
                if (itpSuccessCard) itpSuccessCard.classList.remove('hidden');
                itpSetStatus('PDF ready to download.');
            } else if (view === 'error') {
                if (itpErrorCard) itpErrorCard.classList.remove('hidden');
                itpSetStatus('Conversion failed.');
            }
        };

        // ── Error display ─────────────────────────────────────────────────
        const itpShowError = (title, message) => {
            if (itpErrorTitle)   itpErrorTitle.textContent   = title   || 'Conversion Error';
            if (itpErrorMessage) itpErrorMessage.textContent = message || 'An error occurred.';
            itpShowView('error');
        };

        // ── Reset to initial state ─────────────────────────────────────────
        const itpReset = () => {
            itpFiles = [];
            itpFileInput.value = '';
            if (itpBlobUrl) { URL.revokeObjectURL(itpBlobUrl); itpBlobUrl = null; }
            if (itpThumbnailGrid) itpThumbnailGrid.innerHTML = '';
            itpConverting = false;
            itpShowView('drop');
        };

        // ── Update the thumbnail grid from itpFiles[] ──────────────────────
        const itpRenderThumbnails = () => {
            if (!itpThumbnailGrid) return;
            itpThumbnailGrid.innerHTML = '';

            itpFiles.forEach((file, index) => {
                const item = document.createElement('div');
                item.className = 'itp-thumb';
                item.setAttribute('role', 'listitem');
                item.setAttribute('aria-label', file.name);

                // Thumbnail image via object URL
                const img = document.createElement('img');
                img.src = URL.createObjectURL(file);
                img.alt = file.name;
                // Revoke object URL once image loads to free memory
                img.addEventListener('load', () => URL.revokeObjectURL(img.src));

                // Filename label
                const nameSpan = document.createElement('span');
                nameSpan.className = 'itp-thumb-name';
                nameSpan.textContent = file.name;
                nameSpan.title = `${file.name} (${formatBytes(file.size)})`;

                // Remove button
                const removeBtn = document.createElement('button');
                removeBtn.className = 'itp-thumb-remove';
                removeBtn.type = 'button';
                removeBtn.setAttribute('aria-label', `Remove ${file.name}`);
                removeBtn.textContent = '×';
                removeBtn.addEventListener('click', (e) => {
                    e.stopPropagation();
                    itpFiles.splice(index, 1);
                    if (itpFiles.length === 0) {
                        itpShowView('drop');
                    } else {
                        itpRenderThumbnails();
                        itpUpdateCount();
                    }
                });

                item.appendChild(removeBtn);
                item.appendChild(img);
                item.appendChild(nameSpan);
                itpThumbnailGrid.appendChild(item);
            });
        };

        // ── Update count label ────────────────────────────────────────────
        const itpUpdateCount = () => {
            if (itpCountLabel) {
                const n = itpFiles.length;
                itpCountLabel.textContent = `${n} image${n !== 1 ? 's' : ''} selected`;
            }
        };

        // ── Validate and add files to itpFiles[] ──────────────────────────
        const itpAddFiles = (incoming) => {
            const errors = [];

            for (const file of incoming) {
                const ext = file.name.split('.').pop().toLowerCase();

                if (!ITP_ALLOWED_EXT.includes(ext)) {
                    errors.push(`"${file.name}" is not a supported format. Only JPG and PNG are accepted.`);
                    continue;
                }
                if (file.size === 0) {
                    errors.push(`"${file.name}" is empty and cannot be added.`);
                    continue;
                }
                if (file.size > ITP_MAX_PER_FILE) {
                    errors.push(`"${file.name}" exceeds the 10 MB per-image limit (${formatBytes(file.size)}).`);
                    continue;
                }
                if (itpFiles.length >= ITP_MAX_COUNT) {
                    errors.push(`Maximum ${ITP_MAX_COUNT} images reached. Extra files were not added.`);
                    break;
                }

                // Deduplicate by name + size (avoids accidentally adding the same file twice)
                const duplicate = itpFiles.some((f) => f.name === file.name && f.size === file.size);
                if (!duplicate) {
                    itpFiles.push(file);
                }
            }

            if (errors.length > 0 && itpFiles.length === 0) {
                itpShowError('Invalid Files', errors[0]);
                return;
            }

            if (itpFiles.length > 0) {
                itpRenderThumbnails();
                itpUpdateCount();
                itpShowView('list');
            }

            // Surface the first error as a non-blocking toast via status
            if (errors.length > 0) {
                itpSetStatus('Warning: ' + errors[0]);
            }
        };

        // ── Conversion ────────────────────────────────────────────────────
        const itpConvert = async () => {
            if (itpFiles.length === 0) {
                itpShowError('No Images Selected', 'Please select at least one image to convert.');
                return;
            }
            if (itpConverting) return;   // prevent duplicate requests
            itpConverting = true;

            itpShowView('converting');

            const formData = new FormData();
            // Append in order — server preserves array order for PDF pages
            itpFiles.forEach((file) => formData.append('images[]', file));
            // Page size option
            const pageSize = itpPageSize ? itpPageSize.value : 'a4';
            formData.append('page_size', pageSize);

            try {
                const response = await fetch('/image-to-pdf', {
                    method: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': getCsrfToken(),
                        'Accept': 'application/pdf, application/json',
                    },
                    body: formData,
                });

                if (response.ok) {
                    const contentType = response.headers.get('content-type') || '';
                    if (contentType.includes('application/pdf')) {
                        const blob = await response.blob();
                        if (itpBlobUrl) URL.revokeObjectURL(itpBlobUrl);
                        itpBlobUrl = URL.createObjectURL(blob);

                        // Derive download filename from Content-Disposition or fallback
                        let filename = 'images.pdf';
                        const disposition = response.headers.get('content-disposition');
                        if (disposition && disposition.includes('filename=')) {
                            const m = /filename[^;=\n]*=((['"]).*?\2|[^;\n]*)/.exec(disposition);
                            if (m?.[1]) filename = m[1].replace(/['"]/g, '');
                        }

                        if (itpDownloadLink) {
                            itpDownloadLink.href = itpBlobUrl;
                            itpDownloadLink.setAttribute('download', filename);
                        }
                        if (itpSuccessLabel) {
                            const n = itpFiles.length;
                            itpSuccessLabel.textContent = `${filename} — ${n} image${n !== 1 ? 's' : ''} combined into one PDF.`;
                        }

                        // Auto-trigger download
                        const a = document.createElement('a');
                        a.href = itpBlobUrl;
                        a.download = filename;
                        document.body.appendChild(a);
                        a.click();
                        a.remove();

                        itpConverting = false;
                        itpShowView('success');
                        return;
                    }
                }

                // Non-OK response
                let errorData = null;
                try { errorData = await response.json(); } catch (_) {}

                const errTitle   = response.status === 422
                    ? (errorData?.login_required ? 'Login Required' : 'Validation Error')
                    : 'Conversion Failed';
                const errMessage = errorData?.message || 'Could not convert images. Please try again.';
                itpConverting = false;
                itpShowError(errTitle, errMessage);
                showLoginRequired(errorData);

            } catch (_) {
                itpConverting = false;
                itpShowError('Network Error', 'Unable to communicate with the server. Please check your connection and try again.');
            }
        };

        // ── Events ────────────────────────────────────────────────────────

        // "Choose Images" — opens file picker from drop zone
        itpChooseButton.addEventListener('click', (e) => {
            e.stopPropagation();
            itpFileInput.value = '';   // reset so same files can be re-added
            itpFileInput.click();
        });

        // "Add more images" — also triggers the file picker, preserving existing list
        if (itpAddMoreButton) {
            itpAddMoreButton.addEventListener('click', () => {
                itpFileInput.value = '';
                itpFileInput.click();
            });
        }

        // Click on drop zone background
        itpDropZone.addEventListener('click', (e) => {
            if (e.target === itpDropZone) itpFileInput.click();
        });

        // Keyboard on drop zone
        itpDropZone.addEventListener('keydown', (e) => {
            if (e.target === itpDropZone && (e.key === 'Enter' || e.key === ' ')) {
                e.preventDefault(); itpFileInput.click();
            }
        });

        // File input change (both initial selection and "add more")
        itpFileInput.addEventListener('change', () => {
            if (itpFileInput.files && itpFileInput.files.length > 0) {
                itpAddFiles(Array.from(itpFileInput.files));
            }
        });

        // Drag and drop
        itpDropZone.addEventListener('dragover', (e) => {
            e.preventDefault();
            itpDropZone.classList.add('is-dragging');
        });
        itpDropZone.addEventListener('dragleave', (e) => {
            if (!itpDropZone.contains(e.relatedTarget)) itpDropZone.classList.remove('is-dragging');
        });
        itpDropZone.addEventListener('drop', (e) => {
            e.preventDefault();
            itpDropZone.classList.remove('is-dragging');
            if (e.dataTransfer?.files?.length > 0) {
                itpAddFiles(Array.from(e.dataTransfer.files));
            }
        });

        // Convert button
        if (itpConvertButton)  itpConvertButton.addEventListener('click', itpConvert);

        // Clear all
        if (itpClearButton)    itpClearButton.addEventListener('click', itpReset);

        // Convert another / try again — both reset to drop state
        if (itpConvertAnother) itpConvertAnother.addEventListener('click', itpReset);
        if (itpTryAgainButton) itpTryAgainButton.addEventListener('click', itpReset);
    }

    // ═══════════════════════════════════════════════════════════════════════
    // PANEL 4 — QR CODE GENERATOR  (new)
    //
    // Reuses the original standalone qr-generator.js logic (URL validation,
    // QRCode.js generation, live colour updates, PNG download) adapted to the
    // converter's tab/panel structure. Depends on the QRCode and Swal globals
    // loaded via CDN in the page <head>.
    // ═══════════════════════════════════════════════════════════════════════

    const qrText           = document.querySelector('#qr-text');
    const qrGenerateButton = document.querySelector('#qr-generate-button');
    const qrDownloadButton = document.querySelector('#qr-download-button');
    const qrCodeBox        = document.querySelector('#qr-code');
    const qrPlaceholder    = document.querySelector('#qr-placeholder');
    const qrColor          = document.querySelector('#qr-color');
    const qrBgColor        = document.querySelector('#qr-bg-color');

    if (qrText && qrGenerateButton && qrCodeBox) {
        let qrHasCode = false;
        const qrFileStatus = document.querySelector('#qr-file-status');

        // Fallback notifier if SweetAlert2 did not load for any reason
        const qrNotify = (opts) => {
            if (typeof Swal !== 'undefined') {
                Swal.fire(opts);
            } else {
                const parts = [opts.title, (opts.text || (opts.html || '').replace(/<[^>]*>/g, ''))];
                alert(parts.filter(Boolean).join('\n\n'));
            }
        };

        // Validate that the input is a complete HTTP or HTTPS URL
        const qrIsValidURL = (value) => {
            try {
                const url = new URL(value);
                return (
                    ['http:', 'https:'].includes(url.protocol) &&
                    url.hostname.includes('.') &&
                    !url.hostname.startsWith('.') &&
                    !url.hostname.endsWith('.') &&
                    !url.hostname.includes('..') &&
                    !/\s/.test(value)
                );
            } catch (error) {
                return false;
            }
        };

        const qrGenerate = (showErrors = true) => {
            const text = qrText.value.trim();

            if (!text) {
                if (showErrors) {
                    qrNotify({
                        icon: 'warning',
                        title: 'URL Required',
                        text: 'Please enter a URL to generate your QR code.',
                        confirmButtonColor: '#2563eb',
                    });
                    qrText.focus();
                }
                return false;
            }

            if (!qrIsValidURL(text)) {
                if (showErrors) {
                    qrNotify({
                        icon: 'error',
                        title: 'Invalid URL',
                        html: 'Please enter a valid URL starting with <strong>https://</strong> or <strong>http://</strong>.<br><br>Example: https://google.com',
                        confirmButtonText: 'Try Again',
                        confirmButtonColor: '#2563eb',
                    });
                    qrText.focus();
                }
                return false;
            }

            if (typeof QRCode === 'undefined') {
                if (showErrors) {
                    qrNotify({
                        icon: 'error',
                        title: 'Library Not Loaded',
                        text: 'The QR code library could not load. Please check your internet connection.',
                        confirmButtonColor: '#2563eb',
                    });
                }
                return false;
            }

            qrCodeBox.innerHTML = '';
            new QRCode(qrCodeBox, {
                text: text,
                width: 200,
                height: 200,
                colorDark: qrColor ? qrColor.value : '#111827',
                colorLight: qrBgColor ? qrBgColor.value : '#ffffff',
                correctLevel: QRCode.CorrectLevel.H,
            });

            qrHasCode = true;
            if (qrPlaceholder) qrPlaceholder.classList.add('hidden');
            if (qrDownloadButton) qrDownloadButton.classList.remove('hidden');
            if (qrFileStatus) qrFileStatus.textContent = 'QR code generated.';

            // Fire-and-forget metadata tracking for authenticated users only.
            // Only on a real generate action (showErrors), not colour-change
            // re-renders. No QR content/payload is sent. The server handles
            // auth (401/redirect for guests) and debouncing. Failures ignored.
            if (showErrors) {
                const csrf = document.querySelector('meta[name="csrf-token"]')?.content;
                if (csrf) {
                    fetch('/qr/track', {
                        method: 'POST',
                        headers: { 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' },
                    }).then((r) => {
                        if (r && r.status === 401) promptQrLogin();
                    }).catch(() => {});
                }
            }

            return true;
        };

        qrGenerateButton.addEventListener('click', () => qrGenerate());

        if (qrColor) {
            qrColor.addEventListener('input', () => { if (qrHasCode) qrGenerate(false); });
        }
        if (qrBgColor) {
            qrBgColor.addEventListener('input', () => { if (qrHasCode) qrGenerate(false); });
        }

        if (qrDownloadButton) {
            qrDownloadButton.addEventListener('click', (e) => {
                if (!qrHasCode) {
                    e.preventDefault();
                    qrNotify({
                        icon: 'info',
                        title: 'No QR Code Yet',
                        text: 'Please generate a valid URL QR code first.',
                        confirmButtonColor: '#2563eb',
                    });
                    return;
                }

                const canvas = qrCodeBox.querySelector('canvas');
                const image  = qrCodeBox.querySelector('img');
                let imageUrl;

                if (canvas) {
                    imageUrl = canvas.toDataURL('image/png');
                } else if (image && image.src) {
                    imageUrl = image.src;
                } else {
                    e.preventDefault();
                    qrNotify({
                        icon: 'error',
                        title: 'Download Failed',
                        text: 'Could not download the QR code. Please generate it again.',
                        confirmButtonColor: '#2563eb',
                    });
                    return;
                }

                // Drive the download through this anchor (keeps native download attr)
                qrDownloadButton.href = imageUrl;
            });
        }
    }
})();
