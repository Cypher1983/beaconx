<?php

namespace WatchTowerX\BeaconX\Metrics;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use WatchTowerX\BeaconX\Concerns\LogsThrottledWarnings;

/**
 * Queue workload from the application's jobs and failed_jobs tables.
 */
class WorkloadMetrics
{
    use LogsThrottledWarnings;

    public function collect(): array
    {
        try {
            // jobs.created_at is an unsigned integer (Unix timestamp), so compare
            // against a timestamp rather than using whereDate(), which casts the
            // column to a date and fails on PostgreSQL and SQL Server.
            return [
                // The job counts below only reflect the database queue driver
                'queue_driver' => config('queue.default'),
                'failed_jobs' => Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : 0,
                'pending_jobs' => Schema::hasTable('jobs') ? DB::table('jobs')->count() : 0,
                'processed_today' => Schema::hasTable('jobs') ? DB::table('jobs')->where('created_at', '>=', today()->getTimestamp())->count() : 0,
            ];
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get workload stats', $e);
            return ['queue_driver' => config('queue.default'), 'failed_jobs' => 0, 'pending_jobs' => 0, 'processed_today' => 0];
        }
    }
}
