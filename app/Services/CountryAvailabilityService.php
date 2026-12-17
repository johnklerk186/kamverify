<?php

namespace App\Services;

use App\Models\Country;
use App\Models\Provider;
use App\Models\ProviderCountry;
use App\Models\Service;
use App\Models\ServiceCountry;
use Illuminate\Support\Facades\Cache;

/**
 * Builds the per-service country list for the buy flow.
 *
 * A country appears for a service only when every layer agrees:
 *   - the service is storefront-enabled
 *   - the country is active and has an active provider mapping
 *   - the provider currently reports allocatable stock (when it can
 *     answer — on provider failure we fall back to mappings and let
 *     the live quote gate each purchase, so a flaky ranking call can
 *     never take the whole catalogue offline)
 *   - the admin has not disabled that service+country pair
 *
 * Popular chips are admin-configured per service; when none are set,
 * the highest-stock countries are promoted automatically.
 */
class CountryAvailabilityService
{
    public const CACHE_FRESH = 600;  // 10 min fresh — catalog:warm keeps it there
    public const CACHE_STALE = 7200; // up to 2 h stale-while-revalidate

    public function __construct(protected ProviderService $providerService) {}

    public function cacheKey(Service $service): string
    {
        return "service_countries_v3:{$service->id}";
    }

    public function forget(Service $service): void
    {
        Cache::forget($this->cacheKey($service));
    }

    /**
     * Bust every cached storefront list — call after any change that
     * can alter which countries appear (country edits/deactivation,
     * provider or mapping toggles).
     */
    public function forgetAll(): void
    {
        Service::where('customer_enabled', true)->each(fn ($s) => $this->forget($s));
        Cache::forget('catalog:active_countries');
    }

    /**
     * Alphabetically-sorted active countries for filter dropdowns and
     * the buy flow — cached 1h, busted by forgetAll() whenever an
     * admin changes a country. Names/flags are stable catalog data.
     */
    public function activeCountries()
    {
        return Cache::remember('catalog:active_countries', 3600,
            fn () => Country::active()->orderBy('name')->get());
    }

    /**
     * Customer-facing list. Stale-while-revalidate: a response inside
     * the stale window is served instantly while the expensive rebuild
     * (a live provider call, up to ~30s worst case) refreshes in a
     * deferred callback after the response — customers never wait on
     * the provider. The purchase-time quote still re-verifies
     * availability live, so a stale entry can only ever produce a
     * "not available" quote, never a failed charge.
     */
    public function forService(Service $service): array
    {
        return Cache::flexible($this->cacheKey($service),
            [self::CACHE_FRESH, self::CACHE_STALE],
            fn () => $this->build($service));
    }

    /**
     * Admin view — uncached, includes service-disabled countries so
     * they can be re-enabled, and reports stock where the provider
     * answered.
     */
    public function forServiceAdmin(Service $service): array
    {
        return $this->build($service, true);
    }

    protected function build(Service $service, bool $includeDisabled = false): array
    {
        if (!$service->is_active || !$service->customer_enabled || $service->temporarily_unavailable) {
            return ['count' => 0, 'popular' => [], 'countries' => []];
        }

        // Every provider that serves this service — routing can differ
        // per country (facebook: US → TextVerified, elsewhere → HeroSMS),
        // so providers are iterated and each country is kept only on the
        // provider the router actually resolves for it.
        $serviceMaps = \App\Models\ProviderService::where('service_id', $service->id)
            ->where('is_active', true)
            ->with('provider')
            ->get()
            ->filter(fn ($sm) => $sm->provider && $sm->provider->is_active)
            ->sortBy('provider_id');

        if ($serviceMaps->isEmpty()) {
            return ['count' => 0, 'popular' => [], 'countries' => []];
        }

        $overrides = ServiceCountry::where('service_id', $service->id)->get()
            ->keyBy('country_id');

        $countsCache = [];
        $countries = [];
        foreach ($serviceMaps as $serviceMap) {
            $provider = $serviceMap->provider;

            // Live allocatable stock keyed by provider country ID — or
            // null when the provider couldn't answer (mappings fallback).
            if (!array_key_exists($provider->id, $countsCache)) {
                try {
                    $countsCache[$provider->id] = $this->providerService
                        ->getProviderForModel($provider)
                        ->availableCountryCounts($service->slug);
                } catch (\Throwable $e) {
                    $countsCache[$provider->id] = null;
                }
            }
            $counts = $countsCache[$provider->id];

            $mappings = ProviderCountry::where('provider_id', $provider->id)
                ->where('is_active', true)
                ->with('country')
                ->get()
                ->filter(fn ($m) => $m->country && $m->country->is_active);

            foreach ($mappings as $mapping) {
                $country = $mapping->country;
                if (isset($countries[$country->id])) {
                    continue; // already listed through its routed provider
                }

                // Keep the country only where the router sends it —
                // e.g. US stays on TextVerified even though HeroSMS also
                // maps facebook+US.
                $routed = $this->providerService->providerFor($service, $country);
                if (!$routed || $routed->id !== $provider->id) {
                    continue;
                }

                $override = $overrides->get($country->id);
                $enabled = !($override && $override->is_enabled === false);

                if (!$includeDisabled && !$enabled) {
                    continue;
                }

                $stock = $counts === null
                    ? null // provider silent → mapping-only availability
                    : ($counts[$mapping->provider_country_code]
                        ?? $counts[(int) $mapping->provider_country_code]
                        ?? 0);

                if ($stock !== null && $stock <= 0) {
                    continue; // provider says no allocatable numbers
                }

                $countries[$country->id] = [
                    'id'        => $country->id,
                    'name'      => $country->name,
                    'code'      => $country->code,
                    'dial_code' => $country->dial_code,
                    'flag'      => countryFlag($country->code),
                    'stock'     => $stock,
                    'popular'   => (bool) ($override?->is_popular) || (bool) $country->is_popular,
                    'enabled'   => $enabled,
                ];
            }
        }
        $countries = array_values($countries);

        // Popular countries first, then the rest — alphabetical
        // within each group, deterministic.
        usort($countries, fn ($a, $b) =>
            ($b['popular'] <=> $a['popular']) ?: strcmp($a['name'], $b['name']));

        // Popular chips: per-service pins first (in admin's order),
        // then globally-popular countries (alphabetical). When nothing
        // is configured, auto-promote the highest-stock countries.
        $popularIds = ServiceCountry::where('service_id', $service->id)
            ->where('is_popular', true)
            ->orderBy('popular_sort')
            ->pluck('country_id')
            ->filter(fn ($id) => collect($countries)->contains('id', $id))
            ->values()
            ->all();

        $globalPopular = collect($countries)
            ->filter(fn ($c) => $c['popular'] && !in_array($c['id'], $popularIds, true))
            ->sortBy('name')
            ->pluck('id')
            ->all();
        $popularIds = array_merge($popularIds, $globalPopular);

        if (empty($popularIds)) {
            $popularIds = collect($countries)
                ->sortByDesc(fn ($c) => $c['stock'] ?? 0)
                ->take(6)
                ->pluck('id')
                ->all();

            // Auto-promoted entries carry the badge/ordering too so
            // chips, badges and list order stay consistent.
            $countries = array_map(function ($c) use ($popularIds) {
                $c['popular'] = $c['popular'] || in_array($c['id'], $popularIds, true);
                return $c;
            }, $countries);
            usort($countries, fn ($a, $b) =>
                ($b['popular'] <=> $a['popular']) ?: strcmp($a['name'], $b['name']));
        }

        return [
            'count'     => count($countries),
            'popular'   => $popularIds,
            'countries' => $countries,
        ];
    }
}
