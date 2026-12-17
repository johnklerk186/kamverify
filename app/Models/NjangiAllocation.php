<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One monthly Njangi reserve allocation (20,000 XAF). Lifecycle:
 *   reserved  → funds held, release date in the future
 *   available → release date reached, owner may withdraw via Fapshi
 *   withdrawn → Fapshi confirmed the payout
 *   failed    → payout failed/rejected — may be retried while available
 */
class NjangiAllocation extends Model
{
    public const STATUSES = ['reserved', 'available', 'withdrawn', 'failed'];

    protected $fillable = [
        'period', 'amount', 'status', 'release_date', 'released_at',
        'fapshi_reference', 'payout_status', 'withdrawal_requested_at',
        'withdrawal_confirmed_at', 'admin_id', 'notes',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'release_date' => 'date',
        'released_at' => 'datetime',
        'withdrawal_requested_at' => 'datetime',
        'withdrawal_confirmed_at' => 'datetime',
    ];

    public function admin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'admin_id');
    }

    public function isWithdrawable(): bool
    {
        return in_array($this->status, ['available', 'failed'], true);
    }
}
