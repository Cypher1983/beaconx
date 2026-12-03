<?php

namespace WatchTowerX\BeaconX\Metrics;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use WatchTowerX\BeaconX\Concerns\LogsThrottledWarnings;

/**
 * Request performance from the optional request_logs table.
 */
class PerformanceMetrics
{
    use LogsThrottledWarnings;

    public function collect(): array
    {
        return [
            'avg_response_time' => $this->getAvgResponseTime(),
        ];
    }

    private function getAvgResponseTime(): float
    {
        try {
            if (!Schema::hasTable('request_logs')) {
                return 0;
            }

            return round(DB::table('request_logs')
                ->where('created_at', '>=', now()->subHour())
                ->avg('response_time') ?? 0, 2);
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get average response time', $e);
            return 0;
        }
    }
}
