<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\SeedsMarketplace;
use Tests\TestCase;

/**
 * Admin password assistance: resend reset link and set a temporary
 * password — audited, admin-targets blocked, customers locked out.
 */
class AdminUserPasswordAssistTest extends TestCase
{
    use RefreshDatabase, SeedsMarketplace;

    public function test_admin_can_resend_reset_link(): void
    {
        Notification::fake();
        $admin = $this->admin();
        $customer = $this->customer();

        $response = $this->actingAs($admin, 'admin')
            ->post(route('admin.users.send-reset-link', $customer));

        $response->assertSessionHas('success');
        $this->assertDatabaseHas('password_reset_tokens', ['email' => $customer->email]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'user.password.reset_link_sent',
            'user_id' => $admin->id,
        ]);
    }

    public function test_admin_can_set_temporary_password(): void
    {
        Notification::fake();
        $admin = $this->admin();
        $customer = $this->customer();
        $oldHash = $customer->password;

        $response = $this->actingAs($admin, 'admin')
            ->post(route('admin.users.set-password', $customer), [
                'password' => 'TempPass123!',
                'password_confirmation' => 'TempPass123!',
            ]);

        $response->assertSessionHas('success');
        $customer->refresh();
        $this->assertNotSame($oldHash, $customer->password);
        $this->assertTrue(Hash::check('TempPass123!', $customer->password));
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'user.password.admin_set',
            'user_id' => $admin->id,
        ]);
    }

    public function test_set_password_requires_confirmation_and_strength(): void
    {
        $admin = $this->admin();
        $customer = $this->customer();

        $this->actingAs($admin, 'admin')
            ->post(route('admin.users.set-password', $customer), [
                'password' => 'short',
                'password_confirmation' => 'different',
            ])
            ->assertSessionHasErrors('password');

        $this->assertTrue(Hash::check('password', $customer->fresh()->password));
    }

    public function test_cannot_target_another_admin(): void
    {
        $admin = $this->admin();
        $otherAdmin = $this->admin();

        $this->actingAs($admin, 'admin')
            ->post(route('admin.users.send-reset-link', $otherAdmin))
            ->assertSessionHas('error');
        $this->actingAs($admin, 'admin')
            ->post(route('admin.users.set-password', $otherAdmin), [
                'password' => 'TempPass123!',
                'password_confirmation' => 'TempPass123!',
            ])
            ->assertSessionHas('error');

        $this->assertFalse(DB::table('password_reset_tokens')->where('email', $otherAdmin->email)->exists());
    }

    public function test_customer_cannot_use_password_assist(): void
    {
        $customer = $this->customer();
        $other = $this->customer();

        // Admin middleware redirects/blocks before the controller runs.
        $r1 = $this->actingAs($customer)
            ->post(route('admin.users.send-reset-link', $other));
        $this->assertNotSame(200, $r1->status());
        $r2 = $this->actingAs($customer)
            ->post(route('admin.users.set-password', $other), [
                'password' => 'TempPass123!',
                'password_confirmation' => 'TempPass123!',
            ]);
        $this->assertNotSame(200, $r2->status());
        $this->assertTrue(Hash::check('password', $other->fresh()->password));
    }
}
