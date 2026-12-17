<?php

namespace App\Services;

use App\Models\NjangiAllocation;
use App\Services\Payments\FapshiPaymentProvider;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * MONTHLY NJANGI RESERVE — a separate 20,000 XAF/month pocket.
 *
 * Schedule: funds are RESERVED on the 1st, become AVAILABLE exactly
 * three calendar days before the last Sunday of the month (i.e. the
 * preceding Thursday), and the owner then authorizes a Fapshi payout.
 *
 * Fapshi payouts are NOT scheduled by this service — the owner clicks
 * "Withdraw" once funds are available, and the payout is only marked
 * 'withdrawn' after Fapshi confirms success. Pending/failed states
 * are preserved so nothing is double-paid.
 */
class NjangiService
{
    public const MONTHLY_AMOUNT = 20000.0;
    public const RELEASE_DAYS_BEFORE_SUNDAY = 3;

    /** Last Sunday of the given month (Carbon keeps it in-month). */
    public function lastSundayOfMonth(?Carbon $month = null): Carbon
    {
        $end = ($month ?? now())->copy()->endOfMonth();

        return $end->isSunday() ? $end : $end->previous(Carbon::SUNDAY);
    }

    /** Release date = 3 calendar days before that Sunday (a Thursday). */
    public function releaseDateFor(string $period): Carbon
    {
        [$y, $m] = array_map('intval', explode('-', $period));
        $end = Carbon::create($y, $m, 1)->endOfMonth();
        $sunday = $end->isSunday() ? $end : $end->previous(Carbon::SUNDAY);

        return $sunday->copy()->subDays(self::RELEASE_DAYS_BEFORE_SUNDAY)->startOfDay();
    }

    /** Current period key YYYY-MM. */
    public function currentPeriod(): string
    {
        return now()->format('Y-m');
    }

    /**
     * Idempotent monthly reservation — safe to run daily; the unique
     * period key plus row lock makes double-allocation impossible.
     */
    public function ensureReserved(?string $period = null): NjangiAllocation
    {
        $period = $period ?? $this->currentPeriod();

        return DB::transaction(function () use ($period) {
            $existing = NjangiAllocation::where('period', $period)->lockForUpdate()->first();
            if ($existing) {
                return $existing;
            }

            return NjangiAllocation::create([
                'period' => $period,
                'amount' => self::MONTHLY_AMOUNT,
                'status' => 'reserved',
                'release_date' => $this->releaseDateFor($period),
            ]);
        });
    }

    /** Flip reserved → available once the release date has passed. */
    public function releaseDue(): int
    {
        return NjangiAllocation::where('status', 'reserved')
            ->where('release_date', '<=', now()->toDateString())
            ->update([
                'status' => 'available',
                'released_at' => now(),
            ]);
    }

    public function reservedBalance(): float
    {
        return (float) NjangiAllocation::where('status', 'reserved')->sum('amount');
    }

    public function availableBalance(): float
    {
        return (float) NjangiAllocation::whereIn('status', ['available', 'failed'])->sum('amount');
    }

    /** Next upcoming release across all periods. */
    public function nextRelease(): ?NjangiAllocation
    {
        return NjangiAllocation::whereIn('status', ['reserved', 'available'])
            ->orderBy('release_date')->first();
    }

    /**
     * Owner-authorized Fapshi payout for an available allocation.
     * Marks withdrawn ONLY on confirmed provider success; any failure
     * keeps the allocation withdrawable ('failed' status) for retry.
     */
    public function requestWithdrawal(NjangiAllocation $allocation, int $adminId): NjangiAllocation
    {
        if (!$allocation->isWithdrawable()) {
            throw new \DomainException('This Njangi allocation is not available for withdrawal.');
        }

        // Single-flight: lock the row so two clicks can't double-pay.
        $allocation = DB::transaction(function () use ($allocation, $adminId) {
            $locked = NjangiAllocation::where('id', $allocation->id)->lockForUpdate()->firstOrFail();
            if (!$locked->isWithdrawable()) {
                throw new \DomainException('This Njangi allocation is not available for withdrawal.');
            }
            $locked->forceFill([
                'withdrawal_requested_at' => now(),
                'admin_id' => $adminId,
            ])->save();

            return $locked;
        });

        try {
            $provider = app(FapshiPaymentProvider::class);
            $result = $provider->requestPayout([
                'amount' => (float) $allocation->amount,
                'currency' => 'XAF',
                'external_id' => 'njangi-' . $allocation->period,
                'message' => 'KamVerify Njangi reserve ' . $allocation->period,
            ]);

            $reference = $result['reference'] ?? $result['transId'] ?? $result['id'] ?? null;
            $status = strtolower((string) ($result['status'] ?? 'pending'));

            $confirmed = in_array($status, ['success', 'completed', 'paid'], true);
            $failed = in_array($status, ['failed', 'rejected', 'cancelled'], true);

            $allocation->forceFill([
                'fapshi_reference' => $reference,
                'payout_status' => $confirmed ? 'success' : ($failed ? 'failed' : 'pending'),
                'status' => $confirmed ? 'withdrawn' : ($failed ? 'failed' : 'available'),
                'withdrawal_confirmed_at' => $confirmed ? now() : null,
            ])->save();

            return $allocation->fresh();
        } catch (\Throwable $e) {
            // Provider unreachable — keep it withdrawable, record nothing false.
            $allocation->forceFill(['status' => 'failed', 'payout_status' => 'error'])->save();
            throw $e;
        }
    }
}
