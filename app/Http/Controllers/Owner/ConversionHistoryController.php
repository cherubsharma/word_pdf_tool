<?php

namespace App\Http\Controllers\Owner;

use App\Http\Controllers\Controller;
use App\Models\ConversionHistory;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Owner-only, platform-wide conversion history (metadata only).
 *
 * Authorization is enforced at the route level (auth + active + role:owner).
 * This page exposes only metadata — never downloads or document contents,
 * because no file contents are stored by the tracking feature.
 */
class ConversionHistoryController extends Controller
{
    public function index(Request $request): View
    {
        $q        = trim((string) $request->input('q', ''));
        $tool     = (string) $request->input('tool', '');
        $status   = (string) $request->input('status', '');
        $dateFrom = (string) $request->input('date_from', '');
        $dateTo   = (string) $request->input('date_to', '');

        $rows = ConversionHistory::query()
            ->with('user:id,name,email')
            ->filter([
                'tool'      => $tool,
                'status'    => $status,
                'date_from' => $dateFrom,
                'date_to'   => $dateTo,
            ])
            ->when($q !== '', function ($query) use ($q) {
                $query->whereHas('user', function ($u) use ($q) {
                    $u->where('name', 'like', "%{$q}%")
                        ->orWhere('email', 'like', "%{$q}%");
                });
            })
            ->latest('created_at')
            ->latest('id')
            ->paginate(15)
            ->withQueryString();

        $stats = $this->stats();

        return view('dashboard.history.owner', [
            'rows'      => $rows,
            'stats'     => $stats,
            'q'         => $q,
            'tool'      => $tool,
            'status'    => $status,
            'date_from' => $dateFrom,
            'date_to'   => $dateTo,
        ]);
    }

    /**
     * Platform-wide statistics via aggregate queries (no row loading).
     *
     * @return array<string, mixed>
     */
    private function stats(): array
    {
        $base = ConversionHistory::query();

        $byStatus = (clone $base)
            ->selectRaw('status, count(*) as c')
            ->groupBy('status')
            ->pluck('c', 'status');

        $byTool = (clone $base)
            ->selectRaw('tool, count(*) as c')
            ->groupBy('tool')
            ->pluck('c', 'tool');

        return [
            'total'              => (int) $byStatus->sum(),
            'completed'          => (int) ($byStatus['completed'] ?? 0),
            'failed'             => (int) ($byStatus['failed'] ?? 0),
            'pending_processing' => (int) ($byStatus['pending'] ?? 0) + (int) ($byStatus['processing'] ?? 0),
            'tools'              => [
                'word_to_pdf'  => (int) ($byTool['word_to_pdf'] ?? 0),
                'pdf_to_word'  => (int) ($byTool['pdf_to_word'] ?? 0),
                'image_to_pdf' => (int) ($byTool['image_to_pdf'] ?? 0),
                'qr_generator' => (int) ($byTool['qr_generator'] ?? 0),
            ],
        ];
    }
}
