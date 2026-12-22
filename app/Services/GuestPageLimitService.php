<?php

namespace App\Services;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Throwable;

/**
 * Server-side guest page-limit policy (max 10 pages per conversion request).
 * Every check* method returns null when the request is allowed, or a safe
 * 422 JSON response otherwise. Authenticated users must skip these checks.
 */
class GuestPageLimitService
{
    public const MAX_GUEST_PAGES = 10;

    public const MESSAGE = 'Your document contains more than 10 pages. Please log in to convert larger documents.';

    public const UNVERIFIED_MESSAGE = 'We could not verify the page count of this document. Please check the file or log in to continue.';

    public function __construct(private PdfPageCounter $counter) {}

    public function isGuest(): bool
    {
        return ! Auth::check();
    }

    public function pdfPages(string $bytes): ?int
    {
        return $this->counter->count($bytes);
    }

    public function checkPdfBytes(string $bytes, string $field = 'file'): ?JsonResponse
    {
        $pages = $this->pdfPages($bytes);

        if ($pages === null) {
            return $this->reject(self::UNVERIFIED_MESSAGE, $field);
        }

        return $pages > self::MAX_GUEST_PAGES ? $this->reject(self::MESSAGE, $field) : null;
    }

    public function checkPdfUpload(UploadedFile $file, string $field = 'file'): ?JsonResponse
    {
        try {
            $path  = $file->getRealPath();
            $bytes = ($path !== false && is_file($path)) ? @file_get_contents($path) : false;
        } catch (Throwable) {
            $bytes = false;
        }

        if ($bytes === false) {
            return $this->reject(self::UNVERIFIED_MESSAGE, $field);
        }

        return $this->checkPdfBytes($bytes, $field);
    }

    public function checkImageCount(int $count, string $field = 'images'): ?JsonResponse
    {
        return $count > self::MAX_GUEST_PAGES ? $this->reject(self::MESSAGE, $field) : null;
    }

    private function reject(string $message, string $field): JsonResponse
    {
        return response()->json([
            'success'        => false,
            'message'        => $message,
            'errors'         => [$field => [$message]],
            'login_required' => true,
            'login_url'      => route('login'),
        ], 422);
    }
}
