<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Set the global provider routing preference to HeroSMS.
 *
 * Context: services.provider_mapping currently routes every US order to
 * TextVerified, but TextVerified credentials are not configured in this
 * environment — US purchases fail at the quote stage while HeroSMS
 * (live, production mode) could serve them. HeroSMS is healthy again,
 * so it becomes the preferred provider for every service+country it can
 * serve; TextVerified remains available as the admin-selectable swap
 * target (US-only) from /admin/providers → Provider routing.
 *
 * Idempotent — insertOrIgnore means a re-run (or a value an admin
 * already chose) is never overwritten.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('settings')->insertOrIgnore([
            'key' => 'providers.routing_mode',
            'value' => 'herosms',
            'type' => 'string',
            'group' => 'providers',
            'description' => 'Global SMS provider routing preference (auto|herosms|textverified)',
            'is_public' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('settings')->where('key', 'providers.routing_mode')->delete();
    }
};
