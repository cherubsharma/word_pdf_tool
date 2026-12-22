<?php

namespace App\Http\Controllers;

use App\Services\ConversionHistoryService;
use App\Services\GuestPageLimitService;
use App\Services\ImageToPdfService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Throwable;

class ImageToPdfController extends Controller
{
    public function __construct(
        protected ImageToPdfService $service,
        protected ConversionHistoryService $history,
        protected GuestPageLimitService $guestLimit
    ) {}

    /**
     * Convert uploaded images to a PDF and stream the result as a download.
     *
     * Accepts:
     *  - images[]   : 1–20 JPG/JPEG/PNG files, each ≤ 10 MB
     *  - page_size  : 'a4' (default) | 'fit'
     */
    public function convert(Request $request): Response|JsonResponse
    {
        $start      = microtime(true);
        $settings   = app(\App\Services\SettingsService::class);
        // The service itself hard-caps at MAX_IMAGES, so never allow more than that here.
        $maxImages  = min($settings->int('image_to_pdf_max_count'), ImageToPdfService::MAX_IMAGES);
        $maxKb      = $settings->int('image_to_pdf_max_kb');  // default 10240 KB

        // ── Validation ───────────────────────────────────────────────────
        $validator = Validator::make($request->all(), [
            'images'            => ['required', 'array', 'min:1', "max:{$maxImages}"],
            'images.*'          => [
                'required',
                'file',
                "max:{$maxKb}",
                'extensions:jpg,jpeg,png',
                'mimes:jpeg,png',
            ],
            'page_size'         => ['nullable', 'string', 'in:a4,fit'],
        ], [
            'images.required'   => 'Please select at least one image to convert.',
            'images.array'      => 'Invalid images payload.',
            'images.min'        => 'Please select at least one image.',
            'images.max'        => "You may upload at most {$maxImages} images at a time.",
            'images.*.required' => 'Each uploaded item must be a valid image file.',
            'images.*.file'     => 'Each uploaded item must be a valid image file.',
            'images.*.max'      => 'Each image must not exceed ' . round($maxKb / 1024, 1) . ' MB.',
            'images.*.extensions' => 'Only JPG, JPEG, and PNG images are supported.',
            'images.*.mimes'    => 'Only JPG, JPEG, and PNG images are supported.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first(),
                'errors'  => $validator->errors(),
            ], 422);
        }

        $files    = $request->file('images');   // array of UploadedFile, order preserved
        $pageSize = $request->input('page_size', 'a4');

        // ── Belt-and-braces extension check ──────────────────────────────
        foreach ($files as $file) {
            $ext = strtolower($file->getClientOriginalExtension());
            if (!in_array($ext, ImageToPdfService::ALLOWED_EXTS, true)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid file type. Only JPG, JPEG, and PNG files are accepted.',
                ], 422);
            }
            // Basic image header validation via GD
            $tmpPath = $file->getRealPath();
            if ($tmpPath !== false && is_file($tmpPath)) {
                $info = @\getimagesize($tmpPath);
                if ($info === false) {
                    return response()->json([
                        'success' => false,
                        'message' => "The file \"{$file->getClientOriginalName()}\" is not a valid image or is corrupted.",
                    ], 422);
                }
                if (!\in_array($info[2], [\IMAGETYPE_JPEG, \IMAGETYPE_PNG], true)) {
                    return response()->json([
                        'success' => false,
                        'message' => "The file \"{$file->getClientOriginalName()}\" is not a supported image type.",
                    ], 422);
                }
            }
        }

        // ── Guest page limit (one image = one PDF page) ──────────────────
        if ($this->guestLimit->isGuest()
            && ($rejection = $this->guestLimit->checkImageCount(count($files))) !== null) {
            return $rejection;
        }

        // ── Conversion ───────────────────────────────────────────────────
        $totalSize = array_sum(array_map(static fn ($f) => (int) $f->getSize(), $files));
        $record = $this->history->startForAuthUser('image_to_pdf', [
            'original_filename' => null,
            'file_size'         => $totalSize,
            'image_count'       => count($files),
        ]);

        try {
            $result = $this->service->convertToPdf($files, $pageSize);

            $this->history->markCompleted($record, [
                'output_filename' => $result['filename'],
                'output_size'     => strlen($result['content']),
                'duration_ms'     => (int) round((microtime(true) - $start) * 1000),
            ]);

            return response($result['content'], 200, [
                'Content-Type'        => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="' . addcslashes($result['filename'], '"') . '"',
                'Cache-Control'       => 'no-cache, private',
            ]);
        } catch (Throwable $e) {
            Log::error('Image-to-PDF conversion failed', [
                'message' => $e->getMessage(),
                'file'    => $e->getFile(),
                'line'    => $e->getLine(),
            ]);
            $this->history->markFailed($record, 'Conversion failed.');

            return response()->json([
                'success' => false,
                'message' => 'Conversion failed: ' . $e->getMessage(),
            ], 500);
        }
    }
}
