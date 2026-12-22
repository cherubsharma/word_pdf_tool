<?php

namespace App\Services;

use App\Models\ApplicationSetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Key/value application settings with a single cached map.
 *
 * Reads go cache -> DB -> defaults. A missing table or DB error falls back to
 * defaults (and is not cached). Writes refresh the cache immediately.
 */
class SettingsService
{
    public const CACHE_KEY = 'application_settings';

    private const INT_KEYS = [
        'word_to_pdf_max_kb', 'pdf_to_word_max_kb', 'image_to_pdf_max_kb',
        'image_to_pdf_max_count', 'qr_max_length',
    ];

    private const TYPES = [
        'app_name' => 'string', 'tagline' => 'string', 'support_email' => 'email',
        'support_phone' => 'string', 'footer_copyright' => 'string',
        'logo_path' => 'image', 'favicon_path' => 'image',
        'word_to_pdf_max_kb' => 'integer', 'pdf_to_word_max_kb' => 'integer',
        'image_to_pdf_max_kb' => 'integer', 'image_to_pdf_max_count' => 'integer',
        'qr_max_length' => 'integer',
    ];

    /** Per-request memo so repeated reads don't even hit the cache store. */
    private ?array $memo = null;

    public function defaults(): array
    {
        return [
            'app_name'               => 'DocuLite',
            'tagline'                => 'Fast, simple document tools',
            'support_email'          => null,
            'support_phone'          => null,
            'footer_copyright'       => '© ' . date('Y') . ' DocuLite. All rights reserved.',
            'logo_path'              => null,
            'favicon_path'           => null,
            'word_to_pdf_max_kb'     => 25600,
            'pdf_to_word_max_kb'     => 25600,
            'image_to_pdf_max_kb'    => 10240,
            'image_to_pdf_max_count' => 20,
            'qr_max_length'          => 2000, // soft, client-side only; NOT server-enforced
        ];
    }

    /** All settings merged over defaults. */
    public function all(): array
    {
        if ($this->memo !== null) {
            return $this->memo;
        }

        $defaults = $this->defaults();

        try {
            $stored = Cache::rememberForever(self::CACHE_KEY, function () {
                return ApplicationSetting::query()->pluck('value', 'key')->all();
            });
        } catch (Throwable $e) {
            // Missing table / DB down: serve defaults, do not memoise or cache.
            return $defaults;
        }

        $merged = $defaults;
        foreach ($stored as $key => $value) {
            if (! array_key_exists($key, $defaults)) {
                continue;
            }
            if ($value === null || $value === '') {
                // Explicitly cleared nullable string settings stay null;
                // integers fall back to their default.
                if (! in_array($key, self::INT_KEYS, true)) {
                    $merged[$key] = null;
                }
                continue;
            }
            $merged[$key] = in_array($key, self::INT_KEYS, true) ? (int) $value : $value;
        }

        return $this->memo = $merged;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $all = $this->all();

        return array_key_exists($key, $all) && $all[$key] !== null ? $all[$key] : $default;
    }

    public function int(string $key): int
    {
        return (int) $this->get($key, $this->defaults()[$key] ?? 0);
    }

    public function set(string $key, mixed $value, ?string $type = null): void
    {
        $this->setMany([$key => $value], $type ? [$key => $type] : []);
    }

    /** Persist several settings; unknown keys are ignored. */
    public function setMany(array $values, array $types = []): void
    {
        $values = array_intersect_key($values, $this->defaults());

        DB::transaction(function () use ($values, $types) {
            foreach ($values as $key => $value) {
                ApplicationSetting::updateOrCreate(
                    ['key' => $key],
                    [
                        'value' => $value === null ? null : (string) $value,
                        'type'  => $types[$key] ?? self::TYPES[$key] ?? null,
                    ]
                );
            }
        });

        $this->flush();
    }

    public function flush(): void
    {
        $this->memo = null;
        Cache::forget(self::CACHE_KEY);
    }
}
