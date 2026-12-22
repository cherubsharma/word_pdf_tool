<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#ffffff">
    <title>Word to PDF, PDF to Word &amp; Image to PDF Converter — DocuLite</title>
    <meta name="description" content="Convert Word documents to PDF, PDF files to editable Word documents, or images to PDF online with a simple, easy-to-use tool.">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    {{-- QR Code Generator libraries — loaded before app.js so they are ready when the QR tab initializes --}}
    <script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js" defer></script>
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11" defer></script>
    @if (file_exists(public_path('build/manifest.json')) || file_exists(public_path('hot')))
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    @else
        <link rel="stylesheet" href="{{ asset('css/app.css') }}">
        <script src="{{ asset('js/app.js') }}" defer></script>
    @endif
</head>
<body>
    <header class="site-header">
        <div class="header-inner">
            <a class="brand" href="#home" aria-label="DocuLite home">
                <span class="brand-mark" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none">
                        <path d="M7 3.75h7l4.25 4.5v12H7a2 2 0 0 1-2-2v-12a2.5 2.5 0 0 1 2-2.5Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"/>
                        <path d="M14 4v4.5h4M8.5 13h6M8.5 16.5h6" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/>
                    </svg>
                </span>
                <span>doculite</span>
            </a>
            <nav class="main-nav" aria-label="Main navigation">
                <a href="#tools">Tools</a>
                <a href="#pricing">Pricing</a>
                <a href="#about">About</a>
                @auth
                    {{-- Authenticated: account dropdown (owner vs. normal user via Spatie role). --}}
                    @php
                        $acctUser = auth()->user();
                        $acctIsOwner = $acctUser->hasRole('owner');
                    @endphp
                    <div class="acct-menu" data-acct-menu>
                        <button type="button" class="nav-auth-link acct-trigger" id="acct-trigger"
                                aria-haspopup="menu" aria-expanded="false" aria-controls="acct-dropdown"
                                title="{{ $acctUser->name }}">
                            <span class="acct-name">{{ $acctUser->name }}</span>
                            <svg class="acct-chevron" viewBox="0 0 20 20" fill="none" aria-hidden="true" width="14" height="14">
                                <path d="m5 7.5 5 5 5-5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
                            </svg>
                        </button>
                        <div class="acct-dropdown" id="acct-dropdown" role="menu" aria-labelledby="acct-trigger" hidden>
                            @if ($acctIsOwner)
                                <a class="acct-item" role="menuitem" href="{{ route('owner.dashboard') }}">Owner Dashboard</a>
                            @else
                                <a class="acct-item" role="menuitem" href="{{ route('user.dashboard') }}">My Dashboard</a>
                            @endif
                            <form method="POST" action="{{ route('logout') }}">
                                @csrf
                                <button type="submit" class="acct-item acct-item--logout" role="menuitem">Log out</button>
                            </form>
                        </div>
                    </div>
                @else
                    <a class="nav-auth-link" href="{{ route('login') }}">Login</a>
                @endauth
            </nav>
            <a class="header-link" href="#tools">Get started <span aria-hidden="true">↗</span></a>
        </div>
    </header>

    <main id="home">
        <section class="hero" id="tools" data-is-guest="{{ auth()->check() ? '0' : '1' }}" data-login-url="{{ route('login') }}" data-qr-entry-url="{{ url('/qr-generator') }}">
            <div class="hero-content">
                <div class="eyebrow"><span class="eyebrow-dot"></span> SIMPLE. SECURE. ONLINE.</div>
                <h1>Document<br class="desktop-break"> <span>Converter.</span></h1>
                <p class="hero-copy">Word to PDF, PDF to Word, or images to PDF — polished results in just a few clicks.</p>

                {{-- ── Tool tab switcher ──────────────────────────────────────── --}}
                <div class="tool-tabs" role="tablist" aria-label="Conversion tool">
                    <button
                        class="tool-tab tool-tab--active"
                        id="tab-word-to-pdf"
                        role="tab"
                        aria-selected="true"
                        aria-controls="panel-word-to-pdf"
                        data-tab="word-to-pdf"
                        type="button"
                    >
                        <svg viewBox="0 0 20 20" fill="none" aria-hidden="true">
                            <path d="M5 3h7l4 4v10H5a1.5 1.5 0 0 1-1.5-1.5v-11A1.5 1.5 0 0 1 5 3Z" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round"/>
                            <path d="M12 3.5V7h3.5M7 11h6M7 13.5h6" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/>
                        </svg>
                        Word to PDF
                    </button>
                    <button
                        class="tool-tab"
                        id="tab-pdf-to-word"
                        role="tab"
                        aria-selected="false"
                        aria-controls="panel-pdf-to-word"
                        data-tab="pdf-to-word"
                        type="button"
                    >
                        <svg viewBox="0 0 20 20" fill="none" aria-hidden="true">
                            <path d="M5 3h7l4 4v10H5a1.5 1.5 0 0 1-1.5-1.5v-11A1.5 1.5 0 0 1 5 3Z" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round"/>
                            <path d="M12 3.5V7h3.5M7 11h6M7 13.5h6" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/>
                        </svg>
                        PDF to Word
                    </button>
                    <button
                        class="tool-tab"
                        id="tab-image-to-pdf"
                        role="tab"
                        aria-selected="false"
                        aria-controls="panel-image-to-pdf"
                        data-tab="image-to-pdf"
                        type="button"
                    >
                        <svg viewBox="0 0 20 20" fill="none" aria-hidden="true">
                            <rect x="2" y="3.5" width="16" height="13" rx="2" stroke="currentColor" stroke-width="1.5"/>
                            <circle cx="7" cy="8" r="1.5" stroke="currentColor" stroke-width="1.3"/>
                            <path d="M2 13l4.5-4 3.5 3.5 2.5-2.5L18 14" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
                        </svg>
                        Image to PDF
                    </button>
                    @guest
                    <button
                        class="tool-tab tool-tab--locked"
                        id="tab-qr-generator"
                        role="tab"
                        aria-selected="false"
                        aria-disabled="true"
                        aria-controls="panel-qr-generator"
                        data-tab="qr-generator"
                        data-requires-login="1"
                        title="Log in to use the QR Code Generator"
                        type="button"
                    >
                        <svg viewBox="0 0 20 20" fill="none" aria-hidden="true">
                            <rect x="2.5" y="2.5" width="6" height="6" rx="1" stroke="currentColor" stroke-width="1.5"/>
                            <rect x="2.5" y="11.5" width="6" height="6" rx="1" stroke="currentColor" stroke-width="1.5"/>
                            <rect x="11.5" y="2.5" width="6" height="6" rx="1" stroke="currentColor" stroke-width="1.5"/>
                            <path d="M11.5 11.5h3v3M17.5 11.5v6M14.5 17.5h3M11.5 17.5v-3" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
                        </svg>
                        QR Code Generator
                        <svg class="tab-lock" viewBox="0 0 20 20" fill="none" aria-hidden="true">
                            <rect x="4.5" y="9" width="11" height="8" rx="1.5" stroke="currentColor" stroke-width="1.5"/>
                            <path d="M7 9V6.5a3 3 0 0 1 6 0V9" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/>
                        </svg>
                    </button>
                    @else
                    <button
                        class="tool-tab"
                        id="tab-qr-generator"
                        role="tab"
                        aria-selected="false"
                        aria-controls="panel-qr-generator"
                        data-tab="qr-generator"
                        type="button"
                    >
                        <svg viewBox="0 0 20 20" fill="none" aria-hidden="true">
                            <rect x="2.5" y="2.5" width="6" height="6" rx="1" stroke="currentColor" stroke-width="1.5"/>
                            <rect x="2.5" y="11.5" width="6" height="6" rx="1" stroke="currentColor" stroke-width="1.5"/>
                            <rect x="11.5" y="2.5" width="6" height="6" rx="1" stroke="currentColor" stroke-width="1.5"/>
                            <path d="M11.5 11.5h3v3M17.5 11.5v6M14.5 17.5h3M11.5 17.5v-3" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
                        </svg>
                        QR Code Generator
                    </button>
                    @endguest
                </div>

                {{-- ── Panel 1: Word → PDF (existing, unchanged) ─────────────── --}}
                <div
                    id="panel-word-to-pdf"
                    role="tabpanel"
                    aria-labelledby="tab-word-to-pdf"
                    class="tool-panel tool-panel--active"
                >
                    <div class="upload-card">
                        <div class="drop-zone" id="drop-zone" tabindex="0" role="button" aria-label="Choose a Word file (.doc or .docx) or drop it here">
                            <input class="file-input" id="file-input" type="file" accept=".doc,.docx,application/msword,application/vnd.openxmlformats-officedocument.wordprocessingml.document" aria-label="Select a DOC or DOCX file">
                            <div class="upload-icon" aria-hidden="true">
                                <svg viewBox="0 0 48 48" fill="none">
                                    <path d="M13 5.5h15l9 9v24a4 4 0 0 1-4 4H13a4 4 0 0 1-4-4v-29a4 4 0 0 1 4-4Z" fill="white" stroke="currentColor" stroke-width="2"/>
                                    <path d="M28 6v9h9M16 25h18M16 31h18M16 37h10" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                                    <path d="M24 18v-8m0 0-3.5 3.5M24 10l3.5 3.5" stroke="#3478F6" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                                </svg>
                            </div>
                            <h2>Drop your Word file here</h2>
                            <p class="drop-hint">or choose a file from your device</p>
                            <button class="choose-button" id="choose-button" type="button">
                                <svg viewBox="0 0 20 20" fill="none" aria-hidden="true">
                                    <path d="M10 13V3m0 0L6.5 6.5M10 3l3.5 3.5M4 12.5v3A1.5 1.5 0 0 0 5.5 17h9a1.5 1.5 0 0 0 1.5-1.5v-3" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/>
                                </svg>
                                Select DOCX file
                            </button>
                            <p class="file-note">Supports DOC &amp; DOCX files up to 25MB <span aria-hidden="true">·</span> Preserves layout &amp; formatting</p>
                        </div>

                        <!-- Selected file state -->
                        <div class="action-card hidden" id="selected-card">
                            <div class="file-preview-row">
                                <div class="file-preview-icon" aria-hidden="true">
                                    <svg viewBox="0 0 24 24" fill="none"><path d="M7 3.75h7l4.25 4.5v12H7a2 2 0 0 1-2-2v-12a2.5 2.5 0 0 1 2-2.5Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"/><path d="M14 4v4.5h4M8.5 13h6M8.5 16.5h6" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/></svg>
                                </div>
                                <div class="file-preview-details">
                                    <span class="file-name" id="selected-filename">document.docx</span>
                                    <span class="file-size" id="selected-filesize">0 KB</span>
                                </div>
                            </div>
                            <div class="action-buttons-group">
                                <button class="convert-button" id="convert-button" type="button">
                                    <svg viewBox="0 0 20 20" fill="none" aria-hidden="true">
                                        <path d="M4 10h12m0 0l-5-5m5 5l-5 5" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                                    </svg>
                                    Convert to PDF
                                </button>
                                <button class="text-cancel-button" id="change-file-button" type="button">Choose another file</button>
                            </div>
                        </div>

                        <!-- Processing / converting state -->
                        <div class="status-card hidden" id="converting-card">
                            <div class="spinner-ring" aria-hidden="true"></div>
                            <h3>Converting your document...</h3>
                            <p class="status-subtext">Converting Word to high-fidelity PDF. This usually takes just a few seconds.</p>
                        </div>

                        <!-- Success / Download state -->
                        <div class="status-card success-card hidden" id="success-card">
                            <div class="status-icon-circle green" aria-hidden="true">
                                <svg viewBox="0 0 24 24" fill="none"><path d="M5 13l4 4L19 7" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg>
                            </div>
                            <h3>Conversion Complete!</h3>
                            <p class="status-subtext" id="success-filename">Your PDF has been generated.</p>
                            <div class="action-buttons-group">
                                <a class="download-button" id="download-link" href="#" download>
                                    <svg viewBox="0 0 20 20" fill="none" aria-hidden="true">
                                        <path d="M10 3v10m0 0l3.5-3.5M10 13L6.5 9.5M4 16.5h12" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                                    </svg>
                                    Download PDF
                                </a>
                                <button class="text-cancel-button" id="convert-another-button" type="button">Convert another document</button>
                            </div>
                        </div>

                        <!-- Error state -->
                        <div class="status-card error-card hidden" id="error-card">
                            <div class="status-icon-circle red" aria-hidden="true">
                                <svg viewBox="0 0 24 24" fill="none"><path d="M12 8v5m0 3.5h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
                            </div>
                            <h3 id="error-title">Conversion Failed</h3>
                            <p class="error-message" id="error-message">An error occurred during conversion.</p>
                            <div class="instructions-box hidden" id="error-instructions">
                                <strong>Setup Required on Server:</strong>
                                <ol id="instructions-list"></ol>
                            </div>
                            <div class="action-buttons-group">
                                <button class="choose-button" id="try-again-button" type="button">Try Again</button>
                            </div>
                        </div>

                        <p class="file-status sr-only" id="file-status" aria-live="polite"></p>
                        <div class="privacy-note">
                            <svg viewBox="0 0 18 18" fill="none" aria-hidden="true">
                                <path d="M9 2.25 14.25 4v4.2c0 3.4-2.25 5.75-5.25 7.55C6 13.95 3.75 11.6 3.75 8.2V4L9 2.25Z" stroke="currentColor" stroke-width="1.4" stroke-linejoin="round"/>
                                <path d="m6.75 8.75 1.5 1.5 3-3.25" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round"/>
                            </svg>
                            Your files stay yours. Uploaded files are converted temporarily and deleted immediately.
                        </div>
                    </div>
                </div><!-- /panel-word-to-pdf -->

                {{-- ── Panel 2: PDF → Word (new) ──────────────────────────────── --}}
                <div
                    id="panel-pdf-to-word"
                    role="tabpanel"
                    aria-labelledby="tab-pdf-to-word"
                    class="tool-panel hidden"
                >
                    <div class="upload-card">
                        <div class="drop-zone ptw-drop-zone" id="ptw-drop-zone" tabindex="0" role="button" aria-label="Choose a PDF file or drop it here">
                            <input class="file-input" id="ptw-file-input" type="file" accept=".pdf,application/pdf" aria-label="Select a PDF file">
                            <div class="upload-icon ptw-upload-icon" aria-hidden="true">
                                <svg viewBox="0 0 48 48" fill="none">
                                    <path d="M13 5.5h15l9 9v24a4 4 0 0 1-4 4H13a4 4 0 0 1-4-4v-29a4 4 0 0 1 4-4Z" fill="white" stroke="currentColor" stroke-width="2"/>
                                    <path d="M28 6v9h9M16 25h18M16 31h18M16 37h10" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                                    <path d="M24 18v-8m0 0-3.5 3.5M24 10l3.5 3.5" stroke="#e05a5a" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                                </svg>
                            </div>
                            <h2>Drop your PDF file here</h2>
                            <p class="drop-hint">or choose a file from your device</p>
                            <button class="choose-button ptw-choose-button" id="ptw-choose-button" type="button">
                                <svg viewBox="0 0 20 20" fill="none" aria-hidden="true">
                                    <path d="M10 13V3m0 0L6.5 6.5M10 3l3.5 3.5M4 12.5v3A1.5 1.5 0 0 0 5.5 17h9a1.5 1.5 0 0 0 1.5-1.5v-3" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/>
                                </svg>
                                Select PDF file
                            </button>
                            <p class="file-note">Supports PDF files up to 25MB <span aria-hidden="true">·</span> Text-based PDFs give best results</p>
                        </div>

                        <!-- Selected file state -->
                        <div class="action-card hidden" id="ptw-selected-card">
                            <div class="file-preview-row">
                                <div class="file-preview-icon ptw-file-preview-icon" aria-hidden="true">
                                    <svg viewBox="0 0 24 24" fill="none"><path d="M7 3.75h7l4.25 4.5v12H7a2 2 0 0 1-2-2v-12a2.5 2.5 0 0 1 2-2.5Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"/><path d="M14 4v4.5h4M8.5 13h6M8.5 16.5h6" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/></svg>
                                </div>
                                <div class="file-preview-details">
                                    <span class="file-name" id="ptw-selected-filename">document.pdf</span>
                                    <span class="file-size" id="ptw-selected-filesize">0 KB</span>
                                </div>
                            </div>
                            <div class="action-buttons-group">
                                <button class="convert-button ptw-convert-button" id="ptw-convert-button" type="button">
                                    <svg viewBox="0 0 20 20" fill="none" aria-hidden="true">
                                        <path d="M4 10h12m0 0l-5-5m5 5l-5 5" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                                    </svg>
                                    Convert to Word
                                </button>
                                <button class="text-cancel-button" id="ptw-change-file-button" type="button">Choose another file</button>
                            </div>
                        </div>

                        <!-- Processing state -->
                        <div class="status-card hidden" id="ptw-converting-card">
                            <div class="spinner-ring ptw-spinner-ring" aria-hidden="true"></div>
                            <h3>Converting your PDF...</h3>
                            <p class="status-subtext">Extracting content and building your Word document. This usually takes a few seconds.</p>
                        </div>

                        <!-- Success / Download state -->
                        <div class="status-card success-card hidden" id="ptw-success-card">
                            <div class="status-icon-circle green" aria-hidden="true">
                                <svg viewBox="0 0 24 24" fill="none"><path d="M5 13l4 4L19 7" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg>
                            </div>
                            <h3>Conversion Complete!</h3>
                            <p class="status-subtext" id="ptw-success-filename">Your Word document has been generated.</p>
                            <div class="action-buttons-group">
                                <a class="download-button ptw-download-button" id="ptw-download-link" href="#" download>
                                    <svg viewBox="0 0 20 20" fill="none" aria-hidden="true">
                                        <path d="M10 3v10m0 0l3.5-3.5M10 13L6.5 9.5M4 16.5h12" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                                    </svg>
                                    Download Word Document
                                </a>
                                <button class="text-cancel-button" id="ptw-convert-another-button" type="button">Convert another PDF</button>
                            </div>
                        </div>

                        <!-- Error state -->
                        <div class="status-card error-card hidden" id="ptw-error-card">
                            <div class="status-icon-circle red" aria-hidden="true">
                                <svg viewBox="0 0 24 24" fill="none"><path d="M12 8v5m0 3.5h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
                            </div>
                            <h3 id="ptw-error-title">Conversion Failed</h3>
                            <p class="error-message" id="ptw-error-message">An error occurred during conversion.</p>
                            <div class="action-buttons-group">
                                <button class="choose-button ptw-try-again-button" id="ptw-try-again-button" type="button">Try Again</button>
                            </div>
                        </div>

                        <p class="file-status sr-only" id="ptw-file-status" aria-live="polite"></p>
                        <div class="privacy-note">
                            <svg viewBox="0 0 18 18" fill="none" aria-hidden="true">
                                <path d="M9 2.25 14.25 4v4.2c0 3.4-2.25 5.75-5.25 7.55C6 13.95 3.75 11.6 3.75 8.2V4L9 2.25Z" stroke="currentColor" stroke-width="1.4" stroke-linejoin="round"/>
                                <path d="m6.75 8.75 1.5 1.5 3-3.25" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round"/>
                            </svg>
                            Your files stay yours. Uploaded files are converted temporarily and deleted immediately.
                        </div>
                    </div>
                </div><!-- /panel-pdf-to-word -->

                {{-- ── Panel 3: Image → PDF (new) ────────────────────────────── --}}
                <div
                    id="panel-image-to-pdf"
                    role="tabpanel"
                    aria-labelledby="tab-image-to-pdf"
                    class="tool-panel hidden"
                >
                    <div class="upload-card">

                        {{-- Drop zone — shown until images are selected --}}
                        <div class="drop-zone itp-drop-zone" id="itp-drop-zone" tabindex="0" role="button" aria-label="Choose JPG or PNG images or drop them here">
                            <input class="file-input" id="itp-file-input" type="file"
                                   accept=".jpg,.jpeg,.png,image/jpeg,image/png"
                                   multiple
                                   aria-label="Select JPG or PNG images">
                            <div class="upload-icon itp-upload-icon" aria-hidden="true">
                                <svg viewBox="0 0 48 48" fill="none">
                                    <rect x="6" y="9" width="36" height="30" rx="4" fill="white" stroke="currentColor" stroke-width="2"/>
                                    <circle cx="16" cy="19" r="3.5" stroke="currentColor" stroke-width="2"/>
                                    <path d="M6 32l10-9 8 8 5-5 13 10" stroke="#3aaa70" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                                    <path d="M30 14v-6m0 0-3 3m3-3 3 3" stroke="#3aaa70" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                                </svg>
                            </div>
                            <h2>Drop your images here</h2>
                            <p class="drop-hint">or choose files from your device</p>
                            <button class="choose-button itp-choose-button" id="itp-choose-button" type="button">
                                <svg viewBox="0 0 20 20" fill="none" aria-hidden="true">
                                    <path d="M10 13V3m0 0L6.5 6.5M10 3l3.5 3.5M4 12.5v3A1.5 1.5 0 0 0 5.5 17h9a1.5 1.5 0 0 0 1.5-1.5v-3" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/>
                                </svg>
                                Choose Images
                            </button>
                            <p class="file-note">Supports JPG &amp; PNG up to 10 MB each <span aria-hidden="true">·</span> Up to 20 images <span aria-hidden="true">·</span> Combined into one PDF</p>
                        </div>

                        {{-- Image list — shown once ≥1 image is selected --}}
                        <div class="action-card hidden" id="itp-list-card">

                            {{-- Page size selector --}}
                            <div class="itp-options-row">
                                <label class="itp-option-label" for="itp-page-size">Page size</label>
                                <select class="itp-page-size-select" id="itp-page-size" name="page_size">
                                    <option value="a4" selected>A4 (default)</option>
                                    <option value="fit">Fit to image</option>
                                </select>
                            </div>

                            {{-- Thumbnail grid --}}
                            <div class="itp-thumbnail-grid" id="itp-thumbnail-grid" role="list" aria-label="Selected images"></div>

                            {{-- File count summary --}}
                            <p class="itp-count-label" id="itp-count-label">0 images selected</p>

                            <div class="action-buttons-group">
                                <button class="choose-button itp-add-more-button" id="itp-add-more-button" type="button">
                                    <svg viewBox="0 0 20 20" fill="none" aria-hidden="true">
                                        <path d="M10 4v12M4 10h12" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
                                    </svg>
                                    Add more images
                                </button>
                                <button class="convert-button itp-convert-button" id="itp-convert-button" type="button">
                                    <svg viewBox="0 0 20 20" fill="none" aria-hidden="true">
                                        <path d="M4 10h12m0 0l-5-5m5 5l-5 5" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                                    </svg>
                                    Convert to PDF
                                </button>
                                <button class="text-cancel-button" id="itp-clear-button" type="button">Clear all images</button>
                            </div>
                        </div>

                        {{-- Converting state --}}
                        <div class="status-card hidden" id="itp-converting-card">
                            <div class="spinner-ring itp-spinner-ring" aria-hidden="true"></div>
                            <h3>Building your PDF...</h3>
                            <p class="status-subtext">Combining your images into a PDF. This usually takes just a few seconds.</p>
                        </div>

                        {{-- Success / Download state --}}
                        <div class="status-card success-card hidden" id="itp-success-card">
                            <div class="status-icon-circle green" aria-hidden="true">
                                <svg viewBox="0 0 24 24" fill="none"><path d="M5 13l4 4L19 7" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/></svg>
                            </div>
                            <h3>PDF Created!</h3>
                            <p class="status-subtext" id="itp-success-label">Your PDF is ready to download.</p>
                            <div class="action-buttons-group">
                                <a class="download-button itp-download-button" id="itp-download-link" href="#" download>
                                    <svg viewBox="0 0 20 20" fill="none" aria-hidden="true">
                                        <path d="M10 3v10m0 0l3.5-3.5M10 13L6.5 9.5M4 16.5h12" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                                    </svg>
                                    Download PDF
                                </a>
                                <button class="text-cancel-button" id="itp-convert-another-button" type="button">Convert more images</button>
                            </div>
                        </div>

                        {{-- Error state --}}
                        <div class="status-card error-card hidden" id="itp-error-card">
                            <div class="status-icon-circle red" aria-hidden="true">
                                <svg viewBox="0 0 24 24" fill="none"><path d="M12 8v5m0 3.5h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
                            </div>
                            <h3 id="itp-error-title">Conversion Failed</h3>
                            <p class="error-message" id="itp-error-message">An error occurred during conversion.</p>
                            <div class="action-buttons-group">
                                <button class="choose-button itp-try-again-button" id="itp-try-again-button" type="button">Try Again</button>
                            </div>
                        </div>

                        <p class="file-status sr-only" id="itp-file-status" aria-live="polite"></p>
                        <div class="privacy-note">
                            <svg viewBox="0 0 18 18" fill="none" aria-hidden="true">
                                <path d="M9 2.25 14.25 4v4.2c0 3.4-2.25 5.75-5.25 7.55C6 13.95 3.75 11.6 3.75 8.2V4L9 2.25Z" stroke="currentColor" stroke-width="1.4" stroke-linejoin="round"/>
                                <path d="m6.75 8.75 1.5 1.5 3-3.25" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round"/>
                            </svg>
                            Your files stay yours. Uploaded files are converted temporarily and deleted immediately.
                        </div>
                    </div>
                </div><!-- /panel-image-to-pdf -->

                {{-- ── Panel 4: QR Code Generator (new) ──────────────────────── --}}
                <div
                    id="panel-qr-generator"
                    role="tabpanel"
                    aria-labelledby="tab-qr-generator"
                    class="tool-panel hidden"
                >
                    @guest
                    <div class="upload-card">
                        <div class="qr-login-required">
                            <p>Please log in to use the QR Code Generator.</p>
                            <a class="convert-button" href="{{ url('/qr-generator') }}">Log in</a>
                        </div>
                    </div>
                    @else
                    <div class="upload-card">
                        <div class="qr-generator">
                            {{-- Input side --}}
                            <div class="qr-controls">
                                <label class="qr-label" for="qr-text">Enter URL or text</label>
                                <textarea
                                    class="qr-textarea"
                                    id="qr-text"
                                    rows="4"
                                    placeholder="https://example.com"
                                ></textarea>

                                <div class="qr-color-row">
                                    <div class="qr-color-field">
                                        <label class="qr-label" for="qr-color">QR color</label>
                                        <input type="color" id="qr-color" class="qr-color-input" value="#111827">
                                    </div>
                                    <div class="qr-color-field">
                                        <label class="qr-label" for="qr-bg-color">Background</label>
                                        <input type="color" id="qr-bg-color" class="qr-color-input" value="#ffffff">
                                    </div>
                                </div>

                                <button class="convert-button qr-generate-button" id="qr-generate-button" type="button">
                                    <svg viewBox="0 0 20 20" fill="none" aria-hidden="true">
                                        <rect x="2.5" y="2.5" width="6" height="6" rx="1" stroke="currentColor" stroke-width="1.7"/>
                                        <rect x="2.5" y="11.5" width="6" height="6" rx="1" stroke="currentColor" stroke-width="1.7"/>
                                        <rect x="11.5" y="2.5" width="6" height="6" rx="1" stroke="currentColor" stroke-width="1.7"/>
                                        <path d="M11.5 11.5h3v3M17.5 11.5v6M14.5 17.5h3M11.5 17.5v-3" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/>
                                    </svg>
                                    Generate QR Code
                                </button>
                            </div>

                            {{-- Preview side --}}
                            <div class="qr-preview-side">
                                <div class="qr-preview" id="qr-preview">
                                    <div class="qr-code-box" id="qr-code"></div>
                                    <p class="qr-placeholder" id="qr-placeholder">Your QR code will appear here.</p>
                                </div>
                                <a class="download-button qr-download-button hidden" id="qr-download-button" href="#" download="qr-code.png">
                                    <svg viewBox="0 0 20 20" fill="none" aria-hidden="true">
                                        <path d="M10 3v10m0 0l3.5-3.5M10 13L6.5 9.5M4 16.5h12" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                                    </svg>
                                    Download PNG
                                </a>
                            </div>
                        </div>

                        <p class="file-status sr-only" id="qr-file-status" aria-live="polite"></p>
                        <div class="privacy-note">
                            <svg viewBox="0 0 18 18" fill="none" aria-hidden="true">
                                <path d="M9 2.25 14.25 4v4.2c0 3.4-2.25 5.75-5.25 7.55C6 13.95 3.75 11.6 3.75 8.2V4L9 2.25Z" stroke="currentColor" stroke-width="1.4" stroke-linejoin="round"/>
                                <path d="m6.75 8.75 1.5 1.5 3-3.25" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round"/>
                            </svg>
                            QR codes are generated right in your browser — nothing is uploaded.
                        </div>
                    </div>
                    @endguest
                </div><!-- /panel-qr-generator -->

                <div class="trust-line">
                    <span class="trust-check" aria-hidden="true">✓</span> No software to install
                    <span class="trust-divider" aria-hidden="true"></span>
                    <span class="trust-check" aria-hidden="true">✓</span> Works on any device
                </div>
            </div>
            <div class="hero-art" aria-hidden="true">
                <div class="art-orbit orbit-one"></div>
                <div class="art-orbit orbit-two"></div>
                <div class="doc-card doc-word">
                    <div class="doc-fold"></div>
                    <div class="word-label">W</div>
                    <span class="doc-lines"></span><span class="doc-lines short"></span><span class="doc-lines"></span><span class="doc-lines shorter"></span>
                    <span class="doc-caption">WORD DOCUMENT</span>
                </div>
                <div class="convert-arrow"><span>→</span></div>
                <div class="doc-card doc-pdf">
                    <div class="doc-fold"></div>
                    <div class="pdf-label">PDF</div>
                    <span class="doc-lines"></span><span class="doc-lines short"></span><span class="doc-lines"></span><span class="doc-lines shorter"></span>
                    <span class="doc-caption">READY TO SHARE</span>
                </div>
                <div class="art-spark spark-one">✦</div>
                <div class="art-spark spark-two">✧</div>
            </div>
        </section>

        <section class="how-section" id="about">
            <div class="section-heading">
                <span class="section-kicker">HOW IT WORKS</span>
                <h2>Documents, made simple.</h2>
                <p>Getting from Word to PDF — or PDF back to Word — should be the easiest part of your day.</p>
            </div>
            <div class="steps">
                <article class="step-card">
                    <span class="step-number">01</span>
                    <div class="step-icon blue-icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24" fill="none"><path d="M12 15V4m0 0L8 8m4-4 4 4M5 14v4a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-4" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/></svg>
                    </div>
                    <h3>Upload your file</h3>
                    <p>Choose a DOCX or PDF document from your device or drag it into the upload area.</p>
                </article>
                <article class="step-card">
                    <span class="step-number">02</span>
                    <div class="step-icon violet-icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24" fill="none"><path d="M7 4.5h7l4 4v11H7a2 2 0 0 1-2-2v-11a2 2 0 0 1 2-2Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"/><path d="M14 5v4h4M8.5 13h7M8.5 16.5h7" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/></svg>
                    </div>
                    <h3>Convert instantly</h3>
                    <p>Your document is converted server-side, preserving layout, formatting, and content.</p>
                </article>
                <article class="step-card">
                    <span class="step-number">03</span>
                    <div class="step-icon green-icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24" fill="none"><path d="M12 4v11m0 0 4-4m-4 4-4-4M5 16v3a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1v-3" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/></svg>
                    </div>
                    <h3>Download &amp; share</h3>
                    <p>Save your finished file and share it with anyone, on any device.</p>
                </article>
            </div>
        </section>

        <section class="bottom-cta" id="pricing">
            <div>
                <span class="section-kicker">A BETTER WAY TO SHARE</span>
                <h2>Your next conversion is just around the corner.</h2>
            </div>
            <a class="cta-link" href="#tools">Choose a file <span aria-hidden="true">↑</span></a>
        </section>
    </main>

    <footer class="site-footer">
        <a class="brand footer-brand" href="#home">
            <span class="brand-mark" aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="none"><path d="M7 3.75h7l4.25 4.5v12H7a2 2 0 0 1-2-2v-12a2.5 2.5 0 0 1 2-2.5Z" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"/><path d="M14 4v4.5h4M8.5 13h6M8.5 16.5h6" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/></svg>
            </span>
            <span>doculite</span>
        </a>
        <p>Simple tools for documents that go places.</p>
        <span class="copyright">© {{ date('Y') }} DocuLite. All rights reserved.</span>
    </footer>

    @auth
        {{-- Logout confirmation: shared with the dashboard layout (SweetAlert2 is loaded in <head>). --}}
        @include('partials.logout-confirm')

        {{-- Header account dropdown (bound once). --}}
        <script>
            (function () {
                var root = document.querySelector('[data-acct-menu]');
                if (!root || root.dataset.acctBound === '1') { return; }
                root.dataset.acctBound = '1';

                var trigger = root.querySelector('.acct-trigger');
                var menu = root.querySelector('.acct-dropdown');
                if (!trigger || !menu) { return; }

                function setOpen(open, refocus) {
                    menu.hidden = !open;
                    trigger.setAttribute('aria-expanded', open ? 'true' : 'false');
                    if (!open && refocus) { trigger.focus(); }
                }

                trigger.addEventListener('click', function (event) {
                    event.stopPropagation();
                    setOpen(menu.hidden, false);
                });

                menu.addEventListener('click', function (event) {
                    if (event.target.closest('a')) { setOpen(false, false); }
                });

                document.addEventListener('click', function (event) {
                    if (!menu.hidden && !root.contains(event.target)) { setOpen(false, false); }
                });

                document.addEventListener('keydown', function (event) {
                    if (event.key === 'Escape' && !menu.hidden) { setOpen(false, true); }
                });
            })();
        </script>
    @endauth
</body>
</html>
