<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AURIS SAVINGS MANAGEMENT — two strictly separate pockets:
 *
 *  auris_contributions — immutable record of every verified profit
 *    allocation into the locked 4,900,000 XAF Auris fund. Rows are
 *    never updated or deleted by the application (append-only ledger).
 *
 *  njangi_allocations — one row per calendar month for the 20,000 XAF
 *    Njangi reserve. Tracks reserved → available → withdrawn/failed
 *    lifecycle with the Fapshi payout reference and confirmation.
 *
 * Neither table touches customer wallets, orders, or provider data.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('auris_contributions', function (Blueprint $table) {
            $table->id();
            $table->decimal('amount', 15, 2);
            $table->string('source', 100)->default('net_profit');
            $table->string('reference', 100)->nullable();
            $table->foreignId('admin_id')->constrained('users')->restrictOnDelete();
            $table->text('notes')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index('created_at');
        });

        Schema::create('njangi_allocations', function (Blueprint $table) {
            $table->id();
            $table->char('period', 7)->unique(); // YYYY-MM
            $table->decimal('amount', 15, 2);
            $table->string('status', 20)->default('reserved'); // reserved|available|withdrawn|failed
            $table->date('release_date');
            $table->timestamp('released_at')->nullable();
            $table->string('fapshi_reference', 100)->nullable();
            $table->string('payout_status', 30)->nullable(); // pending|success|failed at Fapshi
            $table->timestamp('withdrawal_requested_at')->nullable();
            $table->timestamp('withdrawal_confirmed_at')->nullable();
            $table->foreignId('admin_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['status', 'release_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('njangi_allocations');
        Schema::dropIfExists('auris_contributions');
    }
};
