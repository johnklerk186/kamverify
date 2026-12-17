<?php

namespace App\Services;

use App\Models\AurisContribution;
use Illuminate\Support\Facades\DB;

/**
 * AURIS LOCKED SAVINGS — the 4,900,000 XAF Toyota Auris fund.
 *
 * IMPORTANT (honest scope): this is an internal ledger of verified
 * profit allocations the owner has transferred into a REAL external
 * savings account. The database does not — and cannot — physically
 * lock money. "Locked" here means: no withdrawal path exists in the
 * application, every entry is immutable, and each contribution must
 * carry the external account's transaction reference so the balance
 * can be reconciled against the actual bank/mobile-money statement.
 *
 * This pocket is completely separate from customer wallets and from
 * the Njangi reserve — nothing here reads or writes either.
 */
class AurisSavingsService
{
    public const TARGET = 4900000.0;

    public function totalSaved(): float
    {
        return (float) AurisContribution::sum('amount');
    }

    public function remaining(): float
    {
        return max(0, self::TARGET - $this->totalSaved());
    }

    public function percent(): float
    {
        return min(100, round($this->totalSaved() / self::TARGET * 100, 1));
    }

    public function isTargetReached(): bool
    {
        return $this->totalSaved() >= self::TARGET;
    }

    /**
     * Estimated completion: average of the last 6 monthly totals,
     * projected forward. Null until at least 2 months of history.
     */
    public function estimatedCompletion(): ?string
    {
        $monthly = AurisContribution::selectRaw("strftime('%Y-%m', created_at) as ym, SUM(amount) as total")
            ->groupBy('ym')->orderByDesc('ym')->limit(6)->pluck('total', 'ym');

        if ($monthly->count() < 2) {
            return null;
        }

        $avg = $monthly->avg();
        $remaining = $this->remaining();
        if ($avg <= 0) {
            return null;
        }

        $months = ceil($remaining / $avg);
        return now()->addMonthsNoOverflow((int) $months)->format('M Y');
    }

    /**
     * Record a verified external transfer into the savings account.
     * Requires the provider/bank transaction reference — the entry is
     * meaningless for reconciliation without it.
     */
    public function recordContribution(
        float $amount,
        int $adminId,
        string $reference,
        ?string $source = 'net_profit',
        ?string $notes = null,
    ): AurisContribution {
        if ($amount <= 0) {
            throw new \InvalidArgumentException('Contribution amount must be positive.');
        }

        return DB::transaction(function () use ($amount, $adminId, $reference, $source, $notes) {
            return AurisContribution::create([
                'amount' => $amount,
                'source' => $source,
                'reference' => $reference,
                'admin_id' => $adminId,
                'notes' => $notes,
            ]);
        });
    }
}
