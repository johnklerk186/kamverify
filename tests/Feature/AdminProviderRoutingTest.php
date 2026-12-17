<?php

namespace Tests\Feature;

use App\Models\Country;
use App\Models\Provider;
use App\Models\ProviderCountry;
use App\Models\ProviderService as ProviderServiceMapping;
use App\Models\Service;
use App\Models\Setting;
use App\Models\User;
use App\Services\ProviderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminProviderRoutingTest extends TestCase
{
    use RefreshDatabase;

    protected Provider $hero;
    protected Provider $tv;
    protected Service $service;
    protected Country $us;
    protected Country $de;

    protected function setUp(): void
    {
        parent::setUp();

        // Providers may already exist — the register_textverified
        // migration seeds rows when RefreshDatabase runs migrations.
        $this->hero = Provider::updateOrCreate(
            ['slug' => 'herosms'],
            ['name' => 'HeroSMS', 'is_active' => true]
        );
        $this->tv = Provider::updateOrCreate(
            ['slug' => 'textverified'],
            ['name' => 'TextVerified', 'is_active' => true]
        );

        $this->service = Service::create([
            'name' => 'WhatsApp', 'slug' => 'whatsapp',
            'is_active' => true, 'customer_enabled' => true,
        ]);
        $this->us = Country::create(['name' => 'United States', 'code' => 'US', 'dial_code' => '+1', 'is_active' => true]);
        $this->de = Country::create(['name' => 'Germany', 'code' => 'DE', 'dial_code' => '+49', 'is_active' => true]);

        // Both providers map the service; HeroSMS covers US+DE, TV covers US only
        foreach ([$this->hero, $this->tv] as $p) {
            ProviderServiceMapping::updateOrCreate(
                ['provider_id' => $p->id, 'service_id' => $this->service->id],
                ['provider_service_code' => 'wa', 'cost' => 0, 'is_active' => true]
            );
        }
        ProviderCountry::updateOrCreate(
            ['provider_id' => $this->hero->id, 'country_id' => $this->us->id],
            ['provider_country_code' => 'US', 'is_active' => true]
        );
        ProviderCountry::updateOrCreate(
            ['provider_id' => $this->hero->id, 'country_id' => $this->de->id],
            ['provider_country_code' => 'DE', 'is_active' => true]
        );
        ProviderCountry::updateOrCreate(
            ['provider_id' => $this->tv->id, 'country_id' => $this->us->id],
            ['provider_country_code' => 'US', 'is_active' => true]
        );

        // Mirror production: services route US → TextVerified under auto rules
        $this->service->update(['provider_mapping' => ['provider' => 'textverified', 'countries' => ['US']]]);
    }

    protected function router(): ProviderService
    {
        // Fresh instance per call — routingMode is memoized per instance.
        return app(ProviderService::class);
    }

    public function test_herosms_mode_routes_everything_to_herosms(): void
    {
        Setting::set('providers.routing_mode', 'herosms');

        $this->assertSame('herosms', $this->router()->providerFor($this->service, $this->us)->slug);
        $this->assertSame('herosms', $this->router()->providerFor($this->service, $this->de)->slug);
    }

    public function test_textverified_mode_prefers_tv_for_us_and_herosms_elsewhere(): void
    {
        Setting::set('providers.routing_mode', 'textverified');

        $this->assertSame('textverified', $this->router()->providerFor($this->service, $this->us)->slug);
        $this->assertSame('herosms', $this->router()->providerFor($this->service, $this->de)->slug);
    }

    public function test_auto_mode_uses_per_service_provider_mapping(): void
    {
        Setting::set('providers.routing_mode', 'auto');

        $this->assertSame('textverified', $this->router()->providerFor($this->service, $this->us)->slug);
        $this->assertSame('herosms', $this->router()->providerFor($this->service, $this->de)->slug);
    }

    public function test_inactive_preferred_provider_falls_through_to_next(): void
    {
        Setting::set('providers.routing_mode', 'textverified');
        $this->tv->update(['is_active' => false]);

        // TV deactivated → US falls back to HeroSMS (it maps US too)
        $this->assertSame('herosms', $this->router()->providerFor($this->service, $this->us)->slug);
    }

    public function test_admin_can_swap_routing_mode(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $response = $this->actingAs($admin, 'admin')
            ->from(route('admin.providers.index'))
            ->put(route('admin.providers.routing'), ['mode' => 'textverified']);

        $response->assertRedirect(route('admin.providers.index'));
        $this->assertSame('textverified', Setting::get('providers.routing_mode'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'provider.routing_mode']);
    }

    public function test_routing_mode_rejects_invalid_values(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin, 'admin')
            ->put(route('admin.providers.routing'), ['mode' => 'bogus'])
            ->assertSessionHasErrors('mode');

        // Migration seeds 'herosms' — invalid input must not change it
        $this->assertSame('herosms', Setting::get('providers.routing_mode'));
    }

    public function test_customer_cannot_change_routing_mode(): void
    {
        $customer = User::factory()->create(['role' => 'customer']);

        $this->actingAs($customer, 'web')
            ->put(route('admin.providers.routing'), ['mode' => 'textverified'])
            ->assertRedirect(route('admin.login'));

        // Migration seeds 'herosms' — a blocked request must not change it
        $this->assertSame('herosms', Setting::get('providers.routing_mode'));
    }
}
