<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Support\SeasonalTheme;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\SeedsMarketplace;
use Tests\TestCase;

/**
 * Christmas edition: automatic Dec 1–25 window (Africa/Douala),
 * admin override via theme.christmas setting, and the shared flag
 * reaching every layout — public, guest, customer and admin.
 */
class ChristmasThemeTest extends TestCase
{
    use RefreshDatabase, SeedsMarketplace;

    protected function setUp(): void
    {
        parent::setUp();
        // Pin "now" inside the Christmas window so render tests are
        // deterministic regardless of when the suite actually runs.
        Carbon::setTestNow(Carbon::parse('2026-12-17 12:00:00', 'Africa/Douala'));
        SeasonalTheme::flush();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        SeasonalTheme::flush();
        parent::tearDown();
    }

    public function test_active_during_christmas_window(): void
    {
        foreach (['2026-12-01 00:00:00', '2026-12-17 12:00:00', '2026-12-25 23:59:59'] as $dt) {
            Carbon::setTestNow(Carbon::parse($dt, 'Africa/Douala'));
            SeasonalTheme::flush();
            $this->assertTrue(SeasonalTheme::christmas(), "should be active at {$dt}");
        }
    }

    public function test_inactive_outside_window(): void
    {
        foreach (['2026-11-30 23:59:59', '2026-12-26 00:00:01', '2027-01-05 12:00:00'] as $dt) {
            Carbon::setTestNow(Carbon::parse($dt, 'Africa/Douala'));
            SeasonalTheme::flush();
            $this->assertFalse(SeasonalTheme::christmas(), "should be inactive at {$dt}");
        }
    }

    public function test_admin_override_forces_theme_on_or_off(): void
    {
        // Dec 26 — outside the window, but 'on' forces it.
        Carbon::setTestNow(Carbon::parse('2026-12-26 12:00:00', 'Africa/Douala'));
        SeasonalTheme::flush();
        Setting::set('theme.christmas', 'on');
        SeasonalTheme::flush();
        $this->assertTrue(SeasonalTheme::christmas());

        // Inside the window, but 'off' forces normal theme.
        Carbon::setTestNow(Carbon::parse('2026-12-17 12:00:00', 'Africa/Douala'));
        SeasonalTheme::flush();
        Setting::set('theme.christmas', 'off');
        SeasonalTheme::flush();
        $this->assertFalse(SeasonalTheme::christmas());
    }

    public function test_public_pages_render_christmas_theme(): void
    {
        $response = $this->get('/');
        $response->assertOk();
        $response->assertSee('css/christmas.css', false);
        $response->assertSee('kv-christmas-snow', false);
        $response->assertSee('kv-christmas', false);
    }

    public function test_auth_pages_render_christmas_theme(): void
    {
        $this->get('/login')->assertSee('kv-christmas-snow', false);
        $this->get('/register')->assertSee('kv-christmas-snow', false);
        $this->get('/forgot-password')->assertSee('kv-christmas-snow', false);
    }

    public function test_customer_and_admin_dashboards_render_christmas_theme(): void
    {
        $customer = $this->customer();
        $admin = $this->admin();

        $this->actingAs($customer)->get('/dashboard')
            ->assertSee('kv-christmas-snow', false);
        $this->actingAs($admin, 'admin')->get('/admin/dashboard')
            ->assertSee('kv-christmas-snow', false);
    }

    public function test_admin_login_uses_dark_christmas_variant(): void
    {
        $this->get('/admin/login')
            ->assertSee('kv-christmas kv-christmas-dark', false)
            ->assertSee('kv-christmas-snow', false);
    }

    public function test_theme_off_setting_removes_all_christmas_markup(): void
    {
        Setting::set('theme.christmas', 'off');
        SeasonalTheme::flush();

        $this->get('/')->assertDontSee('kv-christmas-snow', false)
            ->assertDontSee('css/christmas.css', false);
        $this->get('/login')->assertDontSee('kv-christmas-snow', false);
    }
}
