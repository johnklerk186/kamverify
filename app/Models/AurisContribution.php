<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Immutable Auris savings ledger entry. The application never updates
 * or deletes these rows — corrections are new entries, keeping the
 * financial history tamper-evident.
 */
class AurisContribution extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'amount',
        'source',
        'reference',
        'admin_id',
        'notes',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'created_at' => 'datetime',
    ];

    public function admin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'admin_id');
    }
}
