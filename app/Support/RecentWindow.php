<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * Step 9.1d. What "new" means on the dashboard and in the sidebar: it appeared in the last `dashboard.recent_hours` hours
 * (default 48). Nothing is stored ("last seen" would need a migration), so the dashboard feed, the "+N new" pills and the
 * sidebar badges all read the same window and cannot disagree.
 */
final class RecentWindow
{
    public static function hours(): int
    {
        return max(1, (int) config('dashboard.recent_hours', 48));
    }

    /** The start of the window, already in the app timezone so it compares with the stored timestamps. */
    public static function since(): Carbon
    {
        return Carbon::now()->subHours(self::hours())->setTimezone((string) config('app.timezone'));
    }
}