<?php

namespace App\Http\Controllers;

use App\Services\ConversionHistoryService;
use App\Services\DocumentConverterService;
use App\Services\GuestPageLimitService;
use App\Services\PdfToWordConverterService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Throwable;

class PdfToWordController extends Controller
{
    public function __construct(
        protected PdfToWordConverterService $converterService,
        protected ConversionHistoryService $history,
        protected GuestPageLimitService $guestLimit
    ) {}

    /**
     * Check whether LibreOffice is available for PDF-to-Word conversion.
     */
    public function status(): JsonResponse
    {
        $isAvailable = $this->converterService->isAvailable();

        return response()->json([
            'ready' => $isAvailable,
        ]);
    }

    /**
     * Accept a PDF upload and return a converted DOCX as a download.
     */
    public function convert(Request $request): Response|JsonResponse
    {
        $start = microtime(true);

        // 1. Validate upload
        $validator = Validator::make($request->all(), [
            'file' => [
                'required',
                'file',
                'max:' . app(\App\Services\SettingsService::class)->int('pdf_to_word_max_kb'), // default 25 MB
                'extensions:pdf',
                'mimes:pdf',
            ],
        ], [
            'file.required'    => 'Please select a PDF file to convert.',
            'file.file'        => 'The uploaded item must be a valid file.',
            'file.extensions'  => 'Only .pdf files are supported.',
            'file.mimes'       => 'The uploaded file does not appear to be a valid PDF.',
            'file.max'         => 'The file size must not exceed ' . round(app(\App\Services\SettingsService::class)->int('pdf_to_word_max_kb') / 1024, 1) . 'MB.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors()->first('file'),
                'errors'  => $validator->errors(),
            ], 422);
        }

        $uploadedFile = $request->file('file');

        // Belt-and-braces extension check
        if (strtolower($uploadedFile->getClientOriginalExtension()) !== 'pdf') {
            return response()->json([
                'success' => false,
                'message' => 'Invalid file extension. Please upload a .pdf file.',
            ], 422);
        }

        // Guests: enforce the page limit before any conversion work happens.
        if ($this->guestLimit->isGuest()
            && ($rejection = $this->guestLimit->checkPdfUpload($uploadedFile)) !== null) {
            return $rejection;
        }

        // 2. Check LibreOffice availability
        if (! $this->converterService->isAvailable()) {
            $record = $this->history->startForAuthUser('pdf_to_word', [
                'original_filename' => $uploadedFile->getClientOriginalName(),
                'file_size'         => $uploadedFile->getSize(),
            ]);
            $this->history->markFailed($record, 'LibreOffice is not available.');

            return response()->json([
                'success'    => false,
                'error_code' => 'LIBREOFFICE_NOT_INSTALLED',
                'message'    => 'LibreOffice is not installed or detected on the server. '
                    . 'Server-side conversion requires LibreOffice.',
            ], 503);
        }

        // 3. Convert and return DOCX
        $record = $this->history->startForAuthUser('pdf_to_word', [
            'original_filename' => $uploadedFile->getClientOriginalName(),
            'file_size'         => $uploadedFile->getSize(),
        ]);

        try {
            $result = $this->converterService->convertToDocx($uploadedFile);

            $this->history->markCompleted($record, [
                'output_filename' => $result['docx_name'],
                'output_size'     => strlen($result['content']),
                'duration_ms'     => (int) round((microtime(true) - $start) * 1000),
            ]);

            return response($result['content'], 200, [
                'Content-Type'        => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'Content-Disposition' => 'attachment; filename="' . addcslashes($result['docx_name'], '"') . '"',
                'X-Original-Filename' => rawurlencode($result['original_name']),
                'X-Converted-Filename'=> rawurlencode($result['docx_name']),
                'Cache-Control'       => 'no-cache, private',
            ]);
        } catch (Throwable $e) {
            report($e);
            $this->history->markFailed($record, 'Conversion failed.');

            return response()->json([
                'success' => false,
                'message' => 'Conversion failed: ' . $e->getMessage(),
            ], 500);
        }
    }
}
