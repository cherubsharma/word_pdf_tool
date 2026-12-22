<?php

namespace App\Http\Controllers;

use App\Models\ConversionHistory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/**
 * A user's own conversion history (metadata only).
 *
 * SECURITY: the query is STRICTLY scoped to Auth::id(). No user id is ever read
 * from request input, so a user can never view another user's history by
 * tampering with query parameters.
 */
class UserConversionHistoryController extends Controller
{
    public function index(Request $request): View
    {
        $userId = Auth::id();

        $tool     = (string) $request->input('tool', '');
        $status   = (string) $request->input('status', '');
        $dateFrom = (string) $request->input('date_from', '');
        $dateTo   = (string) $request->input('date_to', '');

        $rows = ConversionHistory::query()
            ->where('user_id', $userId)
            ->filter([
                'tool'      => $tool,
                'status'    => $status,
                'date_from' => $dateFrom,
                'date_to'   => $dateTo,
            ])
            ->latest('created_at')
            ->latest('id')
            ->paginate(15)
            ->withQueryString();

        $stats = $this->stats($userId);

        return view('dashboard.history.user', [
            'rows'      => $rows,
            'stats'     => $stats,
            'tool'      => $tool,
            'status'    => $status,
            'date_from' => $dateFrom,
            'date_to'   => $dateTo,
        ]);
    }

    /**
     * Statistics scoped to the authenticated user via aggregate queries.
     *
     * @return array<string, mixed>
     */
    private function stats(int $userId): array
    {
        $byStatus = ConversionHistory::query()
            ->where('user_id', $userId)
            ->selectRaw('status, count(*) as c')
            ->groupBy('status')
            ->pluck('c', 'status');

        $byTool = ConversionHistory::query()
            ->where('user_id', $userId)
            ->selectRaw('tool, count(*) as c')
            ->groupBy('tool')
            ->pluck('c', 'tool');

        return [
            'total'     => (int) $byStatus->sum(),
            'completed' => (int) ($byStatus['completed'] ?? 0),
            'failed'    => (int) ($byStatus['failed'] ?? 0),
            'tools'     => [
                'word_to_pdf'  => (int) ($byTool['word_to_pdf'] ?? 0),
                'pdf_to_word'  => (int) ($byTool['pdf_to_word'] ?? 0),
                'image_to_pdf' => (int) ($byTool['image_to_pdf'] ?? 0),
                'qr_generator' => (int) ($byTool['qr_generator'] ?? 0),
            ],
        ];
    }
}
