<?php

namespace App\Services;

use App\Models\Country;
use App\Models\Provider;
use App\Models\Service;
use App\Services\Providers\HeroSmsProvider;
use App\Services\Providers\ProviderInterface;
use App\Services\Providers\TextVerifiedProvider;

class ProviderService
{
    protected array $providers = [];
    protected ?string $routingMode = null;

    public const ROUTING_MODES = ['auto', 'herosms', 'textverified'];

    public function __construct()
    {
        $this->registerProvider('hero_sms', new HeroSmsProvider());
        $this->registerProvider('herosms', $this->providers['hero_sms']);
        $this->registerProvider('textverified', new TextVerifiedProvider());
    }

    public function registerProvider(string $name, ProviderInterface $provider): void
    {
        $this->providers[$name] = $provider;
    }

    public function getProvider(string $name): ?ProviderInterface
    {
        return $this->providers[$name] ?? null;
    }

    public function getDefaultProvider(): ProviderInterface
    {
        return $this->getProvider('hero_sms') ?? throw new \Exception('No default provider configured');
    }

    public function getProviderForModel(Provider $providerModel): ProviderInterface
    {
        return $this->getProvider($providerModel->slug) ?? $this->getDefaultProvider();
    }

    /**
     * Global provider routing preference, set by admins from
     * /admin/providers — the "swap" control for provider outages.
     *
     *   auto         — per-service services.provider_mapping rules
     *                  (the historical behaviour: US → TextVerified,
     *                  everything else → HeroSMS)
     *   herosms      — HeroSMS preferred for every service+country it
     *                  can serve; TextVerified only where HeroSMS
     *                  cannot (e.g. if a mapping is missing)
     *   textverified — TextVerified preferred (US-only by protocol);
     *                  HeroSMS still serves every non-US country
     *
     * Memoized per instance — providerFor() is called once per country
     * while building storefront lists.
     */
    public function routingMode(): string
    {
        if ($this->routingMode === null) {
            $mode = \App\Models\Setting::get('providers.routing_mode', 'auto');
            $this->routingMode = in_array($mode, self::ROUTING_MODES, true) ? $mode : 'auto';
        }

        return $this->routingMode;
    }

    /**
     * Can this provider row actually fulfil service+country right now?
     * Requires an active provider row, an active service mapping, and —
     * when a country is given — an active country mapping.
     */
    protected function canServe(Provider $provider, Service $service, ?Country $country = null): bool
    {
        if (!$provider->is_active) {
            return false;
        }

        $hasService = $provider->providerServices()
            ->where('service_id', $service->id)
            ->where('is_active', true)
            ->exists();

        if (!$hasService) {
            return false;
        }

        if (!$country) {
            return true;
        }

        return $provider->providerCountries()
            ->where('country_id', $country->id)
            ->where('is_active', true)
            ->exists();
    }

    /**
     * Which provider model fulfils a service (+country)?
     *
     * Resolution order:
     *  0. Global routing mode (admin "swap" control) — when set to
     *     herosms/textverified, providers are tried in preference order
     *     and the first one that can actually serve wins.
     *  1. Explicit routing override — services.provider_mapping.provider,
     *     optionally restricted to provider_mapping.countries (country
     *     codes). Facebook uses {provider: textverified, countries: [US]}:
     *     US → TextVerified, every other country falls through to the
     *     HeroSMS mappings. Returned even when the provider row is
     *     inactive so callers fail closed instead of silently routing a
     *     TextVerified country to HeroSMS.
     *  2. Active provider_services (+ provider_countries) mappings.
     *  3. First active provider — the historical default: before routing
     *     existed, every purchase went to the single active provider.
     *     Unmapped services keep working exactly as they did.
     */
    public function providerFor(Service $service, ?Country $country = null): ?Provider
    {
        $mode = $this->routingMode();

        if ($mode !== 'auto') {
            $slugs = $mode === 'textverified'
                ? ['textverified', 'herosms', 'hero_sms']
                : ['herosms', 'hero_sms', 'textverified'];

            foreach ($slugs as $slug) {
                $provider = Provider::where('slug', $slug)->where('is_active', true)->first();
                if ($provider && $this->canServe($provider, $service, $country)) {
                    return $provider;
                }
            }

            return null;
        }

        $mapping = $service->provider_mapping ?? [];
        $slug = $mapping['provider'] ?? null;
        if ($slug) {
            $onlyCountries = array_map('strtoupper', (array) ($mapping['countries'] ?? []));
            if (!$onlyCountries
                || ($country && in_array(strtoupper((string) $country->code), $onlyCountries, true))) {
                return Provider::where('slug', $slug)->first();
            }
        }

        $query = Provider::where('is_active', true)
            ->whereHas('providerServices', fn ($q) => $q
                ->where('service_id', $service->id)
                ->where('is_active', true));

        if ($country) {
            $query->whereHas('providerCountries', fn ($q) => $q
                ->where('country_id', $country->id)
                ->where('is_active', true));
        }

        return $query->orderBy('id')->first()
            ?? Provider::where('is_active', true)->whereIn('slug', ['herosms', 'hero_sms'])->first()
            ?? Provider::where('is_active', true)->orderBy('id')->first();
    }

    public function getActiveProviders(): array
    {
        return array_filter($this->providers, fn($provider) => $provider->isActive());
    }

    public function getAllProviders(): array
    {
        return $this->providers;
    }
}
