<?php

namespace App\Services;

use App\Models\ConversionHistory;
use Carbon\CarbonPeriod;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Read-only, per-user queries for the regular User Dashboard.
 *
 * Every query begins with where('user_id', $userId); the id must come from the
 * authenticated session, never from request input.
 */
class UserDashboardService
{
    public const TREND_DAYS = 30;
    public const RECENT_LIMIT = 8;

    /**
     * @return array{total: int, completed: int, failed: int, in_progress: int, success_rate: float}
     */
    public function overview(int $userId): array
    {
        $row = ConversionHistory::query()
            ->where('user_id', $userId)
            ->selectRaw("COUNT(*) as total, SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) as completed, SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) as failed")
            ->first();

        $total     = (int) ($row->total ?? 0);
        $completed = (int) ($row->completed ?? 0);
        $failed    = (int) ($row->failed ?? 0);

        return [
            'total'        => $total,
            'completed'    => $completed,
            'failed'       => $failed,
            'in_progress'  => max(0, $total - $completed - $failed),
            'success_rate' => AnalyticsService::rate($completed, $total),
        ];
    }

    /**
     * Latest rows; only id, tool, status, created_at are ever selected.
     */
    public function recent(int $userId): Collection
    {
        return ConversionHistory::query()
            ->where('user_id', $userId)
            ->select('id', 'tool', 'status', 'created_at')
            ->latest('created_at')
            ->latest('id')
            ->limit(self::RECENT_LIMIT)
            ->get();
    }

    /**
     * Fixed last-30-days daily series (UTC), zero-filled.
     *
     * @return array{buckets: array<int, array<string, mixed>>, max: int, total: int, start: \Carbon\Carbon, end: \Carbon\Carbon}
     */
    public function trend(int $userId): array
    {
        $start = now()->subDays(self::TREND_DAYS - 1)->startOfDay();
        $end   = now()->endOfDay();

        $rows = ConversionHistory::query()
            ->where('user_id', $userId)
            ->whereBetween('created_at', [$start, $end])
            ->selectRaw("DATE(created_at) as d, SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) as completed, SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) as failed")
            ->groupBy(DB::raw('DATE(created_at)'))
            ->get()
            ->keyBy(fn ($r) => (string) $r->d);

        $buckets = [];
        $max = 0;
        $total = 0;
        foreach (CarbonPeriod::create($start->copy()->startOfDay(), $end->copy()->startOfDay()) as $day) {
            $key = $day->format('Y-m-d');
            $r = $rows->get($key);
            $completed = (int) ($r->completed ?? 0);
            $failed    = (int) ($r->failed ?? 0);
            $buckets[] = [
                'date'      => $key,
                'label'     => $day->format('M j'),
                'completed' => $completed,
                'failed'    => $failed,
            ];
            $max = max($max, $completed, $failed);
            $total += $completed + $failed;
        }

        return [
            'buckets' => $buckets,
            'max'     => $max,
            'total'   => $total,
            'start'   => $start,
            'end'     => $end,
        ];
    }
}
