<?php

namespace Tests\Feature;

use App\Models\NjangiAllocation;
use App\Models\User;
use App\Services\AurisSavingsService;
use App\Services\NjangiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AurisSavingsTest extends TestCase
{
    use RefreshDatabase;

    protected function admin(): User
    {
        return User::factory()->create(['role' => 'admin', 'is_active' => true]);
    }

    public function test_last_sunday_and_thursday_release_calculation(): void
    {
        $njangi = app(NjangiService::class);

        // Dec 2026: last Sunday is Dec 27 → release Thu Dec 24
        $sunday = $njangi->lastSundayOfMonth(\Carbon\Carbon::create(2026, 12, 15));
        $this->assertEquals('2026-12-27', $sunday->toDateString());
        $this->assertEquals('Sunday', $sunday->format('l'));

        $release = $njangi->releaseDateFor('2026-12');
        $this->assertEquals('2026-12-24', $release->toDateString());
        $this->assertEquals('Thursday', $release->format('l'));

        // Feb 2027: last Sunday Feb 28 → release Thu Feb 25
        $this->assertEquals('2027-02-25', $njangi->releaseDateFor('2027-02')->toDateString());
    }

    public function test_auris_contribution_recording_and_progress(): void
    {
        $auris = app(AurisSavingsService::class);
        $admin = $this->admin();

        $this->assertEquals(4900000.0, AurisSavingsService::TARGET);
        $this->assertEquals(0.0, $auris->totalSaved());

        $auris->recordContribution(1225000, $admin->id, 'MM-REF-001');
        $auris->recordContribution(500000, $admin->id, 'MM-REF-002');

        $this->assertEquals(1725000.0, $auris->totalSaved());
        $this->assertEquals(3175000.0, $auris->remaining());
        $this->assertEquals(35.2, $auris->percent());
        $this->assertFalse($auris->isTargetReached());
        $this->assertDatabaseCount('auris_contributions', 2);
    }

    public function test_contribution_requires_positive_amount(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        app(AurisSavingsService::class)->recordContribution(-100, $this->admin()->id, 'X');
    }

    public function test_njangi_reservation_is_idempotent(): void
    {
        $njangi = app(NjangiService::class);

        $a = $njangi->ensureReserved('2026-12');
        $b = $njangi->ensureReserved('2026-12'); // duplicate call

        $this->assertSame($a->id, $b->id);
        $this->assertDatabaseCount('njangi_allocations', 1);
        $this->assertEquals(20000.0, (float) $a->amount);
        $this->assertEquals('reserved', $a->status);
    }

    public function test_release_flips_status_only_after_release_date(): void
    {
        $njangi = app(NjangiService::class);
        $a = $njangi->ensureReserved('2020-01'); // long past
        $a->forceFill(['release_date' => now()->subDay()])->save();

        $this->assertEquals(1, $njangi->releaseDue());
        $this->assertEquals('available', $a->fresh()->status);
        $this->assertNotNull($a->fresh()->released_at);
        // Second run — nothing left to release
        $this->assertEquals(0, $njangi->releaseDue());
    }

    public function test_customer_cannot_access_auris_dashboard(): void
    {
        $customer = User::factory()->create(['role' => 'customer']);
        $this->actingAs($customer, 'web')
            ->get(route('admin.auris.index'))
            ->assertRedirect(route('admin.login'));
    }

    public function test_guest_redirected_from_auris(): void
    {
        $this->get(route('admin.auris.index'))->assertRedirect(route('admin.login'));
    }

    public function test_contribution_requires_external_reference(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin, 'admin')
            ->post(route('admin.auris.contributions.store'), [
                'amount' => 100000, 'reference' => '',
            ])->assertSessionHasErrors('reference');

        $this->assertDatabaseCount('auris_contributions', 0);
    }

    public function test_admin_can_record_contribution_via_http(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin, 'admin')
            ->post(route('admin.auris.contributions.store'), [
                'amount' => 250000, 'reference' => 'MM-99887',
            ])->assertRedirect();

        $this->assertDatabaseHas('auris_contributions', ['amount' => 250000, 'reference' => 'MM-99887']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'auris.contribution']);
    }

    public function test_reserved_allocation_cannot_be_withdrawn(): void
    {
        $njangi = app(NjangiService::class);
        $a = $njangi->ensureReserved(now()->format('Y-m'));
        $this->assertFalse($a->isWithdrawable());

        $admin = $this->admin();
        $this->actingAs($admin, 'admin')
            ->post(route('admin.auris.njangi.withdraw', $a), ['confirm' => 'WITHDRAW'])
            ->assertSessionHas('error');
    }

    public function test_dashboard_renders_for_admin(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin, 'admin')
            ->get(route('admin.auris.index'))
            ->assertOk()
            ->assertSee('AURIS SAVINGS MANAGEMENT')
            ->assertSee('4,900,000')
            ->assertSee('Njangi');
    }
}
