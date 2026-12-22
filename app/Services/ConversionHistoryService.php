<?php

namespace App\Services;

use App\Models\ConversionHistory;
use Illuminate\Support\Facades\Auth;
use Throwable;

/**
 * Records conversion/generation activity for the four converter tools.
 *
 * Design contract:
 *  - Attribution is ALWAYS the authenticated user (Auth::id()); NEVER request
 *    input. Guests are not recorded (startForAuthUser returns null, and the
 *    mark* methods are no-ops on null).
 *  - Every method swallows its own errors (report + continue) so a tracking
 *    failure can NEVER break the conversion response the controller returns.
 *  - Only metadata is stored. Filenames are reduced to basename(); error
 *    messages are short, caller-supplied, pre-sanitized strings.
 */
class ConversionHistoryService
{
    /**
     * Begin tracking a conversion for the authenticated user.
     *
     * Returns null for guests (not recorded). On success returns a persisted
     * row with status 'processing'. Any failure is logged and null is returned
     * so the caller's conversion proceeds unaffected.
     *
     * @param  array{original_filename?: ?string, file_size?: ?int, image_count?: ?int}  $meta
     */
    public function startForAuthUser(string $tool, array $meta = []): ?ConversionHistory
    {
        try {
            if (! Auth::check()) {
                return null;
            }

            $history = new ConversionHistory([
                'tool'              => $tool,
                'original_filename' => $this->sanitizeFilename($meta['original_filename'] ?? null),
                'file_size'         => $meta['file_size'] ?? null,
                'image_count'       => $meta['image_count'] ?? null,
                'status'            => 'processing',
            ]);

            // Attribution is set explicitly — NEVER mass-assigned, never from
            // request input.
            $history->user_id = Auth::id();
            $history->save();

            return $history;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * Mark a tracked conversion as completed with output metadata. No-op if the
     * history row is null (guest or a failed start).
     *
     * @param  array{output_filename?: ?string, output_size?: ?int, duration_ms?: ?int}  $meta
     */
    public function markCompleted(?ConversionHistory $history, array $meta = []): void
    {
        if ($history === null) {
            return;
        }

        try {
            $history->status          = 'completed';
            $history->output_filename = $this->sanitizeFilename($meta['output_filename'] ?? null);
            $history->output_size     = $meta['output_size'] ?? null;
            $history->duration_ms     = $meta['duration_ms'] ?? null;
            $history->save();
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Mark a tracked conversion as failed with a short, pre-sanitized message.
     * No-op if the history row is null.
     *
     * The caller is responsible for passing a generic, safe string (e.g.
     * 'Conversion failed.') — this method never receives or stores raw
     * exception messages, stack traces, or filesystem paths.
     */
    public function markFailed(?ConversionHistory $history, string $safeMessage): void
    {
        if ($history === null) {
            return;
        }

        try {
            $history->status        = 'failed';
            $history->error_message = $this->sanitizeMessage($safeMessage);
            $history->save();
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Record a successful QR generation event for the authenticated user.
     *
     * Debounced: if an identical qr_generator row for this user was created
     * within the last ~3 seconds, no new row is created (returns the existing
     * one). Guests are not recorded (returns null). No payload is ever stored.
     */
    public function recordQrForAuthUser(): ?ConversionHistory
    {
        try {
            if (! Auth::check()) {
                return null;
            }

            $recent = ConversionHistory::query()
                ->where('user_id', Auth::id())
                ->where('tool', 'qr_generator')
                ->where('created_at', '>=', now()->subSeconds(3))
                ->latest('id')
                ->first();

            if ($recent !== null) {
                return $recent;
            }

            $history = new ConversionHistory([
                'tool'   => 'qr_generator',
                'status' => 'completed',
            ]);
            $history->user_id = Auth::id();
            $history->save();

            return $history;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * Reduce a filename to its basename so no tmp/absolute path is stored.
     * Null-safe.
     */
    public function sanitizeFilename(?string $name): ?string
    {
        if ($name === null || $name === '') {
            return null;
        }

        // Normalise both separators, then take the final segment.
        $normalized = str_replace('\\', '/', $name);

        return basename($normalized);
    }

    /**
     * Defensive trim of the stored failure message. Callers already pass a
     * generic safe string; this just caps length as a belt-and-braces guard.
     */
    private function sanitizeMessage(string $message): string
    {
        $message = trim($message);

        return mb_substr($message, 0, 255);
    }
}
