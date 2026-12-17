<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Payment;
use App\Models\ReferralReward;
use App\Models\User;
use App\Models\WalletTransaction;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Read-only analytics over real order/payment data. Every figure is
 * computed from the database — nothing is fabricated or hard-coded.
 *
 * "Sales" = orders the customer paid for that were not undone —
 * pending/processing/active/completed. Cancelled, expired, failed and
 * refunded orders are excluded because their money came back.
 */
class AnalyticsService
{
    /** Statuses that represent real (non-returned) sales. */
    public const SALE_STATUSES = [
        'pending', 'processing', 'number_assigned',
        'waiting_for_sms', 'sms_received', 'completed',
    ];

    /**
     * All reporting is done in Africa/Douala (Cameroon, UTC+1, no DST).
     * The DB stores UTC instants, so every range is built in Douala
     * and converted back to UTC only at the query boundary, and day/
     * hour buckets shift created_at by the fixed +1h offset.
     */
    public const REPORT_TZ = 'Africa/Douala';
    protected const REPORT_OFFSET_SQLITE = "+1 hour";
    protected const REPORT_OFFSET_MYSQL = 'INTERVAL 1 HOUR';

    /**
     * Provider cost was actually incurred when the activation reached
     * the provider's billable states (number assigned onward) or when a
     * wound-down order's cost was consumed rather than released.
     * pending/processing orders have no activation yet — no cost.
     */
    protected function costIncurredScope($query)
    {
        return $query->whereIn('status', ['number_assigned', 'waiting_for_sms', 'sms_received', 'completed'])
            ->orWhere('provider_refund_status', 'consumed');
    }

    /**
     * Convert a report-timezone boundary to the UTC instant stored in
     * the DB. Query grammars format bound Carbons in their own
     * timezone, so the Carbon passed to whereBetween must already be
     * UTC — otherwise the wall-clock time would be off by an hour.
     */
    protected function utcBound(Carbon $d): Carbon
    {
        return $d->copy()->setTimezone('UTC');
    }

    /** SQL expression yielding the report-timezone calendar date. */
    protected function dayExpression(string $column = 'created_at'): string
    {
        if (Order::query()->getConnection()->getDriverName() === 'sqlite') {
            return "date({$column}, '" . self::REPORT_OFFSET_SQLITE . "')";
        }
        return "DATE(DATE_ADD({$column}, " . self::REPORT_OFFSET_MYSQL . "))";
    }

    /** SQL expression yielding the report-timezone hour (0-23). */
    protected function hourExpression(string $column = 'created_at'): string
    {
        if (Order::query()->getConnection()->getDriverName() === 'sqlite') {
            return "CAST(strftime('%H', {$column}, '" . self::REPORT_OFFSET_SQLITE . "') AS INTEGER)";
        }
        return "HOUR(DATE_ADD({$column}, " . self::REPORT_OFFSET_MYSQL . "))";
    }

    /**
     * Resolve a range key (today|yesterday|last7|last30|this_month|
     * last_month|custom) to an inclusive [from, to] Carbon pair in the
     * reporting timezone (Africa/Douala).
     */
    public function resolveRange(?string $key, ?string $from = null, ?string $to = null): array
    {
        $key = $key ?: 'last7';
        $now = fn () => now(self::REPORT_TZ);

        switch ($key) {
            case 'today':
                return ['today', $now()->startOfDay(), $now()->endOfDay()];
            case 'yesterday':
                return ['yesterday', $now()->subDay()->startOfDay(), $now()->subDay()->endOfDay()];
            case 'last30':
                return ['last30', $now()->subDays(29)->startOfDay(), $now()->endOfDay()];
            case 'this_month':
                return ['this_month', $now()->startOfMonth(), $now()->endOfDay()];
            case 'last_month':
                return ['last_month', $now()->subMonthNoOverflow()->startOfMonth(), $now()->subMonthNoOverflow()->endOfMonth()->endOfDay()];
            case 'custom':
                try {
                    $f = $from ? Carbon::parse($from, self::REPORT_TZ)->startOfDay() : $now()->subDays(6)->startOfDay();
                    $t = $to ? Carbon::parse($to, self::REPORT_TZ)->endOfDay() : $now()->endOfDay();
                } catch (\Throwable $e) {
                    $f = $now()->subDays(6)->startOfDay();
                    $t = $now()->endOfDay();
                }
                if ($t->lt($f)) {
                    [$f, $t] = [$t->copy()->startOfDay(), $f->copy()->endOfDay()];
                }
                // Cap custom ranges at 24 months to keep charts sane
                if ($f->lt($now()->subMonths(24))) {
                    $f = $now()->subMonths(24)->startOfDay();
                }
                return ['custom', $f, $t];
            case 'last7':
            default:
                return ['last7', $now()->subDays(6)->startOfDay(), $now()->endOfDay()];
        }
    }

    /**
     * Sales series for the chart. Buckets paid order revenue + order
     * count per report-timezone day/week/month across the range.
     * $from/$to are reporting-timezone bounds; the query converts to
     * UTC and buckets by the shifted calendar date.
     */
    public function salesSeries(Carbon $from, Carbon $to, string $granularity = 'daily'): array
    {
        $granularity = in_array($granularity, ['daily', 'weekly', 'monthly'], true) ? $granularity : 'daily';

        $rows = Order::whereIn('status', self::SALE_STATUSES)
            ->whereBetween('created_at', [$this->utcBound($from), $this->utcBound($to)])
            ->selectRaw($this->dayExpression() . ' as day, sum(selling_price) as revenue, count(*) as orders')
            ->groupBy('day')
            ->orderBy('day')
            ->get();

        // Bucket map: key => ['label' => ..., 'revenue' => 0, 'orders' => 0]
        $buckets = $this->emptyBuckets($from, $to, $granularity);

        foreach ($rows as $row) {
            $key = $this->bucketKey(Carbon::parse($row->day), $granularity);
            if (isset($buckets[$key])) {
                $buckets[$key]['revenue'] += (float) $row->revenue;
                $buckets[$key]['orders'] += (int) $row->orders;
            }
        }

        return [
            'labels' => array_column(array_values($buckets), 'label'),
            'revenue' => array_map(fn ($b) => round($b['revenue'], 2), array_values($buckets)),
            'orders' => array_column(array_values($buckets), 'orders'),
            'totals' => [
                'revenue' => round((float) $rows->sum('revenue'), 2),
                'orders' => (int) $rows->sum('orders'),
            ],
        ];
    }

    /**
     * Full business breakdown for the range.
     */
    public function businessMetrics(Carbon $from, Carbon $to): array
    {
        // Report bounds arrive in Africa/Douala; queries need UTC.
        $from = $this->utcBound($from);
        $to = $this->utcBound($to);

        $orders = Order::whereBetween('created_at', [$from, $to]);

        $byStatus = (clone $orders)->selectRaw('status, count(*) as n')
            ->groupBy('status')->pluck('n', 'status')->all();

        $paidOrders = (clone $orders)->whereIn('status', self::SALE_STATUSES);
        $grossSales = (float) (clone $paidOrders)->sum('selling_price');

        // Provider cost = activations HeroSMS actually charged for:
        // live/delivered orders, plus refunded orders whose activation
        // was consumed (OTP delivered) rather than released.
        $providerCost = (float) (clone $orders)
            ->where(fn ($q) => $this->costIncurredScope($q))
            ->sum('purchase_price');
        $grossProfit = (float) (clone $orders)
            ->where(fn ($q) => $this->costIncurredScope($q))
            ->sum('profit');
        $refunded = (float) (clone $orders)->whereIn('status', ['refunded', 'cancelled', 'expired'])
            ->sum('refund_amount');
        $deposits = (float) WalletTransaction::where('type', 'deposit')
            ->whereBetween('created_at', [$from, $to])->sum('amount');
        $paymentsReceived = (float) Payment::where('status', 'completed')
            ->whereBetween('created_at', [$from, $to])->sum('amount');
        // Customer money still sitting in wallets right now (all-time,
        // not range-bound — it's a stock figure, not a flow).
        $walletFloat = (float) \App\Models\Wallet::whereHas('user',
            fn ($q) => $q->where('role', 'customer'))->sum('balance');

        $paidOrderCount = (clone $paidOrders)->count();

        return [
            'orders' => [
                'total'      => (clone $orders)->count(),
                'paid'       => $paidOrderCount,
                'avg_order_value' => $paidOrderCount > 0 ? round($grossSales / $paidOrderCount, 2) : 0.0,
                'completed'  => (int) ($byStatus['completed'] ?? 0),
                'waiting'    => (int) (($byStatus['waiting_for_sms'] ?? 0) + ($byStatus['number_assigned'] ?? 0)),
                'processing' => (int) (($byStatus['pending'] ?? 0) + ($byStatus['processing'] ?? 0)),
                'cancelled'  => (int) ($byStatus['cancelled'] ?? 0),
                'expired'    => (int) ($byStatus['expired'] ?? 0),
                'failed'     => (int) ($byStatus['failed'] ?? 0),
                'refunded'   => (int) ($byStatus['refunded'] ?? 0),
            ],
            'revenue' => [
                'gross_sales' => round($grossSales, 2),
                'deposits'    => round($deposits, 2),
                'payments'    => round($paymentsReceived, 2),
                'refunds'     => round($refunded, 2),
                'net_sales'   => round($grossSales - $refunded, 2),
                'wallet_float' => round($walletFloat, 2),
            ],
            'profit' => [
                // purchase_price is stored in USD (provider truth);
                // displayed in XAF alongside the customer-facing money.
                'provider_cost' => usdToXaf($providerCost),
                'customer_price' => round($grossSales, 2),
                'gross_profit'  => round($grossProfit, 2),
                'margin'        => $grossSales > 0 ? round(($grossProfit / $grossSales) * 100, 1) : 0.0,
            ],
            'customers' => $this->customerMetrics($from, $to),
            'top_services' => $this->topServices($from, $to),
            'top_countries' => $this->topCountries($from, $to),
        ];
    }

    /**
     * Headline cards for the admin dashboard — today vs all-time.
     */
    public function dashboardOverview(): array
    {
        $todayFrom = $this->utcBound(now(self::REPORT_TZ)->startOfDay());
        $todayTo = $this->utcBound(now(self::REPORT_TZ)->endOfDay());

        $todayOrders = Order::whereBetween('created_at', [$todayFrom, $todayTo]);
        $todaySales = (float) (clone $todayOrders)->whereIn('status', self::SALE_STATUSES)->sum('selling_price');
        $todayCost = (float) (clone $todayOrders)->whereIn('status', self::SALE_STATUSES)->sum('purchase_price');

        $allSales = (float) Order::whereIn('status', self::SALE_STATUSES)->sum('selling_price');
        $allCost = (float) Order::where(fn ($q) => $this->costIncurredScope($q))->sum('purchase_price');
        $allProfit = (float) Order::where(fn ($q) => $this->costIncurredScope($q))->sum('profit');

        return [
            'today_sales'    => round($todaySales, 2),
            'today_orders'   => (clone $todayOrders)->count(),
            'today_deposits' => round((float) WalletTransaction::where('type', 'deposit')
                ->whereBetween('created_at', [$todayFrom, $todayTo])->sum('amount'), 2),
            'today_customers' => User::where('role', 'customer')
                ->whereBetween('created_at', [$todayFrom, $todayTo])->count(),
            'today_refunds'  => round((float) WalletTransaction::where('type', 'refund')
                ->whereBetween('created_at', [$todayFrom, $todayTo])->sum('amount'), 2),

            'total_customers'  => User::where('role', 'customer')->count(),
            'suspended'        => User::where('role', 'customer')->where('is_active', false)->count(),
            'total_orders'     => Order::count(),
            'active_orders'    => Order::whereIn('status', Order::ACTIVE_STATUSES)->count(),
            'completed_orders' => Order::where('status', 'completed')->count(),
            'cancelled_orders' => Order::whereIn('status', ['cancelled', 'refunded'])->count(),

            'total_sales'    => round($allSales, 2),
            'total_deposits' => round((float) WalletTransaction::where('type', 'deposit')->sum('amount'), 2),
            'total_refunds'  => round((float) WalletTransaction::where('type', 'refund')->sum('amount'), 2),
            // Money still owed: wound-down orders that never got a refund
            'refundable_outstanding' => round((float) Order::whereIn('status', ['cancelled', 'expired', 'failed'])
                ->where('refund_amount', '<=', 0)->sum('selling_price'), 2),
            'provider_cost'  => usdToXaf($allCost),
            'gross_profit'   => round($allProfit, 2),
            'margin'         => $allSales > 0 ? round(($allProfit / $allSales) * 100, 1) : 0.0,
            'rewards_paid'   => round((float) ReferralReward::where('status', 'approved')->sum('reward_amount'), 2),

            // Customer money currently held: sum of every customer
            // wallet balance — deposits minus spending/refunds. This
            // is platform liability, not revenue.
            'wallet_float'   => round((float) \App\Models\Wallet::whereHas('user',
                fn ($q) => $q->where('role', 'customer'))->sum('balance'), 2),
            'wallets_funded' => \App\Models\Wallet::whereHas('user',
                fn ($q) => $q->where('role', 'customer'))->where('balance', '>', 0)->count(),
        ];
    }

    protected function customerMetrics(Carbon $from, Carbon $to): array
    {
        $customers = User::where('role', 'customer');
        $newInRange = (clone $customers)->whereBetween('created_at', [$from, $to])->count();

        // Customers with >1 paid order ever = "returning"
        $returning = Order::whereIn('status', self::SALE_STATUSES)
            ->select('user_id')->groupBy('user_id')
            ->havingRaw('count(*) > 1')->pluck('user_id')->count();

        // Active = placed an order inside the range
        $activeInRange = Order::whereBetween('created_at', [$from, $to])
            ->distinct()->count('user_id');

        return [
            'total'     => (clone $customers)->count(),
            'new'       => $newInRange,
            'returning' => $returning,
            'active'    => $activeInRange,
            'suspended' => (clone $customers)->where('is_active', false)->count(),
        ];
    }

    protected function topServices(Carbon $from, Carbon $to): Collection
    {
        return Order::whereIn('orders.status', self::SALE_STATUSES)
            ->whereBetween('orders.created_at', [$from, $to])
            ->join('services', 'orders.service_id', '=', 'services.id')
            ->selectRaw('services.name, services.icon, count(*) as orders, sum(orders.selling_price) as revenue, sum(orders.profit) as profit')
            ->groupBy('services.id', 'services.name', 'services.icon')
            ->orderByDesc('orders')
            ->limit(8)
            ->get();
    }

    protected function topCountries(Carbon $from, Carbon $to): Collection
    {
        $countries = Order::whereBetween('orders.created_at', [$from, $to])
            ->join('countries', 'orders.country_id', '=', 'countries.id')
            ->selectRaw('countries.id, countries.name, countries.code, count(*) as orders, sum(orders.selling_price) as revenue')
            ->groupBy('countries.id', 'countries.name', 'countries.code')
            ->orderByDesc('orders')
            ->limit(8)
            ->get();

        // Completion rate per country = completed / all orders in range
        $completed = Order::where('status', 'completed')
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw('country_id, count(*) as n')
            ->groupBy('country_id')
            ->pluck('n', 'country_id');

        $totals = Order::whereBetween('created_at', [$from, $to])
            ->selectRaw('country_id, count(*) as n')
            ->groupBy('country_id')
            ->pluck('n', 'country_id');

        return $countries->map(function ($row) use ($completed, $totals) {
            $done = (int) ($completed[$row->id] ?? 0);
            $all = (int) ($totals[$row->id] ?? 0);
            $row->success_rate = $all > 0 ? round(($done / $all) * 100, 1) : 0.0;
            return $row;
        });
    }

    /**
     * Pre-fill every bucket in the range so the chart has a continuous
     * axis (zero-filled gaps) instead of only days with sales.
     */
    protected function emptyBuckets(Carbon $from, Carbon $to, string $granularity): array
    {
        $buckets = [];
        $period = CarbonPeriod::create($from->copy()->startOfDay(), '1 day', $to->copy()->endOfDay());

        foreach ($period as $day) {
            $key = $this->bucketKey($day, $granularity);
            if (!isset($buckets[$key])) {
                $buckets[$key] = [
                    'label' => $this->bucketLabel($day, $granularity),
                    'revenue' => 0.0,
                    'orders' => 0,
                ];
            }
        }

        return $buckets;
    }

    protected function bucketKey(Carbon $date, string $granularity): string
    {
        return match ($granularity) {
            'monthly' => $date->format('Y-m'),
            'weekly'  => $date->copy()->startOfWeek()->format('Y-m-d'),
            default   => $date->format('Y-m-d'),
        };
    }

    protected function bucketLabel(Carbon $date, string $granularity): string
    {
        return match ($granularity) {
            'monthly' => $date->format('M Y'),
            'weekly'  => 'W/c ' . $date->copy()->startOfWeek()->format('M j'),
            default   => $date->format('M j'),
        };
    }

    /**
     * 24-bucket hourly sales series (report timezone) for the daily
     * view. Same shape as salesSeries: labels/revenue/orders/totals.
     */
    public function hourlySeries(Carbon $from, Carbon $to): array
    {
        $rows = Order::whereIn('status', self::SALE_STATUSES)
            ->whereBetween('created_at', [$this->utcBound($from), $this->utcBound($to)])
            ->selectRaw($this->hourExpression() . ' as hr, sum(selling_price) as revenue, count(*) as orders')
            ->groupBy('hr')
            ->get()
            ->keyBy('hr');

        $labels = [];
        $revenue = [];
        $orders = [];
        for ($h = 0; $h < 24; $h++) {
            $row = $rows->get($h);
            $labels[] = str_pad((string) $h, 2, '0', STR_PAD_LEFT) . ':00';
            $revenue[] = round((float) ($row->revenue ?? 0), 2);
            $orders[] = (int) ($row->orders ?? 0);
        }

        return [
            'labels' => $labels,
            'revenue' => $revenue,
            'orders' => $orders,
            'totals' => [
                'revenue' => round((float) $rows->sum('revenue'), 2),
                'orders' => (int) $rows->sum('orders'),
            ],
        ];
    }

    /** Revenue + order count for an arbitrary report-timezone range. */
    public function rangeTotals(Carbon $from, Carbon $to): array
    {
        $row = Order::whereIn('status', self::SALE_STATUSES)
            ->whereBetween('created_at', [$this->utcBound($from), $this->utcBound($to)])
            ->selectRaw('COALESCE(SUM(selling_price),0) as revenue, COUNT(*) as orders')
            ->first();

        return [
            'revenue' => round((float) $row->revenue, 2),
            'orders' => (int) $row->orders,
        ];
    }

    /**
     * Sales Performance card payload for the admin dashboard.
     *
     * period: daily|weekly|monthly — $date is an optional Y-m-d anchor
     * inside the desired period (defaults to today). The current
     * period is capped at "now" so in-progress periods never count
     * future hours/days; the previous period is the same elapsed
     * window one period earlier, giving an honest equivalent
     * comparison.
     *
     * Cached briefly — sales figures move with every order, so a
     * short TTL is the right trade-off for a dashboard hit on every
     * admin page load.
     */
    public function periodPerformance(string $period, ?string $date = null): array
    {
        $period = in_array($period, ['daily', 'weekly', 'monthly'], true) ? $period : 'daily';
        $anchorKey = $date ?: 'current';

        return Cache::remember("sales_perf:v1:{$period}:{$anchorKey}", 60,
            fn () => $this->buildPeriodPerformance($period, $date));
    }

    protected function buildPeriodPerformance(string $period, ?string $date): array
    {
        $tz = self::REPORT_TZ;
        $now = now($tz);

        try {
            $anchor = $date ? Carbon::parse($date, $tz) : $now->copy();
        } catch (\Throwable $e) {
            $anchor = $now->copy();
        }

        [$from, $to, $prevFrom, $prevTo, $series] = match ($period) {
            'weekly' => $this->weekBounds($anchor, $now),
            'monthly' => $this->monthBounds($anchor, $now),
            default => $this->dayBounds($anchor, $now),
        };

        $totals = $series['totals'];
        $prevTotals = $this->rangeTotals($prevFrom, $prevTo);

        $delta = null;
        $deltaPct = null;
        if ($prevTotals['revenue'] > 0) {
            $delta = $totals['revenue'] - $prevTotals['revenue'];
            $deltaPct = round(($delta / $prevTotals['revenue']) * 100, 1);
        } elseif ($totals['revenue'] > 0) {
            $delta = $totals['revenue'];
            $deltaPct = null; // no baseline — show as new, not +∞%
        }

        return [
            'period'       => $period,
            'anchor'       => $anchor->toDateString(),
            'range_label'  => $this->periodRangeLabel($period, $from, $to),
            'previous_label' => $this->periodRangeLabel($period, $prevFrom, $prevTo),
            'from'         => $from->toDateString(),
            'to'           => $to->toDateString(),
            'series'       => $series,
            'totals'       => $totals,
            'previous'     => $prevTotals,
            'delta'        => $delta === null ? null : round($delta, 2),
            'delta_pct'    => $deltaPct,
        ];
    }

    /** [from, to, prevFrom, prevTo, series] for a single day. */
    protected function dayBounds(Carbon $anchor, Carbon $now): array
    {
        $from = $anchor->copy()->startOfDay();
        // isSameDay within the report tz — isToday() would compare
        // against UTC now() and misfire 00:00–01:00 Douala.
        $to = $anchor->isSameDay($now) ? $now->copy() : $anchor->copy()->endOfDay();

        $prevFrom = $from->copy()->subDay();
        $prevTo = $to->copy()->subDay();

        return [$from, $to, $prevFrom, $prevTo, $this->hourlySeries($from, $to)];
    }

    /** ISO week (Mon–Sun), capped at now; previous = same window −7d. */
    protected function weekBounds(Carbon $anchor, Carbon $now): array
    {
        $from = $anchor->copy()->startOfWeek();
        $weekEnd = $from->copy()->endOfWeek();
        $to = $weekEnd->isFuture() ? $now->copy() : $weekEnd;

        $prevFrom = $from->copy()->subWeek();
        $prevTo = $to->copy()->subWeek();

        return [$from, $to, $prevFrom, $prevTo, $this->salesSeries($from, $to, 'daily')];
    }

    /** Calendar month, capped at now; previous = same window −1mo. */
    protected function monthBounds(Carbon $anchor, Carbon $now): array
    {
        $from = $anchor->copy()->startOfMonth();
        $monthEnd = $from->copy()->endOfMonth();
        $to = $monthEnd->isFuture() ? $now->copy() : $monthEnd;

        $prevFrom = $from->copy()->subMonthNoOverflow();
        $prevTo = $to->copy()->subMonthNoOverflow();

        return [$from, $to, $prevFrom, $prevTo, $this->salesSeries($from, $to, 'daily')];
    }

    protected function periodRangeLabel(string $period, Carbon $from, Carbon $to): string
    {
        return match ($period) {
            'weekly'  => 'Week of ' . $from->format('M j') . ' – ' . $to->format('M j, Y'),
            'monthly' => $from->format('F Y'),
            default   => $from->isToday() ? 'Today · ' . $from->format('D, M j, Y')
                        : $from->format('D, M j, Y'),
        };
    }
}
