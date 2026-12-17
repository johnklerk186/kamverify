<?php

namespace App\Console\Commands;

use App\Services\AdminMailer;
use App\Services\NjangiService;
use Illuminate\Console\Command;

/**
 * Daily savings maintenance — idempotent by design:
 *   1. Reserve the current month's 20,000 XAF Njangi allocation.
 *   2. Release any allocations whose Thursday release date passed.
 *   3. Notify the owner on release day and on upcoming release.
 */
class ProcessSavings extends Command
{
    protected $signature = 'savings:process {--period= : Force a specific YYYY-MM period}';
    protected $description = 'Reserve Njangi monthly allocation, release due funds, notify owner';

    public function handle(NjangiService $njangi, AdminMailer $mailer): int
    {
        // 1. Monthly reservation — unique period key prevents duplicates.
        $allocation = $njangi->ensureReserved($this->option('period') ?: null);
        $this->info("Njangi {$allocation->period}: {$allocation->status} (release {$allocation->release_date->toDateString()})");

        // One-time reservation notice.
        if ($allocation->wasRecentlyCreated) {
            $mailer->send(
                'njangi:reserved:' . $allocation->period,
                'KamVerify — Njangi ' . $allocation->period . ' reserved',
                'Monthly Njangi reserve',
                [
                    'Period' => $allocation->period,
                    'Amount' => xaf((float) $allocation->amount),
                    'Release date' => $allocation->release_date->format('l, j F Y'),
                ]
            );
        }

        // 2. Release due allocations.
        $released = $njangi->releaseDue();
        if ($released > 0) {
            $this->info("Released {$released} allocation(s)");
            foreach (\App\Models\NjangiAllocation::where('released_at', '>=', now()->subMinute())->get() as $a) {
                $mailer->send(
                    'njangi:available:' . $a->period,
                    'KamVerify — Njangi funds available (' . $a->period . ')',
                    'Njangi withdrawal now available',
                    [
                        'Period' => $a->period,
                        'Amount' => xaf((float) $a->amount),
                        'Action' => 'Admin → AURIS Savings → Withdraw',
                    ]
                );
            }
        }

        // 3. Three-day advance reminder (dedupe by period).
        $upcoming = \App\Models\NjangiAllocation::where('status', 'reserved')
            ->whereDate('release_date', now()->addDays(3)->toDateString())->get();
        foreach ($upcoming as $a) {
            $mailer->send(
                'njangi:reminder:' . $a->period,
                'KamVerify — Njangi release in 3 days (' . $a->period . ')',
                'Upcoming Njangi release',
                [
                    'Period' => $a->period,
                    'Amount' => xaf((float) $a->amount),
                    'Release date' => $a->release_date->format('l, j F Y'),
                ]
            );
        }

        return self::SUCCESS;
    }
}
