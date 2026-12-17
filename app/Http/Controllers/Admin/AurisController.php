<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\NjangiAllocation;
use App\Services\AurisSavingsService;
use App\Services\AuditService;
use App\Services\NjangiService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * AURIS SAVINGS MANAGEMENT — owner-only financial dashboard.
 *
 * Two strictly separate pockets:
 *   - Auris locked savings (4,900,000 XAF target, immutable ledger)
 *   - Monthly Njangi reserve (20,000 XAF, scheduled release + Fapshi payout)
 *
 * All routes sit behind the admin guard; every mutation is validated,
 * transaction-safe, and audit-logged.
 */
class AurisController extends Controller
{
    public function __construct(
        protected AurisSavingsService $auris,
        protected NjangiService $njangi,
        protected AuditService $audit,
    ) {}

    public function index()
    {
        $auris = [
            'target' => AurisSavingsService::TARGET,
            'saved' => $this->auris->totalSaved(),
            'remaining' => $this->auris->remaining(),
            'percent' => $this->auris->percent(),
            'reached' => $this->auris->isTargetReached(),
            'eta' => $this->auris->estimatedCompletion(),
            'count' => \App\Models\AurisContribution::count(),
        ];

        // Ensure this month's reserve exists, then refresh releases.
        $this->njangi->ensureReserved();
        $this->njangi->releaseDue();

        $next = $this->njangi->nextRelease();
        $njangi = [
            'monthly' => NjangiService::MONTHLY_AMOUNT,
            'reserved' => $this->njangi->reservedBalance(),
            'available' => $this->njangi->availableBalance(),
            'next' => $next,
            'countdown_days' => $next ? max(0, now()->startOfDay()->diffInDays($next->release_date, false)) : null,
        ];

        $contributions = \App\Models\AurisContribution::with('admin:id,name')
            ->latest('created_at')->limit(50)->get();
        $allocations = NjangiAllocation::with('admin:id,name')
            ->latest('period')->limit(24)->get();

        // Recent milestone crossings for the activity feed.
        $recent = NjangiAllocation::where('status', 'withdrawn')
            ->latest('withdrawal_confirmed_at')->limit(10)->get();

        return view('admin.auris.index', compact(
            'auris', 'njangi', 'contributions', 'allocations', 'recent'
        ));
    }

    /**
     * Record a verified external transfer into the Auris savings
     * account. The bank/mobile-money reference is REQUIRED — without
     * it the entry can't be reconciled and is rejected.
     */
    public function storeContribution(Request $request)
    {
        $data = $request->validate([
            'amount' => 'required|numeric|min:1|max:999999999',
            'reference' => 'required|string|min:4|max:100',
            'source' => 'nullable|string|max:100',
            'notes' => 'nullable|string|max:500',
        ]);

        $contribution = $this->auris->recordContribution(
            (float) $data['amount'],
            Auth::guard('admin')->id(),
            trim($data['reference']),
            $data['source'] ?? 'net_profit',
            $data['notes'] ?? null,
        );

        $pct = $this->auris->percent();
        $this->audit->log('auris.contribution', $contribution, null, [
            'amount' => $data['amount'], 'reference' => $data['reference'],
        ]);

        // Milestone notifications at 25/50/75/100%.
        foreach ([25, 50, 75, 100] as $milestone) {
            if ($pct >= $milestone) {
                $prev = \App\Models\AurisContribution::where('created_at', '<', $contribution->created_at)->sum('amount');
                if ((($prev) / AurisSavingsService::TARGET * 100) < $milestone) {
                    app(\App\Services\AdminMailer::class)->send(
                        "auris:milestone:{$milestone}:" . now()->format('Y-m'),
                        "KamVerify — Auris savings reached {$milestone}%",
                        "Auris savings milestone",
                        [
                            'Saved' => xaf($this->auris->totalSaved()),
                            'Target' => xaf(AurisSavingsService::TARGET),
                            'Progress' => $pct . '%',
                        ]
                    );
                    break;
                }
            }
        }

        return back()->with('success', 'Contribution of ' . xaf((float) $data['amount']) . ' recorded.');
    }

    /**
     * Owner-authorized Njangi withdrawal via Fapshi payout. The
     * allocation is only marked 'withdrawn' after the provider
     * confirms — pending/failed states stay retryable.
     */
    public function requestWithdrawal(Request $request, NjangiAllocation $allocation)
    {
        $data = $request->validate(['confirm' => 'required|string|in:WITHDRAW']);

        try {
            $updated = $this->njangi->requestWithdrawal($allocation, Auth::guard('admin')->id());
        } catch (\Throwable $e) {
            return back()->with('error', 'Withdrawal failed: ' . $e->getMessage());
        }

        $this->audit->log('njangi.withdrawal', $allocation, null, [
            'period' => $allocation->period,
            'amount' => $allocation->amount,
            'status' => $updated->status,
            'reference' => $updated->fapshi_reference,
        ]);

        app(\App\Services\AdminMailer::class)->send(
            'njangi:withdrawal:' . $allocation->period . ':' . $updated->status,
            'KamVerify — Njangi ' . ucfirst($updated->status) . ' (' . $allocation->period . ')',
            'Njangi reserve withdrawal',
            array_filter([
                'Period' => $allocation->period,
                'Amount' => xaf((float) $allocation->amount),
                'Status' => $updated->status,
                'Fapshi ref' => $updated->fapshi_reference,
            ])
        );

        return back()->with(
            $updated->status === 'withdrawn' ? 'success' : 'error',
            $updated->status === 'withdrawn'
                ? 'Njangi withdrawal confirmed by Fapshi.'
                : 'Withdrawal submitted — Fapshi status: ' . ($updated->payout_status ?? 'pending')
        );
    }

    /** CSV export of both pockets for external reconciliation. */
    public function report()
    {
        $contributions = \App\Models\AurisContribution::with('admin:id,name')->latest('created_at')->get();
        $allocations = NjangiAllocation::with('admin:id,name')->latest('period')->get();

        $csv = "AURIS SAVINGS REPORT — generated " . now()->toDateTimeString() . "\n\n";
        $csv .= "AURIS CONTRIBUTIONS\nAmount,Date,Source,Reference,Admin,Notes\n";
        foreach ($contributions as $c) {
            $csv .= implode(',', [
                $c->amount, $c->created_at->toDateTimeString(), $c->source,
                '"' . str_replace('"', '""', (string) $c->reference) . '"',
                '"' . ($c->admin->name ?? '') . '"',
                '"' . str_replace('"', '""', (string) $c->notes) . '"',
            ]) . "\n";
        }
        $csv .= "\nNJANGI ALLOCATIONS\nPeriod,Amount,Status,Release date,Fapshi ref,Payout status,Confirmed at\n";
        foreach ($allocations as $a) {
            $csv .= implode(',', [
                $a->period, $a->amount, $a->status, $a->release_date->toDateString(),
                $a->fapshi_reference ?? '', $a->payout_status ?? '',
                $a->withdrawal_confirmed_at?->toDateTimeString() ?? '',
            ]) . "\n";
        }

        return response($csv, 200, [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="auris-report-' . now()->format('Y-m-d') . '.csv"',
        ]);
    }
}
