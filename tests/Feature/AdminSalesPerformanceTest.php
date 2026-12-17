<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\WalletTransaction;
use App\Services\AnalyticsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\SeedsMarketplace;
use Tests\TestCase;

/**
 * Sales Performance analytics: period math (daily/weekly/monthly),
 * previous-period comparison, sale-status filtering, deposit
 * exclusion, Africa/Douala date boundaries, and admin access.
 */
class AdminSalesPerformanceTest extends TestCase
{
    use RefreshDatabase, SeedsMarketplace;

    protected function mkOrder($user, $country, $service, $provider, string $status, float $price, string $createdAtUtc): Order
    {
        $order = Order::create([
            'order_id' => 'ORD-T-' . Str::random(10),
            'user_id' => $user->id,
            'country_id' => $country->id,
            'service_id' => $service->id,
            'provider_id' => $provider->id,
            'purchase_price' => 0.50,
            'selling_price' => $price,
            'profit' => $price - 0.50,
            'status' => $status,
        ]);
        DB::table('orders')->where('id', $order->id)
            ->update(['created_at' => $createdAtUtc, 'updated_at' => $createdAtUtc]);

        return $order->fresh();
    }

    public function test_daily_period_buckets_sales_by_douala_hour(): void
    {
        [$p, $country, $service] = $this->seedMarketplace();
        $user = $this->customer();
        $svc = app(AnalyticsService::class);

        // 13:30 UTC = 14:30 Douala → hour bucket 14 on Jan 10
        $this->mkOrder($user, $country, $service, $p, 'completed', 1000, '2026-01-10 13:30:00');
        // 08:00 UTC = 09:00 Douala → hour bucket 9 on Jan 10
        $this->mkOrder($user, $country, $service, $p, 'waiting_for_sms', 500, '2026-01-10 08:00:00');

        $perf = $svc->periodPerformance('daily', '2026-01-10');

        $this->assertSame(1500.0, $perf['totals']['revenue']);
        $this->assertSame(2, $perf['totals']['orders']);
        $this->assertSame(1000.0, $perf['series']['revenue'][14]);
        $this->assertSame(500.0, $perf['series']['revenue'][9]);
        $this->assertSame(24, count($perf['series']['labels']));
    }

    public function test_douala_midnight_boundary_shifts_order_to_next_day(): void
    {
        [$p, $country, $service] = $this->seedMarketplace();
        $user = $this->customer();
        $svc = app(AnalyticsService::class);

        // 23:30 UTC Jan 10 = 00:30 Douala Jan 11 — must NOT count for Jan 10
        $this->mkOrder($user, $country, $service, $p, 'completed', 2000, '2026-01-10 23:30:00');

        $jan10 = $svc->periodPerformance('daily', '2026-01-10');
        $jan11 = $svc->periodPerformance('daily', '2026-01-11');

        $this->assertSame(0.0, $jan10['totals']['revenue']);
        $this->assertSame(2000.0, $jan11['totals']['revenue']);
        $this->assertSame(2000.0, $jan11['series']['revenue'][0]); // 00:30 → bucket 0
    }

    public function test_weekly_period_and_previous_week_comparison(): void
    {
        [$p, $country, $service] = $this->seedMarketplace();
        $user = $this->customer();
        $svc = app(AnalyticsService::class);

        // Week of Jan 5–11 2026 (Mon–Sun). Jan 7 = Wed, Jan 14 = next Wed.
        $this->mkOrder($user, $country, $service, $p, 'completed', 3000, '2026-01-07 10:00:00');
        $this->mkOrder($user, $country, $service, $p, 'completed', 1000, '2025-12-31 10:00:00'); // prior week Wed

        $perf = $svc->periodPerformance('weekly', '2026-01-08'); // anchor mid-week

        $this->assertSame(3000.0, $perf['totals']['revenue']);
        $this->assertSame(1, $perf['totals']['orders']);
        $this->assertSame(1000.0, $perf['previous']['revenue']);
        $this->assertSame(200.0, $perf['delta_pct']); // +200% vs prev week
        $this->assertCount(7, $perf['series']['labels']);
    }

    public function test_monthly_period_and_previous_month_comparison(): void
    {
        [$p, $country, $service] = $this->seedMarketplace();
        $user = $this->customer();
        $svc = app(AnalyticsService::class);

        $this->mkOrder($user, $country, $service, $p, 'completed', 9000, '2026-02-14 12:00:00');
        $this->mkOrder($user, $country, $service, $p, 'completed', 3000, '2026-01-20 12:00:00');
        $this->mkOrder($user, $country, $service, $p, 'completed', 500, '2025-12-20 12:00:00'); // outside prev month

        $perf = $svc->periodPerformance('monthly', '2026-02-10');

        $this->assertSame(9000.0, $perf['totals']['revenue']);
        $this->assertSame(3000.0, $perf['previous']['revenue']);
        $this->assertSame(200.0, $perf['delta_pct']);
    }

    public function test_only_paid_unsuccessful_orders_are_excluded(): void
    {
        [$p, $country, $service] = $this->seedMarketplace();
        $user = $this->customer();
        $svc = app(AnalyticsService::class);

        foreach (['completed', 'waiting_for_sms', 'sms_received'] as $i => $status) {
            $this->mkOrder($user, $country, $service, $p, $status, 1000, "2026-03-10 1{$i}:00:00");
        }
        foreach (['cancelled', 'expired', 'failed', 'refunded'] as $i => $status) {
            $this->mkOrder($user, $country, $service, $p, $status, 5000, "2026-03-10 1{$i}:00:00");
        }

        $perf = $svc->periodPerformance('daily', '2026-03-10');

        $this->assertSame(3000.0, $perf['totals']['revenue']);
        $this->assertSame(3, $perf['totals']['orders']);
    }

    public function test_wallet_deposits_are_not_sales(): void
    {
        [$p, $country, $service] = $this->seedMarketplace();
        $user = $this->customer();
        $svc = app(AnalyticsService::class);

        $txn = WalletTransaction::create([
            'user_id' => $user->id,
            'wallet_id' => $user->wallet->id,
            'type' => 'deposit',
            'status' => 'completed',
            'amount' => 50000,
            'transaction_id' => 'DEP-T-' . Str::random(8),
            'description' => 'top-up',
        ]);
        DB::table('wallet_transactions')->where('id', $txn->id)
            ->update(['created_at' => '2026-03-10 12:00:00']);

        $this->mkOrder($user, $country, $service, $p, 'completed', 2000, '2026-03-10 12:00:00');

        $perf = $svc->periodPerformance('daily', '2026-03-10');

        $this->assertSame(2000.0, $perf['totals']['revenue']); // deposit excluded
        $this->assertSame(1, $perf['totals']['orders']);
    }

    public function test_sales_series_uses_douala_day_buckets(): void
    {
        [$p, $country, $service] = $this->seedMarketplace();
        $user = $this->customer();
        $svc = app(AnalyticsService::class);

        // Jan 10 22:30 UTC = Jan 10 23:30 Douala → still Jan 10
        // Jan 10 23:30 UTC = Jan 11 00:30 Douala → Jan 11
        $this->mkOrder($user, $country, $service, $p, 'completed', 700, '2026-01-10 22:30:00');
        $this->mkOrder($user, $country, $service, $p, 'completed', 300, '2026-01-10 23:30:00');

        $from = \Carbon\Carbon::parse('2026-01-10', 'Africa/Douala')->startOfDay();
        $to = \Carbon\Carbon::parse('2026-01-11', 'Africa/Douala')->endOfDay();
        $series = $svc->salesSeries($from, $to, 'daily');

        // labels are "M j" — find indices by position: Jan 10 then Jan 11
        $this->assertCount(2, $series['labels']);
        $this->assertSame(700.0, $series['revenue'][0]);
        $this->assertSame(300.0, $series['revenue'][1]);
    }

    public function test_dashboard_renders_sales_performance_card(): void
    {
        $admin = $this->admin();

        $response = $this->actingAs($admin, 'admin')
            ->get('/admin/dashboard?period=daily&date=2026-01-10');

        $response->assertOk();
        $response->assertSee('Sales Performance');
        $response->assertSee('Sales volume');
        $response->assertSee('Transactions');
    }

    public function test_analytics_export_returns_csv(): void
    {
        [$p, $country, $service] = $this->seedMarketplace();
        $user = $this->customer();
        $admin = $this->admin();
        $this->mkOrder($user, $country, $service, $p, 'completed', 1500, '2026-03-10 12:00:00');

        $response = $this->actingAs($admin, 'admin')
            ->get('/admin/analytics/export?range=custom&from=2026-03-01&to=2026-03-31&granularity=daily');

        $response->assertOk();
        $this->assertStringContainsString('text/csv', $response->headers->get('content-type'));
        $this->assertStringContainsString('sales-', $response->headers->get('content-disposition'));
        $content = $response->streamedContent();
        $this->assertStringContainsString('period,bucket,revenue_xaf,orders', $content);
        $this->assertStringContainsString('TOTAL', $content);
    }

    public function test_analytics_pages_require_admin(): void
    {
        $customer = $this->customer();
        $this->get('/admin/analytics/export')->assertRedirect(route('admin.login'));

        $response = $this->actingAs($customer)->get('/admin/analytics/export');
        $this->assertNotSame(200, $response->status());

        $admin = $this->admin();
        $this->actingAs($admin, 'admin')->get('/admin/analytics/export')->assertOk();
    }
}
