<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\AnalyticsService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AnalyticsController extends Controller
{
    public function __construct(protected AnalyticsService $analytics) {}

    public function index(Request $request)
    {
        [$range, $from, $to] = $this->analytics->resolveRange(
            $request->query('range'),
            $request->query('from'),
            $request->query('to')
        );

        $granularity = $request->query('granularity', 'daily');
        $series = $this->analytics->salesSeries($from, $to, $granularity);
        $business = $this->analytics->businessMetrics($from, $to);
        $comparison = $this->previousPeriodComparison($from, $to);

        return view('admin.analytics.index', compact(
            'range', 'from', 'to', 'granularity', 'series', 'business', 'comparison'
        ));
    }

    /**
     * CSV export of the current range/granularity — one row per
     * bucket (day/week/month) plus a totals row. Streams so large
     * ranges never load fully into memory.
     */
    public function export(Request $request): StreamedResponse
    {
        [$range, $from, $to] = $this->analytics->resolveRange(
            $request->query('range'),
            $request->query('from'),
            $request->query('to')
        );
        $granularity = in_array($request->query('granularity'), ['daily', 'weekly', 'monthly'], true)
            ? $request->query('granularity') : 'daily';

        $series = $this->analytics->salesSeries($from, $to, $granularity);
        $filename = sprintf('sales-%s-%s-to-%s.csv', $range, $from->toDateString(), $to->toDateString());

        return response()->streamDownload(function () use ($series, $granularity) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['period', 'bucket', 'revenue_xaf', 'orders']);
            foreach ($series['labels'] as $i => $label) {
                fputcsv($out, [$granularity, $label, $series['revenue'][$i], $series['orders'][$i]]);
            }
            fputcsv($out, [$granularity, 'TOTAL', $series['totals']['revenue'], $series['totals']['orders']]);
            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    /**
     * Revenue/orders for the equivalent-length window immediately
     * before the selected range (same start gap = previous period).
     */
    protected function previousPeriodComparison(Carbon $from, Carbon $to): array
    {
        $days = (int) $from->diffInDays($to) + 1;
        $prev = $this->analytics->rangeTotals(
            $from->copy()->subDays($days),
            $to->copy()->subDays($days)
        );
        $curr = $this->analytics->rangeTotals($from, $to);

        $pct = $prev['revenue'] > 0
            ? round((($curr['revenue'] - $prev['revenue']) / $prev['revenue']) * 100, 1)
            : null;

        return ['current' => $curr, 'previous' => $prev, 'delta_pct' => $pct];
    }

    /**
     * JSON feed for the chart — lets the range/granularity selectors
     * update the chart without a full page reload.
     */
    public function salesData(Request $request): JsonResponse
    {
        [$range, $from, $to] = $this->analytics->resolveRange(
            $request->query('range'),
            $request->query('from'),
            $request->query('to')
        );

        return response()->json(
            $this->analytics->salesSeries($from, $to, $request->query('granularity', 'daily'))
        );
    }
}
