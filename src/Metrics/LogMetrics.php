<?php

namespace WatchTowerX\BeaconX\Metrics;

use WatchTowerX\BeaconX\Concerns\LogsThrottledWarnings;

/**
 * Size in bytes of each log file in storage/logs.
 */
class LogMetrics
{
    use LogsThrottledWarnings;

    public function collect(): array
    {
        try {
            $logPath = storage_path('logs');
            if (!is_dir($logPath)) return [];

            $logs = glob($logPath . '/*.log');
            $sizes = [];

            foreach ($logs as $log) {
                $sizes[basename($log)] = filesize($log);
            }

            return $sizes;
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get log sizes', $e);
            return [];
        }
    }
}
