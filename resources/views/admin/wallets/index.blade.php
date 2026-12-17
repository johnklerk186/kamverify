<x-admin-layout>
    <x-slot name="title">Wallets</x-slot>
    <x-slot name="header">Customer wallets</x-slot>

    @php
        $sorts = [
            'balance_desc' => 'Balance: high → low',
            'balance_asc'  => 'Balance: low → high',
            'deposited'    => 'Most deposited',
            'name'         => 'Name A–Z',
        ];
    @endphp

    <div class="space-y-5">
        {{-- Headline totals --}}
        <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
            <x-stat-card label="Available in wallets" :value="xaf($totals['balance'])" icon="fa-wallet" accent="violet" />
            <x-stat-card label="Total deposited" :value="xaf($totals['deposited'])" icon="fa-arrow-down" accent="blue" />
            <x-stat-card label="Total withdrawn" :value="xaf($totals['withdrawn'])" icon="fa-arrow-up" accent="amber" />
            <x-stat-card label="Funded accounts" :value="number_format($totals['funded'])" icon="fa-users" accent="brand" />
        </div>

        {{-- Filters --}}
        <form method="GET" action="{{ route('admin.wallets.index') }}" class="kv-card p-4 flex flex-col sm:flex-row gap-3">
            <div class="relative flex-1">
                <i class="fas fa-search absolute left-3.5 top-1/2 -translate-y-1/2 text-ink-400 text-xs"></i>
                <input type="text" name="search" value="{{ request('search') }}" placeholder="Search name or email…" class="kv-input !pl-9">
            </div>
            <select name="sort" class="kv-input sm:w-44" onchange="this.form.submit()">
                @foreach($sorts as $key => $label)
                    <option value="{{ $key }}" @selected($sort === $key)>{{ $label }}</option>
                @endforeach
            </select>
            <label class="flex items-center gap-2 text-sm text-ink-600 cursor-pointer whitespace-nowrap">
                <input type="checkbox" name="all" value="1" @checked(request()->boolean('all')) onchange="this.form.submit()" class="accent-brand-600">
                Show zero balances
            </label>
            <button type="submit" class="kv-btn-secondary shrink-0"><i class="fas fa-filter"></i> Search</button>
        </form>

        <div class="kv-card overflow-hidden">
            @if($wallets->isEmpty())
                <x-empty-state icon="fa-wallet" title="No funded wallets" message="Customer wallet balances will appear here once they deposit." />
            @else
                <div class="hidden md:block overflow-x-auto">
                    <table class="w-full">
                        <thead class="bg-ink-50/70 border-b border-ink-100">
                            <tr>
                                <th class="kv-th">Customer</th>
                                <th class="kv-th text-right">Balance</th>
                                <th class="kv-th text-right">Deposited</th>
                                <th class="kv-th text-right">Withdrawn</th>
                                <th class="kv-th text-right">Orders</th>
                                <th class="kv-th">Joined</th>
                                <th class="kv-th"></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-ink-100">
                            @foreach($wallets as $w)
                                @php $u = $w->user; @endphp
                                <tr class="hover:bg-ink-50/60 transition">
                                    <td class="kv-td">
                                        <div class="flex items-center gap-3">
                                            <span class="w-9 h-9 rounded-full bg-brand-100 text-brand-700 grid place-items-center text-xs font-bold shrink-0">
                                                {{ strtoupper(substr($u->name ?? '?', 0, 1)) }}
                                            </span>
                                            <div class="min-w-0">
                                                <p class="font-semibold text-ink-900 truncate">{{ $u->name ?? '—' }}</p>
                                                <p class="text-xs text-ink-400 truncate">{{ $u->email ?? '' }}</p>
                                            </div>
                                        </div>
                                    </td>
                                    <td class="kv-td text-right font-bold text-ink-900 tabular-nums">{{ xaf($w->balance) }}</td>
                                    <td class="kv-td text-right text-ink-600 tabular-nums">{{ xaf($w->total_deposited) }}</td>
                                    <td class="kv-td text-right text-ink-600 tabular-nums">{{ xaf($w->total_withdrawn) }}</td>
                                    <td class="kv-td text-right text-ink-600">{{ number_format($u->orders_count ?? 0) }}</td>
                                    <td class="kv-td text-xs text-ink-500">{{ $u->created_at?->format('M d, Y') }}</td>
                                    <td class="kv-td text-right">
                                        <a href="{{ route('admin.users.show', $u) }}" class="text-brand-600 hover:text-brand-700 font-semibold text-sm">View</a>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot class="bg-ink-50/70 border-t border-ink-100">
                            <tr>
                                <td class="kv-td font-bold text-ink-900">Page totals</td>
                                <td class="kv-td text-right font-bold text-ink-900 tabular-nums">{{ xaf($wallets->sum('balance')) }}</td>
                                <td class="kv-td text-right font-semibold text-ink-700 tabular-nums">{{ xaf($wallets->sum('total_deposited')) }}</td>
                                <td class="kv-td text-right font-semibold text-ink-700 tabular-nums">{{ xaf($wallets->sum('total_withdrawn')) }}</td>
                                <td colspan="3"></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>

                <ul class="md:hidden divide-y divide-ink-100">
                    @foreach($wallets as $w)
                        @php $u = $w->user; @endphp
                        <li>
                            <a href="{{ route('admin.users.show', $u) }}" class="flex items-center gap-3 px-5 py-4 active:bg-ink-50">
                                <span class="w-9 h-9 rounded-full bg-brand-100 text-brand-700 grid place-items-center text-xs font-bold shrink-0">
                                    {{ strtoupper(substr($u->name ?? '?', 0, 1)) }}
                                </span>
                                <div class="flex-1 min-w-0">
                                    <p class="text-sm font-semibold text-ink-900 truncate">{{ $u->name ?? '—' }}</p>
                                    <p class="text-xs text-ink-400 truncate">{{ xaf($w->total_deposited) }} deposited</p>
                                </div>
                                <span class="text-sm font-bold text-ink-900 tabular-nums shrink-0">{{ xaf($w->balance) }}</span>
                            </a>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>

        @if($wallets->hasPages())
            <div>{{ $wallets->links() }}</div>
        @endif
    </div>
</x-admin-layout>
