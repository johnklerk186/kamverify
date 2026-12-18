<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Order;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Models\Payment;
use App\Models\Country;
use App\Models\Service;
use App\Models\Setting;
use App\Services\AnalyticsService;
use App\Support\SeasonalTheme;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class DashboardController extends Controller
{
    /**
     * Seasonal-theme diagnostics — admin-only JSON probe used to verify
     * the Christmas switch state on hosts without shell access
     * (e.g. managed deploys where artisan/tinker is unavailable).
     */
    public function themeDebug()
    {
        SeasonalTheme::flush();
        $resolved = SeasonalTheme::christmas();

        $raw = null;
        try {
            $row = Setting::where('key', 'theme.christmas')->first();
            $raw = $row ? ['value' => $row->value, 'type' => $row->type] : null;
        } catch (\Throwable $e) {
            $raw = 'settings query failed: '.$e->getMessage();
        }

        return response()->json([
            'christmas_resolved' => $resolved,
            'theme_christmas_setting' => $raw,
            'now_utc' => now('UTC')->toDateTimeString(),
            'now_douala' => now('Africa/Douala')->toDateTimeString(),
            'window' => '2026-12-01 00:00:00 → 2026-12-25 23:59:59 Africa/Douala',
            'php_sapi' => PHP_SAPI,
            'opcache_enabled' => function_exists('opcache_get_status') ? (bool) @opcache_get_status(false) : null,
            'opcache_revalidate_freq' => ini_get('opcache.revalidate_freq'),
            'opcache_validate_timestamps' => ini_get('opcache.validate_timestamps'),
        ]);
    }

    public function index(Request $request, AnalyticsService $analytics)
    {
        $stats = $analytics->dashboardOverview();

        // Recent orders
        $recentOrders = Order::with(['user', 'service', 'country'])
            ->orderBy('created_at', 'desc')
            ->limit(10)
            ->get();

        // Recent transactions
        $recentTransactions = WalletTransaction::with('user')
            ->orderBy('created_at', 'desc')
            ->limit(10)
            ->get();

        // Recent users
        $recentUsers = User::where('role', 'customer')
            ->orderBy('created_at', 'desc')
            ->limit(10)
            ->get();

        // Sales Performance card — period-aware (daily/weekly/monthly)
        // with previous-period comparison. 60s cached inside the
        // service; filters arrive as ?period=&date= query params.
        $period = $request->query('period', 'weekly');
        $perfDate = $request->query('date');
        $salesPerf = $analytics->periodPerformance($period, $perfDate);

        return view('admin.dashboard.index', compact(
            'stats',
            'recentOrders',
            'recentTransactions',
            'recentUsers',
            'salesPerf'
        ));
    }
}