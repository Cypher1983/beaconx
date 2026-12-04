<?php

namespace WatchTowerX\BeaconX\Metrics;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use WatchTowerX\BeaconX\Concerns\LogsThrottledWarnings;

/**
 * Queue workload from the application's jobs and failed_jobs tables, in the
 * tables and on the connections Laravel's queue is configured to use.
 */
class WorkloadMetrics
{
    use LogsThrottledWarnings;

    public function collect(): array
    {
        try {
            [$jobs, $jobsTable] = $this->jobsTable();
            [$failed, $failedTable] = $this->failedJobsTable();
            $hasJobs = $jobs->getSchemaBuilder()->hasTable($jobsTable);

            // jobs.created_at is an unsigned integer (Unix timestamp), so compare
            // against a timestamp rather than using whereDate(), which casts the
            // column to a date and fails on PostgreSQL and SQL Server.
            return [
                // The job counts below only reflect the database queue driver
                'queue_driver' => config('queue.default'),
                'failed_jobs' => $failed->getSchemaBuilder()->hasTable($failedTable) ? $failed->table($failedTable)->count() : 0,
                'pending_jobs' => $hasJobs ? $jobs->table($jobsTable)->count() : 0,
                'processed_today' => $hasJobs ? $jobs->table($jobsTable)->where('created_at', '>=', today()->getTimestamp())->count() : 0,
            ];
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get workload stats', $e);
            return ['queue_driver' => config('queue.default'), 'failed_jobs' => 0, 'pending_jobs' => 0, 'processed_today' => 0];
        }
    }

    /**
     * The jobs table of the default queue connection if it uses the database
     * driver, otherwise of the connection named "database"
     * (queue.connections.*.table and .connection, DB_QUEUE_TABLE and
     * DB_QUEUE_CONNECTION in Laravel's skeleton).
     *
     * @return array{0: ConnectionInterface, 1: string}
     */
    private function jobsTable(): array
    {
        $queue = config('queue.connections.' . config('queue.default'));
        if (($queue['driver'] ?? null) !== 'database') {
            $queue = config('queue.connections.database');
        }

        return [DB::connection($queue['connection'] ?? null), ($queue['table'] ?? null) ?: 'jobs'];
    }

    /**
     * The failed jobs table (queue.failed.table and queue.failed.database).
     *
     * @return array{0: ConnectionInterface, 1: string}
     */
    private function failedJobsTable(): array
    {
        return [DB::connection(config('queue.failed.database')), config('queue.failed.table') ?: 'failed_jobs'];
    }
}
