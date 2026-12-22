<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\View\View;

/**
 * Owner Dashboard — system-wide overview.
 *
 * Authorization is enforced at the route level (auth + role:owner middleware),
 * not here and not by hiding links. Every statistic is a real database query;
 * nothing is hardcoded. Role counts use Spatie's role assignments (never a
 * users.role column, which does not exist).
 */
class OwnerDashboardController extends Controller
{
    public function __invoke(): View
    {
        // ── Statistics (live DB counts) ──────────────────────────────────
        $totalUsers = User::count();

        // Role-scoped counts via Spatie's role query scope.
        $totalOwners       = User::role('owner')->count();
        $totalRegularUsers = User::role('user')->count();

        // New registrations in the current calendar month (this year + month).
        $newThisMonth = User::whereBetween('created_at', [
            Carbon::now()->startOfMonth(),
            Carbon::now()->endOfMonth(),
        ])->count();

        // ── Recent registrations ─────────────────────────────────────────
        // Eager-load roles to avoid N+1 when rendering the Role column.
        // Select only the display fields (no password/remember_token).
        $recentUsers = User::query()
            ->with('roles:id,name')
            ->latest('created_at')
            ->take(8)
            ->get(['id', 'name', 'email', 'created_at']);

        return view('dashboard.owner', [
            'totalUsers'        => $totalUsers,
            'totalOwners'       => $totalOwners,
            'totalRegularUsers' => $totalRegularUsers,
            'newThisMonth'      => $newThisMonth,
            'recentUsers'       => $recentUsers,
        ]);
    }
}
