<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Wallet;
use App\Services\AuditService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class UserController extends Controller
{
    protected AuditService $auditService;

    public function __construct(AuditService $auditService)
    {
        $this->auditService = $auditService;
    }

    public function index(Request $request)
    {
        $query = User::where('role', 'customer');

        if ($request->has('search')) {
            $search = $request->get('search');
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%");
            });
        }

        $users = $query->orderBy('created_at', 'desc')->paginate(20);

        return view('admin.users.index', compact('users'));
    }

    public function show(User $user)
    {
        $wallet = $user->wallet;
        $orders = $user->orders()->orderBy('created_at', 'desc')->limit(20)->get();
        $transactions = $wallet ? $wallet->transactions()->orderBy('created_at', 'desc')->limit(20)->get() : collect();
        $totalSpent = app(\App\Services\OrderService::class)->totalSpent($user);

        // Single-use token for the wallet-adjust form — a resubmitted
        // form (double-click, refresh, browser retry) is rejected so a
        // credit can never be applied twice.
        $adjustToken = \Illuminate\Support\Str::random(48);
        session(['wallet_adjust_token' => $adjustToken]);

        return view('admin.users.show', compact('user', 'wallet', 'orders', 'transactions', 'totalSpent', 'adjustToken'));
    }

    public function toggleStatus(User $user)
    {
        $oldValues = ['is_active' => $user->is_active];
        $user->update(['is_active' => !$user->is_active]);

        $this->auditService->log(
            'user.status.toggle',
            $user,
            $oldValues,
            ['is_active' => $user->is_active]
        );

        return back()->with('success', 'User status updated successfully.');
    }

    /**
     * Manual wallet adjustment — credit (deposit/compensation) or debit
     * (correction). Whole XAF only, wallet row-locked, audit-logged, and
     * the customer is notified. Debits can never push a balance negative.
     */
    public function adjustWallet(Request $request, User $user)
    {
        if ($user->isAdmin()) {
            return back()->with('error', 'Cannot adjust an admin wallet.');
        }

        $data = $request->validate([
            'direction' => 'required|in:credit,debit',
            'amount'    => 'required|integer|min:1|max:10000000',
            'reason'    => 'required|string|max:255',
        ]);

        // Single-use form token — kills double-click, refresh-resubmit
        // and browser retry duplicates. The token is consumed only after
        // a successful adjustment so a failed attempt can be retried.
        $token = (string) $request->input('_submit_token');
        $expected = (string) session('wallet_adjust_token');
        if ($token === '' || $expected === '' || !hash_equals($expected, $token)) {
            return back()->withInput()->with('error',
                'This adjustment form was already submitted. Refresh the page and try again if it did not apply.');
        }

        // Serialize concurrent submissions for this user — a second
        // request arriving mid-flight is rejected outright.
        $lock = \Illuminate\Support\Facades\Cache::lock('wallet-adjust:' . $user->id, 15);
        if (!$lock->get()) {
            return back()->withInput()->with('error', 'Another wallet adjustment is already being processed for this user.');
        }

        try {
        $amount = (int) $data['amount'];
        $wallet = $user->wallet;
        $oldBalance = $wallet ? (float) $wallet->balance : 0.0;
        $walletService = app(\App\Services\WalletService::class);

        try {
            if ($data['direction'] === 'credit') {
                $txn = $walletService->deposit(
                    $user,
                    $amount,
                    'Admin credit — ' . $data['reason'],
                    ['admin_id' => $request->user()->id, 'reason' => $data['reason']],
                    'adjustment'
                );
            } else {
                $txn = $walletService->withdraw(
                    $user,
                    $amount,
                    'Admin debit — ' . $data['reason'],
                    ['admin_id' => $request->user()->id, 'reason' => $data['reason']],
                    'adjustment'
                );
            }
        } catch (\Exception $e) {
            return back()->withInput()->with('error', 'Adjustment failed: ' . $e->getMessage());
        }

        $newBalance = (float) $user->wallet->fresh()->balance;

        $this->auditService->log(
            'user.wallet.adjust',
            $user,
            ['balance' => $oldBalance],
            [
                'balance' => $newBalance,
                'direction' => $data['direction'],
                'amount' => $amount,
                'reason' => $data['reason'],
                'transaction' => $txn->transaction_id,
            ]
        );

        $user->notify(new \App\Notifications\KamVerifyNotification(
            'wallet_adjusted',
            $data['direction'] === 'credit' ? 'Wallet Credited' : 'Wallet Debited',
            ($data['direction'] === 'credit' ? '+' : '−') . xaf($amount)
                . ' was ' . ($data['direction'] === 'credit' ? 'added to' : 'deducted from')
                . ' your wallet. Reason: ' . $data['reason'],
            route('wallet.index'),
            'View Wallet',
            'fa-wallet'
        ));

        // Consume the single-use token — any resubmit of this form now fails.
        session()->forget('wallet_adjust_token');

        return back()->with('success',
            ucfirst($data['direction']) . ' of ' . xaf($amount) . ' applied. New balance: ' . xaf($newBalance) . '.');
        } finally {
            $lock->release();
        }
    }

    /**
     * Password assist — resend the customer's own password-reset
     * email when self-service recovery fails (wrong email, mail
     * delay, etc.). Audit-logged; the link itself is the standard
     * single-use broker token.
     */
    public function sendResetLink(User $user)
    {
        if ($user->isAdmin()) {
            return back()->with('error', 'Cannot reset an admin password from here.');
        }

        $status = \Illuminate\Support\Facades\Password::sendResetLink(
            ['email' => $user->email]
        );

        $this->auditService->log(
            'user.password.reset_link_sent',
            $user,
            [],
            ['email' => $user->email, 'status' => $status]
        );

        return $status === \Illuminate\Support\Facades\Password::RESET_LINK_SENT
            ? back()->with('success', 'Password reset link sent to ' . $user->email . '.')
            : back()->with('error', 'Could not send reset link. Ask the customer to try again or set a temporary password below.');
    }

    /**
     * Set a temporary password directly — for customers who cannot
     * receive email at all. The admin reads the temp password to the
     * customer (or shares it via support), who then changes it in
     * Profile. Audit-logged; never stored or shown in plaintext.
     */
    public function setPassword(Request $request, User $user)
    {
        if ($user->isAdmin()) {
            return back()->with('error', 'Cannot reset an admin password from here.');
        }

        $data = $request->validate([
            'password' => ['required', 'confirmed', \Illuminate\Validation\Rules\Password::defaults()],
        ]);

        $user->update(['password' => Hash::make($data['password'])]);
        $user->setRememberToken(str()->random(60));

        $this->auditService->log(
            'user.password.admin_set',
            $user,
            [],
            ['set_by' => $request->user()->id]
        );

        $user->notify(new \App\Notifications\KamVerifyNotification(
            'password_changed',
            'Password Updated',
            'Your KamVerify password was reset by our support team. If this was not requested, contact support immediately.',
            route('profile.edit'),
            'Review Account',
            'fa-key'
        ));

        return back()->with('success',
            'Temporary password set for ' . $user->email . '. Share it securely — the customer should change it in Profile.');
    }

    public function destroy(User $user)
    {
        if ($user->isAdmin()) {
            return back()->with('error', 'Cannot delete admin users.');
        }

        $this->auditService->log('user.delete', $user);

        $user->delete();

        return redirect()->route('admin.users.index')
            ->with('success', 'User deleted successfully.');
    }
}