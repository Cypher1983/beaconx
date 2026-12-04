<?php

namespace WatchTowerX\BeaconX\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Writes to the application log at most once per beacon.log_throttle_minutes
 * for each distinct message, so a failure that repeats on every run does not
 * flood the log. Keep the message fixed and put details in the context: the
 * message is what is throttled.
 */
class ThrottledLog
{
    /**
     * @param  'warning'|'error'  $level
     */
    public static function log(string $level, string $message, array $context = []): void
    {
        $minutes = (int) config('beacon.log_throttle_minutes', 60);

        try {
            if ($minutes > 0 && !Cache::add('beaconx:warned:' . md5($message), true, now()->addMinutes($minutes))) {
                return;
            }
        } catch (\Throwable $cacheError) {
            // Cache unavailable: fall through and log without throttling
        }

        Log::{$level}($message, $context);
    }
}
