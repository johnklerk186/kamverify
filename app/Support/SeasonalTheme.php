<?php

namespace App\Support;

use App\Models\Setting;
use Carbon\Carbon;

/**
 * Seasonal theme switch — single source of truth for the Christmas
 * edition. Active automatically Dec 1–25, 2026 (Africa/Douala) and
 * switches itself off on Dec 26 with zero code changes or data
 * impact. An admin can force it via the `theme.christmas` setting:
 *   'on'  → always festive
 *   'off' → always normal
 *   unset → automatic date window
 */
class SeasonalTheme
{
    protected static ?bool $christmas = null;

    public static function christmas(): bool
    {
        return static::$christmas ??= static::resolve();
    }

    /** Reset the memoized value (tests, long-running workers). */
    public static function flush(): void
    {
        static::$christmas = null;
    }

    protected static function resolve(): bool
    {
        // The override lives in the DB, but this runs during app boot —
        // before migrations on fresh installs, and in console contexts
        // where the DB may be unavailable. Fall back to the date window.
        try {
            $override = Setting::get('theme.christmas');
            if ($override === 'on' || $override === true) {
                return true;
            }
            if ($override === 'off' || $override === false) {
                return false;
            }
        } catch (\Throwable $e) {
            // DB not ready — continue to the automatic date window.
        }

        $now   = now('Africa/Douala');
        $start = Carbon::create(2026, 12, 1, 0, 0, 0, 'Africa/Douala');
        $end   = Carbon::create(2026, 12, 25, 23, 59, 59, 'Africa/Douala');

        return $now->gte($start) && $now->lte($end);
    }
}
