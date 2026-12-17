<x-admin-layout>
    <x-slot name="title">Auris Savings</x-slot>
    <x-slot name="header">AURIS SAVINGS MANAGEMENT</x-slot>

    <div class="space-y-6">
        {{-- ===== AURIS LOCKED SAVINGS ===== --}}
        <div class="kv-card overflow-hidden">
            <div class="bg-ink-900 text-white px-6 py-5 flex flex-wrap items-center justify-between gap-4">
                <div>
                    <p class="text-[11px] font-semibold uppercase tracking-widest text-brand-400">Locked Savings Fund</p>
                    <h2 class="text-xl font-extrabold mt-0.5">Toyota Auris — 2010 <span class="text-ink-400 font-medium text-sm">+ registration</span></h2>
                </div>
                <div class="text-right">
                    <p class="text-[11px] uppercase tracking-widest text-ink-400">Target</p>
                    <p class="text-lg font-extrabold">{{ xaf($auris['target']) }}</p>
                </div>
            </div>

            <div class="p-6">
                <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
                    <div class="rounded-xl bg-emerald-50 border border-emerald-200 px-4 py-3">
                        <p class="text-[11px] font-semibold uppercase text-emerald-700">Saved</p>
                        <p class="text-xl font-extrabold text-emerald-800 mt-0.5">{{ xaf($auris['saved']) }}</p>
                    </div>
                    <div class="rounded-xl bg-ink-50 px-4 py-3">
                        <p class="text-[11px] font-semibold uppercase text-ink-500">Remaining</p>
                        <p class="text-xl font-extrabold text-ink-900 mt-0.5">{{ xaf($auris['remaining']) }}</p>
                    </div>
                    <div class="rounded-xl bg-ink-50 px-4 py-3">
                        <p class="text-[11px] font-semibold uppercase text-ink-500">Progress</p>
                        <p class="text-xl font-extrabold text-ink-900 mt-0.5">{{ $auris['percent'] }}%</p>
                    </div>
                    <div class="rounded-xl bg-ink-50 px-4 py-3">
                        <p class="text-[11px] font-semibold uppercase text-ink-500">Est. completion</p>
                        <p class="text-xl font-extrabold text-ink-900 mt-0.5">{{ $auris['eta'] ?? '—' }}</p>
                    </div>
                </div>

                <div class="mt-5">
                    <div class="flex justify-between text-xs font-semibold text-ink-500 mb-1.5">
                        <span>{{ number_format($auris['percent'], 1) }}% funded</span>
                        <span>{{ $auris['count'] }} contributions</span>
                    </div>
                    <div class="h-3.5 rounded-full bg-ink-100 overflow-hidden">
                        <div class="h-full rounded-full bg-gradient-to-r from-brand-600 to-emerald-500 transition-all duration-700"
                             style="width: {{ min(100, $auris['percent']) }}%"></div>
                    </div>
                </div>

                @if($auris['reached'])
                    <div class="mt-4 rounded-xl bg-amber-50 border border-amber-300 px-4 py-3 text-sm text-amber-800 font-medium">
                        <i class="fas fa-flag-checkered mr-1.5"></i> Target reached — unlocking and purchase authorization is an explicit owner decision, recorded in audit logs.
                    </div>
                @endif

                {{-- Record contribution --}}
                <form method="POST" action="{{ route('admin.auris.contributions.store') }}" class="mt-6 rounded-xl border border-ink-200 p-4">
                    @csrf
                    <p class="text-sm font-bold text-ink-900 mb-3"><i class="fas fa-plus-circle text-brand-600 mr-1.5"></i>Record verified transfer into savings account</p>
                    <div class="grid sm:grid-cols-4 gap-3">
                        <div>
                            <label class="kv-label">Amount (XAF)</label>
                            <input name="amount" type="number" min="1" step="1" required placeholder="500000" class="kv-input">
                        </div>
                        <div>
                            <label class="kv-label">External reference *</label>
                            <input name="reference" required maxlength="100" placeholder="MTN MoMo / bank ref" class="kv-input">
                        </div>
                        <div>
                            <label class="kv-label">Source</label>
                            <input name="source" maxlength="100" value="net_profit" class="kv-input">
                        </div>
                        <div>
                            <label class="kv-label">Notes</label>
                            <input name="notes" maxlength="500" placeholder="Optional" class="kv-input">
                        </div>
                    </div>
                    <button class="kv-btn-primary mt-3 !py-2 text-xs"><i class="fas fa-check"></i> Record contribution</button>
                    <p class="mt-2 text-[11px] text-ink-400">Only actual verified net profit — never customer funds or operating capital. Entries are immutable.</p>
                </form>
            </div>
        </div>

        {{-- ===== NJANGI RESERVE ===== --}}
        <div class="kv-card p-6">
            <div class="flex flex-wrap items-center justify-between gap-3 mb-5">
                <div>
                    <h3 class="font-bold text-ink-900"><i class="fas fa-hand-holding-dollar text-brand-600 mr-1.5"></i>Monthly Njangi Reserve</h3>
                    <p class="text-xs text-ink-500 mt-0.5">Separate pocket — never counted toward the Auris target.</p>
                </div>
                <a href="{{ route('admin.auris.report') }}" class="kv-btn-secondary !py-1.5 text-xs"><i class="fas fa-file-csv"></i> Download CSV report</a>
            </div>

            <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
                <div class="rounded-xl bg-ink-50 px-4 py-3">
                    <p class="text-[11px] font-semibold uppercase text-ink-500">Monthly</p>
                    <p class="text-lg font-extrabold text-ink-900 mt-0.5">{{ xaf($njangi['monthly']) }}</p>
                </div>
                <div class="rounded-xl bg-sky-50 border border-sky-200 px-4 py-3">
                    <p class="text-[11px] font-semibold uppercase text-sky-700">Reserved</p>
                    <p class="text-lg font-extrabold text-sky-800 mt-0.5">{{ xaf($njangi['reserved']) }}</p>
                </div>
                <div class="rounded-xl bg-emerald-50 border border-emerald-200 px-4 py-3">
                    <p class="text-[11px] font-semibold uppercase text-emerald-700">Available</p>
                    <p class="text-lg font-extrabold text-emerald-800 mt-0.5">{{ xaf($njangi['available']) }}</p>
                </div>
                <div class="rounded-xl bg-ink-50 px-4 py-3">
                    <p class="text-[11px] font-semibold uppercase text-ink-500">Next release</p>
                    <p class="text-lg font-extrabold text-ink-900 mt-0.5">
                        {{ $njangi['next'] ? $njangi['next']->release_date->format('D j M') : '—' }}
                    </p>
                    @if($njangi['countdown_days'] !== null)
                        <p class="text-[11px] text-ink-500">in {{ $njangi['countdown_days'] }} day(s)</p>
                    @endif
                </div>
            </div>

            <div class="mt-5 overflow-x-auto">
                <table class="w-full text-sm min-w-[560px]">
                    <thead><tr class="text-left text-[11px] uppercase tracking-wide text-ink-400 border-b border-ink-100">
                        <th class="pb-2">Period</th><th class="pb-2">Amount</th><th class="pb-2">Status</th><th class="pb-2">Release</th><th class="pb-2">Fapshi ref</th><th class="pb-2"></th>
                    </tr></thead>
                    <tbody class="divide-y divide-ink-50">
                    @forelse($allocations as $a)
                        <tr>
                            <td class="py-2.5 font-semibold text-ink-900">{{ $a->period }}</td>
                            <td class="py-2.5 text-ink-700">{{ xaf((float) $a->amount) }}</td>
                            <td class="py-2.5">
                                <span class="kv-badge {{ match($a->status) {
                                    'withdrawn' => 'bg-emerald-100 text-emerald-700',
                                    'available' => 'bg-sky-100 text-sky-700',
                                    'failed' => 'bg-red-100 text-red-700',
                                    default => 'bg-amber-100 text-amber-700',
                                } }}">{{ $a->status }}</span>
                            </td>
                            <td class="py-2.5 text-ink-500 text-xs">{{ $a->release_date->format('D j M Y') }}</td>
                            <td class="py-2.5 text-xs font-mono text-ink-500">{{ $a->fapshi_reference ?? '—' }}</td>
                            <td class="py-2.5 text-right">
                                @if($a->isWithdrawable())
                                    <form method="POST" action="{{ route('admin.auris.njangi.withdraw', $a) }}" onsubmit="return confirm('Send {{ xaf((float)$a->amount) }} via Fapshi payout now?')">
                                        @csrf
                                        <input type="hidden" name="confirm" value="WITHDRAW">
                                        <button class="kv-btn-primary !py-1.5 text-xs"><i class="fas fa-paper-plane"></i> Withdraw</button>
                                    </form>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="py-6 text-center text-ink-400 text-sm">No allocations yet — the daily scheduler creates them automatically.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        {{-- ===== CONTRIBUTION HISTORY ===== --}}
        <div class="kv-card p-6">
            <h3 class="font-bold text-ink-900 mb-4"><i class="fas fa-clock-rotate-left text-brand-600 mr-1.5"></i>Auris contribution history</h3>
            <div class="overflow-x-auto">
                <table class="w-full text-sm min-w-[640px]">
                    <thead><tr class="text-left text-[11px] uppercase tracking-wide text-ink-400 border-b border-ink-100">
                        <th class="pb-2">Date</th><th class="pb-2">Amount</th><th class="pb-2">Source</th><th class="pb-2">Reference</th><th class="pb-2">Admin</th><th class="pb-2">Notes</th>
                    </tr></thead>
                    <tbody class="divide-y divide-ink-50">
                    @forelse($contributions as $c)
                        <tr>
                            <td class="py-2.5 text-ink-500 text-xs whitespace-nowrap">{{ $c->created_at->format('d M Y H:i') }}</td>
                            <td class="py-2.5 font-bold text-emerald-700">{{ xaf((float) $c->amount) }}</td>
                            <td class="py-2.5 text-ink-700">{{ $c->source }}</td>
                            <td class="py-2.5 font-mono text-xs text-ink-500">{{ $c->reference }}</td>
                            <td class="py-2.5 text-ink-700">{{ $c->admin->name ?? '—' }}</td>
                            <td class="py-2.5 text-ink-400 text-xs">{{ \Illuminate\Support\Str::limit($c->notes, 40) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="py-6 text-center text-ink-400 text-sm">No contributions recorded yet.</td>
                    </tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</x-admin-layout>
