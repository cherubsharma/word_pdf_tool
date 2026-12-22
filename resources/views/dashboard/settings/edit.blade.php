@extends('layouts.dashboard')

@section('title', 'Application Settings')
@section('topbar-title', 'Application Settings')
@section('nav-settings-active', 'is-active')

@section('content')
    @php
        // Reopen the tab the user was working in (server-driven, no framework).
        $activeTab = session('tab');
        if (! $activeTab) {
            if ($errors->hasAny(['logo', 'favicon'])) {
                $activeTab = 'branding';
            } elseif ($errors->hasAny(['word_to_pdf_max_kb', 'pdf_to_word_max_kb', 'image_to_pdf_max_kb', 'image_to_pdf_max_count', 'qr_max_length'])) {
                $activeTab = 'conversion';
            } else {
                $activeTab = 'general';
            }
        }
        $tabs = ['general' => 'General', 'branding' => 'Branding', 'conversion' => 'Conversion Settings', 'system' => 'System Information'];
    @endphp

    <div class="dash-welcome">
        <h1>Application Settings</h1>
        <p>Manage general details, branding, and conversion limits.</p>
    </div>

    @if (session('status'))
        <div class="dash-flash is-success">{{ session('status') }}</div>
    @endif
    @if (session('error'))
        <div class="dash-flash is-error">{{ session('error') }}</div>
    @endif

    <div class="dash-tabs" role="tablist" aria-label="Settings sections">
        @foreach ($tabs as $id => $label)
            <button type="button" class="dash-tab {{ $activeTab === $id ? 'is-active' : '' }}"
                    role="tab" id="tab-{{ $id }}" data-tab="{{ $id }}"
                    aria-controls="pane-{{ $id }}" aria-selected="{{ $activeTab === $id ? 'true' : 'false' }}">{{ $label }}</button>
        @endforeach
    </div>

    {{-- ── General ─────────────────────────────────────────────────────── --}}
    <section class="dash-panel dash-form-panel dash-tab-pane" id="pane-general" role="tabpanel" aria-labelledby="tab-general" @if($activeTab !== 'general') hidden @endif>
        <h2>General settings</h2>
        <p class="dash-panel-sub">Clearing an optional field and saving removes its saved value.</p>

        <form id="general-form" method="POST" action="{{ route('owner.settings.general') }}" class="dash-form" novalidate>
            @csrf
            @method('PATCH')

            <div class="dash-field">
                <label class="dash-label" for="app_name">Application name</label>
                <input class="dash-input @error('app_name') is-invalid @enderror" id="app_name" name="app_name" type="text"
                       value="{{ old('app_name', $settings['app_name']) }}" maxlength="150" required>
                @error('app_name') <span class="dash-field-error">{{ $message }}</span> @enderror
            </div>

            <div class="dash-field">
                <label class="dash-label" for="tagline">Tagline</label>
                <input class="dash-input @error('tagline') is-invalid @enderror" id="tagline" name="tagline" type="text"
                       value="{{ old('tagline', $settings['tagline']) }}" maxlength="255">
                @error('tagline') <span class="dash-field-error">{{ $message }}</span> @enderror
            </div>

            <div class="dash-field">
                <label class="dash-label" for="support_email">Support email</label>
                <input class="dash-input @error('support_email') is-invalid @enderror" id="support_email" name="support_email" type="email"
                       value="{{ old('support_email', $settings['support_email']) }}" maxlength="150">
                @error('support_email') <span class="dash-field-error">{{ $message }}</span> @enderror
            </div>

            <div class="dash-field">
                <label class="dash-label" for="support_phone">Support contact number (optional)</label>
                <input class="dash-input @error('support_phone') is-invalid @enderror" id="support_phone" name="support_phone" type="text"
                       value="{{ old('support_phone', $settings['support_phone']) }}" maxlength="40">
                @error('support_phone') <span class="dash-field-error">{{ $message }}</span> @enderror
            </div>

            <div class="dash-field">
                <label class="dash-label" for="footer_copyright">Footer copyright text</label>
                <input class="dash-input @error('footer_copyright') is-invalid @enderror" id="footer_copyright" name="footer_copyright" type="text"
                       value="{{ old('footer_copyright', $settings['footer_copyright']) }}" maxlength="255">
                @error('footer_copyright') <span class="dash-field-error">{{ $message }}</span> @enderror
            </div>

            <div class="dash-form-actions">
                <button class="dash-cta" type="submit">Save changes</button>
                <button class="dash-btn-secondary" type="reset">Reset to saved</button>
            </div>
        </form>
    </section>

    {{-- ── Branding ────────────────────────────────────────────────────── --}}
    <section class="dash-panel dash-form-panel dash-tab-pane" id="pane-branding" role="tabpanel" aria-labelledby="tab-branding" @if($activeTab !== 'branding') hidden @endif>
        <h2>Branding</h2>
        <p class="dash-panel-sub">Upload a logo and favicon. Leave a field empty to keep the current file.</p>

        <form id="branding-form" method="POST" action="{{ route('owner.settings.branding') }}" enctype="multipart/form-data" class="dash-form" novalidate>
            @csrf

            <div class="dash-preview-grid">
                <div class="dash-preview-card">
                    <strong>Logo</strong>
                    <div class="dash-preview-box">
                        @if ($logoUrl)
                            <img class="dash-preview" id="logo-preview" src="{{ $logoUrl }}" alt="Current logo" data-saved="{{ $logoUrl }}">
                        @else
                            <img class="dash-preview" id="logo-preview" src="" alt="" hidden data-saved="">
                            <span id="logo-default" class="dash-hint">Default DocuLite mark in use.</span>
                        @endif
                    </div>
                    <label class="dash-label" for="logo">Replace logo</label>
                    <input class="dash-input @error('logo') is-invalid @enderror" id="logo" name="logo" type="file"
                           accept=".png,.jpg,.jpeg,.svg,.webp,image/png,image/jpeg,image/svg+xml,image/webp">
                    <span class="dash-hint">PNG, JPG, SVG or WebP, up to 2 MB.</span>
                    @error('logo') <span class="dash-field-error">{{ $message }}</span> @enderror
                </div>

                <div class="dash-preview-card">
                    <strong>Favicon</strong>
                    <div class="dash-preview-box">
                        @if ($faviconUrl)
                            <img class="dash-preview" id="favicon-preview" src="{{ $faviconUrl }}" alt="Current favicon" data-saved="{{ $faviconUrl }}">
                        @else
                            <img class="dash-preview" id="favicon-preview" src="" alt="" hidden data-saved="">
                            <span id="favicon-default" class="dash-hint">Default favicon in use.</span>
                        @endif
                    </div>
                    <label class="dash-label" for="favicon">Replace favicon</label>
                    <input class="dash-input @error('favicon') is-invalid @enderror" id="favicon" name="favicon" type="file"
                           accept=".png,.ico,.svg,image/png,image/x-icon,image/svg+xml">
                    <span class="dash-hint">PNG, ICO or SVG, up to 2 MB.</span>
                    @error('favicon') <span class="dash-field-error">{{ $message }}</span> @enderror
                </div>
            </div>

            <div class="dash-form-actions">
                <button class="dash-cta" type="submit">Save changes</button>
                <button class="dash-btn-secondary" type="reset" id="branding-reset">Reset to saved</button>
            </div>
        </form>
    </section>

    {{-- ── Conversion ──────────────────────────────────────────────────── --}}
    <section class="dash-panel dash-form-panel dash-tab-pane" id="pane-conversion" role="tabpanel" aria-labelledby="tab-conversion" @if($activeTab !== 'conversion') hidden @endif>
        <h2>Conversion settings</h2>
        <p class="dash-panel-sub">Limits are enforced by the server when files are uploaded. Allowed file types are not configurable.</p>

        <form id="conversion-form" method="POST" action="{{ route('owner.settings.conversion') }}" class="dash-form" novalidate>
            @csrf
            @method('PATCH')

            <div class="dash-field">
                <label class="dash-label" for="word_to_pdf_max_kb">Word to PDF: max file size (KB)</label>
                <input class="dash-input @error('word_to_pdf_max_kb') is-invalid @enderror" id="word_to_pdf_max_kb" name="word_to_pdf_max_kb" type="number" min="1" max="51200" step="1"
                       value="{{ old('word_to_pdf_max_kb', $settings['word_to_pdf_max_kb']) }}" required>
                <span class="dash-hint">1 to 51200 KB. Default 25600 (25 MB).</span>
                @error('word_to_pdf_max_kb') <span class="dash-field-error">{{ $message }}</span> @enderror
            </div>

            <div class="dash-field">
                <label class="dash-label" for="pdf_to_word_max_kb">PDF to Word: max file size (KB)</label>
                <input class="dash-input @error('pdf_to_word_max_kb') is-invalid @enderror" id="pdf_to_word_max_kb" name="pdf_to_word_max_kb" type="number" min="1" max="51200" step="1"
                       value="{{ old('pdf_to_word_max_kb', $settings['pdf_to_word_max_kb']) }}" required>
                <span class="dash-hint">1 to 51200 KB. Default 25600 (25 MB).</span>
                @error('pdf_to_word_max_kb') <span class="dash-field-error">{{ $message }}</span> @enderror
            </div>

            <div class="dash-field">
                <label class="dash-label" for="image_to_pdf_max_kb">Image to PDF: max size per image (KB)</label>
                <input class="dash-input @error('image_to_pdf_max_kb') is-invalid @enderror" id="image_to_pdf_max_kb" name="image_to_pdf_max_kb" type="number" min="1" max="51200" step="1"
                       value="{{ old('image_to_pdf_max_kb', $settings['image_to_pdf_max_kb']) }}" required>
                <span class="dash-hint">1 to 51200 KB. Default 10240 (10 MB).</span>
                @error('image_to_pdf_max_kb') <span class="dash-field-error">{{ $message }}</span> @enderror
            </div>

            <div class="dash-field">
                <label class="dash-label" for="image_to_pdf_max_count">Image to PDF: max images per request</label>
                <input class="dash-input @error('image_to_pdf_max_count') is-invalid @enderror" id="image_to_pdf_max_count" name="image_to_pdf_max_count" type="number" min="1" max="{{ $maxImageCount }}" step="1"
                       value="{{ old('image_to_pdf_max_count', $settings['image_to_pdf_max_count']) }}" required>
                <span class="dash-hint">1 to {{ $maxImageCount }} (the converter's built-in ceiling). Default 20.</span>
                @error('image_to_pdf_max_count') <span class="dash-field-error">{{ $message }}</span> @enderror
            </div>

            <div class="dash-field">
                <label class="dash-label" for="qr_max_length">QR Generator: max input length (characters)</label>
                <input class="dash-input @error('qr_max_length') is-invalid @enderror" id="qr_max_length" name="qr_max_length" type="number" min="1" max="10000" step="1"
                       value="{{ old('qr_max_length', $settings['qr_max_length']) }}" required>
                <span class="dash-hint">Stored only. The QR generator runs in the browser, so this limit is not enforced by the server.</span>
                @error('qr_max_length') <span class="dash-field-error">{{ $message }}</span> @enderror
            </div>

            <div class="dash-form-actions">
                <button class="dash-cta" type="submit">Save changes</button>
                <button class="dash-btn-secondary" type="reset">Reset to saved</button>
            </div>
        </form>
    </section>

    {{-- ── System information (read-only) ──────────────────────────────── --}}
    <section class="dash-panel dash-form-panel dash-tab-pane" id="pane-system" role="tabpanel" aria-labelledby="tab-system" @if($activeTab !== 'system') hidden @endif>
        <h2>System information</h2>
        <p class="dash-panel-sub">Read-only. These values cannot be changed here.</p>
        <table class="dash-info-table">
            <tbody>
            @foreach ($systemInfo as $label => $value)
                <tr><th scope="row">{{ $label }}</th><td>{{ $value }}</td></tr>
            @endforeach
            </tbody>
        </table>
    </section>

    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/jquery-validation@1.21.0/dist/jquery.validate.min.js"></script>
    <script>
        (function () {
            // Tabs.
            var tabs = document.querySelectorAll('.dash-tab');
            function show(id) {
                tabs.forEach(function (t) {
                    var on = t.getAttribute('data-tab') === id;
                    t.classList.toggle('is-active', on);
                    t.setAttribute('aria-selected', on ? 'true' : 'false');
                    document.getElementById('pane-' + t.getAttribute('data-tab')).hidden = !on;
                });
            }
            tabs.forEach(function (t) {
                t.addEventListener('click', function () { show(t.getAttribute('data-tab')); });
            });

            // Branding: client-side preview before saving.
            function wirePreview(inputId, imgId, defId) {
                var input = document.getElementById(inputId);
                var img = document.getElementById(imgId);
                var def = document.getElementById(defId);
                if (!input || !img) return;
                input.addEventListener('change', function () {
                    var f = input.files && input.files[0];
                    if (!f || !/^image\//.test(f.type)) return;
                    var reader = new FileReader();
                    reader.onload = function (e) {
                        img.src = e.target.result;
                        img.alt = 'Selected file preview';
                        img.hidden = false;
                        if (def) def.hidden = true;
                    };
                    reader.readAsDataURL(f);
                });
            }
            wirePreview('logo', 'logo-preview', 'logo-default');
            wirePreview('favicon', 'favicon-preview', 'favicon-default');

            var reset = document.getElementById('branding-reset');
            if (reset) {
                reset.addEventListener('click', function () {
                    [['logo-preview', 'logo-default'], ['favicon-preview', 'favicon-default']].forEach(function (p) {
                        var img = document.getElementById(p[0]);
                        var def = document.getElementById(p[1]);
                        var saved = img.getAttribute('data-saved');
                        if (saved) { img.src = saved; } else { img.hidden = true; img.removeAttribute('src'); if (def) def.hidden = false; }
                    });
                });
            }

            if (window.jQuery && jQuery.fn.validate) {
                var common = {
                    errorClass: 'is-invalid',
                    errorElement: 'span',
                    highlight: function (el) { jQuery(el).addClass('is-invalid'); },
                    unhighlight: function (el) { jQuery(el).removeClass('is-invalid'); },
                    errorPlacement: function (error, element) {
                        error.addClass('dash-field-error');
                        error.insertAfter(element.nextAll('.dash-hint').last().length ? element.nextAll('.dash-hint').last() : element);
                    }
                };
                var intRule = function (max) { return { required: true, digits: true, min: 1, max: max }; };

                jQuery('#general-form').validate(jQuery.extend({}, common, {
                    rules: {
                        app_name: { required: true, maxlength: 150 },
                        tagline: { maxlength: 255 },
                        support_email: { email: true, maxlength: 150 },
                        support_phone: { maxlength: 40 },
                        footer_copyright: { maxlength: 255 }
                    },
                    messages: {
                        app_name: { required: 'Please enter the application name.' },
                        support_email: { email: 'Please enter a valid email address.' }
                    }
                }));

                jQuery('#conversion-form').validate(jQuery.extend({}, common, {
                    rules: {
                        word_to_pdf_max_kb: intRule(51200),
                        pdf_to_word_max_kb: intRule(51200),
                        image_to_pdf_max_kb: intRule(51200),
                        image_to_pdf_max_count: intRule({{ (int) $maxImageCount }}),
                        qr_max_length: intRule(10000)
                    }
                }));
            }
        })();
    </script>
@endsection
