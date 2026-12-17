<x-admin-layout>
    <x-slot name="title">Providers</x-slot>
    <x-slot name="header">Number providers</x-slot>

    <div class="space-y-5">
        <div class="rounded-xl bg-sky-50 border border-sky-200/70 px-4 py-3 flex items-start gap-3">
            <i class="fas fa-circle-info text-sky-600 mt-0.5"></i>
            <p class="text-sm text-sky-800">
                Providers supply the virtual numbers. Until live API credentials are configured, each provider runs in
                <strong>sandbox mode</strong> and returns simulated data. API keys are stored encrypted-at-rest and never displayed.
            </p>
        </div>

        {{-- Provider swap — global routing preference --}}
        @php $routingMode = app(\App\Services\ProviderService::class)->routingMode(); @endphp
        <div class="kv-card p-5 sm:p-6">
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div>
                    <h2 class="font-bold text-ink-900 flex items-center gap-2">
                        <i class="fas fa-arrow-right-arrow-left text-brand-600"></i> Provider routing
                    </h2>
                    <p class="mt-1 text-sm text-ink-500 max-w-2xl">
                        Choose which provider new orders prefer — use this to swap instantly during an outage,
                        no code changes needed. Existing orders always stay with the provider that issued them.
                    </p>
                </div>
                <span class="kv-badge {{ $routingMode === 'auto' ? 'bg-ink-100 text-ink-700' : 'bg-brand-100 text-brand-700' }}">
                    {{ ['auto' => 'Auto rules', 'herosms' => 'HeroSMS', 'textverified' => 'TextVerified'][$routingMode] }}
                </span>
            </div>

            <form method="POST" action="{{ route('admin.providers.routing') }}" class="mt-5">
                @csrf @method('PUT')
                <div class="grid sm:grid-cols-3 gap-3">
                    <label class="cursor-pointer">
                        <input type="radio" name="mode" value="herosms" class="peer sr-only" @checked($routingMode === 'herosms')>
                        <div class="h-full rounded-xl border-2 border-ink-200 px-4 py-3.5 peer-checked:border-brand-500 peer-checked:bg-brand-50/50 transition">
                            <p class="text-sm font-bold text-ink-900">HeroSMS — all countries</p>
                            <p class="mt-1 text-xs text-ink-500 leading-relaxed">HeroSMS serves every mapped country and service. TextVerified only fills gaps HeroSMS can't cover.</p>
                        </div>
                    </label>
                    <label class="cursor-pointer">
                        <input type="radio" name="mode" value="textverified" class="peer sr-only" @checked($routingMode === 'textverified')>
                        <div class="h-full rounded-xl border-2 border-ink-200 px-4 py-3.5 peer-checked:border-brand-500 peer-checked:bg-brand-50/50 transition">
                            <p class="text-sm font-bold text-ink-900">TextVerified — US only</p>
                            <p class="mt-1 text-xs text-ink-500 leading-relaxed">US orders go to TextVerified; every other country still uses HeroSMS while it's active.</p>
                        </div>
                    </label>
                    <label class="cursor-pointer">
                        <input type="radio" name="mode" value="auto" class="peer sr-only" @checked($routingMode === 'auto')>
                        <div class="h-full rounded-xl border-2 border-ink-200 px-4 py-3.5 peer-checked:border-brand-500 peer-checked:bg-brand-50/50 transition">
                            <p class="text-sm font-bold text-ink-900">Automatic rules</p>
                            <p class="mt-1 text-xs text-ink-500 leading-relaxed">Per-service routing rules (e.g. US → TextVerified where configured, rest → HeroSMS).</p>
                        </div>
                    </label>
                </div>
                <div class="mt-4 flex items-center gap-3">
                    <button type="submit" class="kv-btn-primary !py-2 text-xs"><i class="fas fa-check"></i> Apply routing</button>
                    <p class="text-xs text-ink-400">Changes take effect immediately for new quotes and purchases.</p>
                </div>
            </form>
        </div>

        <div class="grid md:grid-cols-2 gap-4">
            @foreach($providers as $provider)
                <div class="kv-card p-6">
                    <div class="flex items-start justify-between gap-4">
                        <div class="flex items-center gap-3.5">
                            <div class="w-11 h-11 rounded-xl bg-ink-900 text-white grid place-items-center">
                                <i class="fas fa-server"></i>
                            </div>
                            <div>
                                <h2 class="font-bold text-ink-900">{{ $provider->name }}</h2>
                                <p class="text-xs text-ink-400 font-mono">{{ $provider->slug }}</p>
                            </div>
                        </div>
                        <div class="flex items-center gap-2">
                            @if($provider->live_status['configured'] ?? false)
                                <span class="kv-badge bg-emerald-100 text-emerald-700"><i class="fas fa-circle-check"></i> Live</span>
                            @else
                                <span class="kv-badge bg-amber-100 text-amber-700"><i class="fas fa-flask"></i> Sandbox</span>
                            @endif
                            <x-status-badge :status="$provider->is_active ? 'active' : 'inactive'" />
                        </div>
                    </div>

                    <dl class="mt-5 grid grid-cols-2 sm:grid-cols-4 gap-3 text-center">
                        <div class="rounded-xl bg-ink-50 px-3 py-3">
                            <dt class="text-[11px] font-medium text-ink-500 uppercase">Balance</dt>
                            <dd class="mt-1 text-sm font-bold text-ink-900">
                                {{ isset($provider->live_status['balance']) ? number_format((float) $provider->live_status['balance'], 2) . ' USD' : '—' }}
                            </dd>
                        </div>
                        <div class="rounded-xl bg-ink-50 px-3 py-3">
                            <dt class="text-[11px] font-medium text-ink-500 uppercase">Orders</dt>
                            <dd class="mt-1 text-sm font-bold text-ink-900">{{ number_format($provider->orders_count) }}</dd>
                        </div>
                        <div class="rounded-xl bg-ink-50 px-3 py-3">
                            <dt class="text-[11px] font-medium text-ink-500 uppercase">Services</dt>
                            <dd class="mt-1 text-sm font-bold text-ink-900">{{ $provider->provider_services_count }}</dd>
                        </div>
                        <div class="rounded-xl bg-ink-50 px-3 py-3">
                            <dt class="text-[11px] font-medium text-ink-500 uppercase">Countries</dt>
                            <dd class="mt-1 text-sm font-bold text-ink-900">{{ $provider->provider_countries_count }}</dd>
                        </div>
                    </dl>

                    @php $cfg = $provider->config ?? []; @endphp
                    <dl class="mt-3 grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div class="rounded-xl bg-ink-50 px-3 py-2.5">
                            <dt class="text-[11px] font-medium text-ink-500 uppercase">Last request</dt>
                            <dd class="mt-0.5 text-xs font-semibold text-ink-800">
                                {{ !empty($cfg['last_request_at']) ? \Carbon\Carbon::parse($cfg['last_request_at'])->diffForHumans().' ('.($cfg['last_operation'] ?? 'api').')' : 'Never' }}
                            </dd>
                        </div>
                        <div class="rounded-xl bg-ink-50 px-3 py-2.5">
                            <dt class="text-[11px] font-medium text-ink-500 uppercase">Last error</dt>
                            <dd class="mt-0.5 text-xs font-semibold {{ !empty($cfg['last_error']) ? 'text-red-600' : 'text-ink-800' }}">
                                {{ !empty($cfg['last_error']) ? $cfg['last_error'].' · '.\Carbon\Carbon::parse($cfg['last_error_at'] ?? $cfg['last_request_at'])->diffForHumans() : 'None recorded' }}
                            </dd>
                        </div>
                    </dl>

                    <div class="mt-5 flex gap-2">
                        <a href="{{ route('admin.providers.edit', $provider) }}" class="kv-btn-secondary flex-1 !py-2 text-xs">
                            <i class="fas fa-gear"></i> Configure
                        </a>
                        <form method="POST" action="{{ route('admin.providers.toggle', $provider) }}" class="flex-1">
                            @csrf @method('PUT')
                            <button type="submit" class="w-full {{ $provider->is_active ? 'kv-btn-ghost !text-red-600 hover:!bg-red-50' : 'kv-btn-primary' }} !py-2 text-xs">
                                <i class="fas {{ $provider->is_active ? 'fa-ban' : 'fa-check' }}"></i>
                                {{ $provider->is_active ? 'Deactivate' : 'Activate' }}
                            </button>
                        </form>
                    </div>
                </div>
            @endforeach
        </div>
    </div>
</x-admin-layout>
