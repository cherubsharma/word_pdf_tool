<?php

namespace App\Http\Controllers\Owner;

use App\Http\Controllers\Controller;
use App\Services\ImageToPdfService;
use App\Services\SettingsService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Throwable;

/**
 * Owner Application Settings.
 *
 * Authorization is enforced at the route level (auth + active + role:owner).
 * Only whitelisted, validated values are persisted; no ids or paths are read
 * from the request, and there are no controls for .env/APP_KEY/DB/mail/session.
 */
class ApplicationSettingController extends Controller
{
    private const BRANDING_DIR = 'branding';

    public function edit(SettingsService $settings): View
    {
        $all = $settings->all();
        $disk = Storage::disk('public');

        $urlFor = function (?string $path) use ($disk): ?string {
            return $path && str_starts_with($path, self::BRANDING_DIR . '/') && $disk->exists($path)
                ? '/storage/' . $path // host-relative: independent of APP_URL / port
                : null;
        };

        // Read-only whitelist. Nothing else (no credentials, host, paths, keys).
        $systemInfo = [
            'Application name'   => $all['app_name'],
            'Laravel version'    => app()->version(),
            'PHP version'        => PHP_VERSION,
            'Environment'        => app()->environment(),
            'Database driver'    => config('database.default'),
            'Timezone'           => config('app.timezone'),
            'Application status' => app()->isDownForMaintenance() ? 'Maintenance' : 'Operational',
        ];

        return view('dashboard.settings.edit', [
            'settings'      => $all,
            'logoUrl'       => $urlFor($all['logo_path']),
            'faviconUrl'    => $urlFor($all['favicon_path']),
            'systemInfo'    => $systemInfo,
            'maxImageCount' => ImageToPdfService::MAX_IMAGES,
        ]);
    }

    /**
     * General settings. Optional fields submitted empty are an explicit clear
     * (stored as null, so the default/fallback applies); optional fields absent
     * from the request are left untouched.
     */
    public function updateGeneral(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'app_name'         => ['required', 'string', 'max:150'],
            'tagline'          => ['nullable', 'string', 'max:255'],
            'support_email'    => ['nullable', 'email', 'max:150'],
            'support_phone'    => ['nullable', 'string', 'max:40'],
            'footer_copyright' => ['nullable', 'string', 'max:255'],
        ]);

        $values = [];
        foreach ($validated as $key => $value) {
            $value = is_string($value) ? trim($value) : $value;
            $values[$key] = $value === '' ? null : $value;
        }

        app(SettingsService::class)->setMany($values);

        return redirect()
            ->route('owner.settings.edit')
            ->with('status', 'General settings saved.')
            ->with('tab', 'general');
    }

    /**
     * Branding. Safe order: store new file(s) -> update DB -> only then delete
     * old file(s). On any failure the new files are removed and the old
     * branding stays in place.
     */
    public function updateBranding(Request $request): RedirectResponse
    {
        $request->validate([
            'logo'    => ['nullable', 'file', 'mimes:png,jpg,jpeg,svg,webp', 'max:2048'],
            'favicon' => ['nullable', 'file', 'mimes:png,ico,svg', 'max:2048'],
        ]);

        $settings = app(SettingsService::class);
        $disk = Storage::disk('public');
        $current = $settings->all();

        $newPaths = [];  // setting key => new relative path
        $oldPaths = [];  // old relative paths to delete after success

        try {
            foreach (['logo' => 'logo_path', 'favicon' => 'favicon_path'] as $input => $key) {
                $file = $request->file($input);
                if (! $file || ! $file->isValid()) {
                    continue;
                }
                $path = $file->store(self::BRANDING_DIR, 'public'); // server-generated name
                if (! $path) {
                    throw new \RuntimeException('Upload could not be stored.');
                }
                $newPaths[$key] = $path;
                $oldPaths[$key] = $current[$key];
            }

            if ($newPaths !== []) {
                $settings->setMany($newPaths, ['logo_path' => 'image', 'favicon_path' => 'image']);
            }
        } catch (Throwable $e) {
            report($e);
            foreach ($newPaths as $path) {
                try {
                    $disk->delete($path);
                } catch (Throwable $ignored) {
                }
            }

            return redirect()
                ->route('owner.settings.edit')
                ->with('error', 'Branding could not be saved. Your existing branding was kept.')
                ->with('tab', 'branding');
        }

        // DB updated: now remove replaced files (only our own branding files).
        foreach ($oldPaths as $key => $old) {
            if ($old && $old !== $newPaths[$key] && str_starts_with($old, self::BRANDING_DIR . '/')) {
                try {
                    $disk->delete($old);
                } catch (Throwable $e) {
                    report($e);
                }
            }
        }

        return redirect()
            ->route('owner.settings.edit')
            ->with('status', $newPaths === [] ? 'No new files selected.' : 'Branding saved.')
            ->with('tab', 'branding');
    }

    /**
     * Conversion limits. Enforced by the converter controllers' validators.
     * qr_max_length is stored/displayed only: the QR generator is client-side
     * and the server cannot enforce it. The image count is capped at the
     * ImageToPdfService ceiling, which this module must not raise.
     */
    public function updateConversion(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'word_to_pdf_max_kb'     => ['required', 'integer', 'min:1', 'max:51200'],
            'pdf_to_word_max_kb'     => ['required', 'integer', 'min:1', 'max:51200'],
            'image_to_pdf_max_kb'    => ['required', 'integer', 'min:1', 'max:51200'],
            'image_to_pdf_max_count' => ['required', 'integer', 'min:1', 'max:' . ImageToPdfService::MAX_IMAGES],
            'qr_max_length'          => ['required', 'integer', 'min:1', 'max:10000'],
        ]);

        app(SettingsService::class)->setMany($validated);

        return redirect()
            ->route('owner.settings.edit')
            ->with('status', 'Conversion settings saved.')
            ->with('tab', 'conversion');
    }
}
