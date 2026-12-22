<?php

namespace App\Http\Controllers;

use App\Services\ConversionHistoryService;
use Illuminate\Http\JsonResponse;

/**
 * Lightweight backend tracking for client-side QR code generation.
 *
 * QR generation itself stays entirely in the browser. This endpoint only
 * records that an authenticated user generated a QR code (metadata only).
 *
 * SECURITY / PRIVACY:
 *  - Authentication/attribution come from the route's `auth` middleware and
 *    Auth::id() inside the service — NEVER from request input.
 *  - No request payload is read, validated, or stored. Any `url`/`text`/
 *    `content` field a client sends is ignored and never persisted.
 *  - Duplicate rapid events are debounced inside the service (~3s window); the
 *    route additionally applies throttle:30,1.
 */
class QrTrackingController extends Controller
{
    public function __construct(
        protected ConversionHistoryService $history
    ) {}

    public function store(): JsonResponse
    {
        // No payload is read. Attribution + debounce live in the service.
        $this->history->recordQrForAuthUser();

        return response()->json(['ok' => true]);
    }
}
