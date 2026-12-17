<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Wallet;
use Illuminate\Http\Request;

/**
 * Customer wallet balances — the "money in KamVerify" view.
 * Lists every customer wallet with deposited/withdrawn/balance so
 * the admin can see exactly who is holding funds.
 */
class WalletController extends Controller
{
    public function index(Request $request)
    {
        $query = Wallet::with(['user' => fn ($q) => $q->withCount('orders')])
            ->whereHas('user', fn ($q) => $q->where('role', 'customer'));

        if ($search = trim((string) $request->query('search'))) {
            $query->whereHas('user', fn ($q) => $q
                ->where('name', 'like', "%{$search}%")
                ->orWhere('email', 'like', "%{$search}%"));
        }

        // Only funded wallets by default — zero-balance accounts add
        // noise; ?all=1 shows everyone.
        if (!$request->boolean('all')) {
            $query->where('balance', '>', 0);
        }

        $sort = $request->query('sort', 'balance_desc');
        match ($sort) {
            'balance_asc'  => $query->orderBy('balance'),
            'deposited'    => $query->orderByDesc('total_deposited'),
            'name'         => $query->orderBy(
                \App\Models\User::select('name')->whereColumn('users.id', 'wallets.user_id')->limit(1)
            ),
            default        => $query->orderByDesc('balance'),
        };

        $wallets = $query->paginate(25)->withQueryString();

        // Headline totals across ALL customer wallets (unfiltered by
        // search/sort, but respecting the funded-only default view).
        $totalsQuery = Wallet::whereHas('user', fn ($q) => $q->where('role', 'customer'));
        if (!$request->boolean('all')) {
            $totalsQuery->where('balance', '>', 0);
        }
        $totals = [
            'balance'    => (float) (clone $totalsQuery)->sum('balance'),
            'deposited'  => (float) (clone $totalsQuery)->sum('total_deposited'),
            'withdrawn'  => (float) (clone $totalsQuery)->sum('total_withdrawn'),
            'funded'     => (clone $totalsQuery)->count(),
        ];

        return view('admin.wallets.index', compact('wallets', 'totals', 'sort'));
    }
}
