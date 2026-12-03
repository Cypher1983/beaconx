<?php

use Illuminate\Support\Facades\Schema;
use WatchTowerX\BeaconX\Database\MonitorConnections;
use WatchTowerX\BeaconX\Metrics\CacheMetrics;
use WatchTowerX\BeaconX\Metrics\DatabaseMetrics;
use WatchTowerX\BeaconX\Metrics\LogMetrics;
use WatchTowerX\BeaconX\Metrics\PerformanceMetrics;
use WatchTowerX\BeaconX\Metrics\SecurityMetrics;
use WatchTowerX\BeaconX\Metrics\SessionMetrics;
use WatchTowerX\BeaconX\Metrics\WorkloadMetrics;
use WatchTowerX\BeaconX\Tests\TestCase;

// Each test starts from an empty file-backed database
uses(TestCase::class)
    ->beforeEach(function () {
        foreach (['jobs', 'failed_jobs', 'sessions', 'request_logs'] as $table) {
            Schema::dropIfExists($table);
        }
    })
    ->in('Feature');

/**
 * Collect one part of the payload, addressed by its path in emit() (e.g.
 * 'workload' or 'sessions.active'), without running the slow system metrics.
 * This is the only place tests name the collector classes, so restructuring
 * them only changes this map.
 */
function metric(string $path): mixed
{
    [$category, $key] = array_pad(explode('.', $path, 2), 2, null);

    $collectors = [
        'workload' => fn () => new WorkloadMetrics(),
        'database' => fn () => new DatabaseMetrics(new MonitorConnections()),
        'cache' => fn () => new CacheMetrics(),
        'performance' => fn () => new PerformanceMetrics(),
        'security' => fn () => new SecurityMetrics(),
        'logs' => fn () => new LogMetrics(),
        'sessions' => fn () => new SessionMetrics(),
    ];

    if (!isset($collectors[$category])) {
        throw new InvalidArgumentException("No collector mapped for '{$category}'");
    }

    $result = $collectors[$category]()->collect();

    return $key === null ? $result : $result[$key];
}
