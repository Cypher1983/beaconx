<?php

namespace WatchTowerX\BeaconX\Concerns;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

trait LogsThrottledWarnings
{
    /**
     * Log a warning at most once per throttle window for each distinct message,
     * so a metric that fails on every run does not flood the application log.
     * Logs unthrottled if the cache is unavailable.
     */
    protected function warn(string $message, \Throwable $e): void
    {
        $minutes = (int) config('beacon.log_throttle_minutes', 60);

        try {
            if ($minutes > 0 && !Cache::add('beaconx:warned:' . md5($message), true, now()->addMinutes($minutes))) {
                return;
            }
        } catch (\Throwable $cacheError) {
            // Cache unavailable: fall through and log without throttling
        }

        Log::warning($message, ['error' => $e->getMessage()]);
    }
}
