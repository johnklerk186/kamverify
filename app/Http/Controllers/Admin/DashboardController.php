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
use App\Services\AnalyticsService;
use Illuminate\Support\Facades\Auth;

class DashboardController extends Controller
{
    public function index(AnalyticsService $analytics)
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

        // Daily sales — last 30 days, completed orders only. Revenue is
        // selling_price (what customers paid); gaps are zero-filled so
        // the chart shows true highs and lows, not just active days.
        $dailySales = Order::where('status', 'completed')
            ->where('created_at', '>=', now()->subDays(29)->startOfDay())
            ->selectRaw("DATE(created_at) as day, COUNT(*) as orders, COALESCE(SUM(selling_price),0) as revenue")
            ->groupBy('day')
            ->orderBy('day')
            ->get()
            ->keyBy('day');

        $salesSeries = collect(range(29, 0))->map(function ($i) use ($dailySales) {
            $day = now()->subDays($i)->toDateString();
            $row = $dailySales->get($day);

            return [
                'date' => $day,
                'label' => now()->subDays($i)->format('M j'),
                'orders' => (int) ($row->orders ?? 0),
                'revenue' => (float) ($row->revenue ?? 0),
            ];
        });

        return view('admin.dashboard.index', compact(
            'stats',
            'recentOrders',
            'recentTransactions',
            'recentUsers',
            'salesSeries'
        ));
    }
}