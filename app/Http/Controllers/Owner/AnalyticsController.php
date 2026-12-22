<?php

namespace App\Http\Controllers\Owner;

use App\Http\Controllers\Controller;
use App\Http\Requests\Owner\AnalyticsFilterRequest;
use App\Services\AnalyticsService;
use Illuminate\View\View;

/**
 * Owner-only analytics based on Conversion History records.
 * Authorization is enforced at the route level (auth + active + role:owner).
 */
class AnalyticsController extends Controller
{
    public function index(AnalyticsFilterRequest $request, AnalyticsService $svc): View
    {
        $range = $request->resolvedRange();
        $s = $range['start'];
        $e = $range['end'];

        return view('dashboard.analytics.index', [
            'range'    => $range,
            'presets'  => AnalyticsFilterRequest::PRESETS,
            'overview' => $svc->overview(),
            'tools'    => $svc->byTool($s, $e),
            'trend'    => $svc->trend($s, $e),
            'users'    => $svc->userStats($s, $e),
            'topUsers' => $svc->topUsers($s, $e),
            'recent'   => $svc->recent(),
        ]);
    }
}
