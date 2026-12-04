<?php

namespace WatchTowerX\BeaconX\Concerns;

use WatchTowerX\BeaconX\Support\ThrottledLog;

trait LogsThrottledWarnings
{
    /**
     * Log a warning at most once per throttle window for each distinct message,
     * so a metric that fails on every run does not flood the application log.
     * Logs unthrottled if the cache is unavailable.
     */
    protected function warn(string $message, \Throwable $e): void
    {
        ThrottledLog::log('warning', $message, ['error' => $e->getMessage()]);
    }
}
