<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Metadata-only record of a single conversion/generation event.
 *
 * SECURITY: `user_id` is deliberately EXCLUDED from $fillable. Attribution is
 * always set explicitly from the authenticated user (auth()->id()) in the
 * tracking service — never mass-assigned from request input, so a client can
 * never create a record attributed to another user.
 *
 * PRIVACY: this model only ever holds metadata (basename filenames, byte
 * sizes, counts, durations, a sanitized status/error string). It never stores
 * file contents, extracted text, QR payloads, credentials, or server paths.
 */
class ConversionHistory extends Model
{
    protected $table = 'conversion_histories';

    /**
     * Mass-assignable attributes. NOTE: `user_id` is intentionally absent.
     *
     * @var list<string>
     */
    protected $fillable = [
        'tool',
        'original_filename',
        'output_filename',
        'status',
        'file_size',
        'output_size',
        'image_count',
        'duration_ms',
        'error_message',
    ];

    /**
     * The four tracked tool keys.
     */
    public const TOOLS = [
        'word_to_pdf',
        'pdf_to_word',
        'image_to_pdf',
        'qr_generator',
    ];

    /**
     * The tracked status values.
     */
    public const STATUSES = [
        'pending',
        'processing',
        'completed',
        'failed',
    ];

    protected function casts(): array
    {
        return [
            'file_size'   => 'integer',
            'output_size' => 'integer',
            'image_count' => 'integer',
            'duration_ms' => 'integer',
        ];
    }

    /**
     * The user this record is attributed to (null if the user was deleted).
     *
     * @return BelongsTo<User, ConversionHistory>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Human-readable label for the tool key.
     */
    public function toolLabel(): string
    {
        return self::toolLabelFor($this->tool);
    }

    /**
     * Static tool-key -> display label map helper.
     */
    public static function toolLabelFor(?string $tool): string
    {
        return match ($tool) {
            'word_to_pdf'  => 'Word to PDF',
            'pdf_to_word'  => 'PDF to Word',
            'image_to_pdf' => 'Image to PDF',
            'qr_generator' => 'QR Generator',
            default        => (string) $tool,
        };
    }

    /**
     * Apply the shared optional filters (tool, status, date range) used by both
     * the owner and user history pages. Unknown enum values are ignored rather
     * than erroring, matching the forgiving search UX elsewhere in the app.
     *
     * @param  Builder<ConversionHistory>  $query
     * @param  array<string, mixed>  $filters
     * @return Builder<ConversionHistory>
     */
    public function scopeFilter(Builder $query, array $filters): Builder
    {
        $tool = $filters['tool'] ?? null;
        if (is_string($tool) && in_array($tool, self::TOOLS, true)) {
            $query->where('tool', $tool);
        }

        $status = $filters['status'] ?? null;
        if (is_string($status) && in_array($status, self::STATUSES, true)) {
            $query->where('status', $status);
        }

        $from = $filters['date_from'] ?? null;
        if (is_string($from) && $from !== '') {
            $query->whereDate('created_at', '>=', $from);
        }

        $to = $filters['date_to'] ?? null;
        if (is_string($to) && $to !== '') {
            $query->whereDate('created_at', '<=', $to);
        }

        return $query;
    }

    /**
     * Human-readable byte size (metadata only).
     */
    public static function humanSize(?int $bytes): string
    {
        if ($bytes === null) {
            return '—';
        }
        if ($bytes < 1024) {
            return $bytes . ' B';
        }
        $units = ['KB', 'MB', 'GB', 'TB'];
        $value = $bytes / 1024;
        $i = 0;
        while ($value >= 1024 && $i < count($units) - 1) {
            $value /= 1024;
            $i++;
        }

        return round($value, 1) . ' ' . $units[$i];
    }

    /**
     * Human-readable duration from milliseconds.
     */
    public static function humanDuration(?int $ms): string
    {
        if ($ms === null) {
            return '—';
        }
        if ($ms < 1000) {
            return $ms . ' ms';
        }

        return round($ms / 1000, 2) . ' s';
    }
}
