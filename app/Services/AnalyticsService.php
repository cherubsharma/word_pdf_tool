<?php

namespace App\Services;

use App\Models\ConversionHistory;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Read-only aggregate queries for the Owner Analytics dashboard.
 */
class AnalyticsService
{
    public static function rate(int $completed, int $total): float
    {
        return $total > 0 ? round($completed / $total * 100, 1) : 0.0;
    }

    /**
     * All-time totals per status.
     *
     * @return array<string, int|float>
     */
    public function overview(): array
    {
        $sel = 'COUNT(*) as total';
        foreach (ConversionHistory::STATUSES as $s) {
            $sel .= ", SUM(CASE WHEN status = '{$s}' THEN 1 ELSE 0 END) as {$s}";
        }
        $row = ConversionHistory::query()->selectRaw($sel)->first();

        $out = ['total' => (int) $row->total];
        foreach (ConversionHistory::STATUSES as $s) {
            $out[$s] = (int) $row->{$s};
        }
        $out['success_rate'] = self::rate($out['completed'], $out['total']);

        return $out;
    }

    /**
     * Per-tool stats within the range; all four tools always present.
     *
     * @return array<string, array<string, mixed>>
     */
    public function byTool(Carbon $start, Carbon $end): array
    {
        $rows = ConversionHistory::query()
            ->selectRaw("tool, COUNT(*) as total, SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) as completed, SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) as failed")
            ->whereBetween('created_at', [$start, $end])
            ->groupBy('tool')
            ->get()
            ->keyBy('tool');

        $out = [];
        foreach (ConversionHistory::TOOLS as $tool) {
            $r = $rows->get($tool);
            $total = (int) ($r->total ?? 0);
            $completed = (int) ($r->completed ?? 0);
            $out[$tool] = [
                'tool'         => $tool,
                'label'        => ConversionHistory::toolLabelFor($tool),
                'total'        => $total,
                'completed'    => $completed,
                'failed'       => (int) ($r->failed ?? 0),
                'success_rate' => self::rate($completed, $total),
            ];
        }

        return $out;
    }

    /**
     * Zero-filled completed/failed series (daily up to 31 days, weekly beyond).
     *
     * @return array{buckets: array<int, array<string, mixed>>, max: int, granularity: string, total: int}
     */
    public function trend(Carbon $start, Carbon $end): array
    {
        $rows = ConversionHistory::query()
            ->selectRaw("DATE(created_at) as d, SUM(CASE WHEN status = 'completed' THEN 1 ELSE 0 END) as completed, SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) as failed")
            ->whereBetween('created_at', [$start, $end])
            ->groupBy(DB::raw('DATE(created_at)'))
            ->get()
            ->keyBy(fn ($r) => (string) $r->d);

        $days = [];
        foreach (CarbonPeriod::create($start->copy()->startOfDay(), $end->copy()->startOfDay()) as $day) {
            $key = $day->format('Y-m-d');
            $r = $rows->get($key);
            $days[] = [
                'date'      => $key,
                'completed' => (int) ($r->completed ?? 0),
                'failed'    => (int) ($r->failed ?? 0),
            ];
        }

        $weekly = count($days) > 31;
        $buckets = [];
        foreach ($weekly ? array_chunk($days, 7) : array_map(fn ($d) => [$d], $days) as $chunk) {
            $first = $chunk[0]['date'];
            $last = end($chunk)['date'];
            $buckets[] = [
                'label'     => $weekly && $first !== $last
                    ? Carbon::parse($first)->format('M j') . ' – ' . Carbon::parse($last)->format('M j')
                    : Carbon::parse($first)->format('M j'),
                'completed' => array_sum(array_column($chunk, 'completed')),
                'failed'    => array_sum(array_column($chunk, 'failed')),
            ];
        }

        $max = 0;
        $total = 0;
        foreach ($buckets as $b) {
            $max = max($max, $b['completed'], $b['failed']);
            $total += $b['completed'] + $b['failed'];
        }

        return [
            'buckets'     => $buckets,
            'max'         => $max,
            'granularity' => $weekly ? 'weekly' : 'daily',
            'total'       => $total,
        ];
    }

    /**
     * @return array{registered: int, active: int, with_conversions: int}
     */
    public function userStats(Carbon $start, Carbon $end): array
    {
        return [
            'registered'       => User::count(),
            'active'           => User::where('is_active', true)->count(),
            'with_conversions' => (int) ConversionHistory::query()
                ->whereBetween('created_at', [$start, $end])
                ->whereNotNull('user_id')
                ->distinct()
                ->count('user_id'),
        ];
    }

    public function topUsers(Carbon $start, Carbon $end): Collection
    {
        return ConversionHistory::query()
            ->join('users', 'users.id', '=', 'conversion_histories.user_id')
            ->whereBetween('conversion_histories.created_at', [$start, $end])
            ->selectRaw('users.id, users.name, users.email, COUNT(*) as conversions')
            ->groupBy('users.id', 'users.name', 'users.email')
            ->orderByDesc('conversions')
            ->orderBy('users.name')
            ->orderBy('users.id')
            ->limit(5)
            ->get();
    }

    public function recent(): Collection
    {
        return ConversionHistory::query()
            ->with('user:id,name,email')
            ->select('id', 'user_id', 'tool', 'status', 'created_at')
            ->latest('created_at')
            ->latest('id')
            ->limit(10)
            ->get();
    }
}
