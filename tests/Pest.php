<?php

use Illuminate\Support\Facades\Schema;
use WatchTowerX\BeaconX\Beacon;
use WatchTowerX\BeaconX\Metrics\CacheMetrics;
use WatchTowerX\BeaconX\Metrics\PerformanceMetrics;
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
 * Collect one part of the payload, addressed by its path in emit(), without
 * running the slow system metrics. This is the only place tests reach into
 * Beacon's internals, so restructuring Beacon only changes this map.
 */
function metric(string $path): mixed
{
    $beacon = function (string $method) {
        $reflection = new ReflectionMethod(Beacon::class, $method);
        $reflection->setAccessible(true);

        return $reflection->invoke(new Beacon());
    };

    $metrics = [
        'workload' => fn () => (new WorkloadMetrics())->collect(),
        'database' => fn () => $beacon('getDatabaseHealth'),
        'cache' => fn () => (new CacheMetrics())->collect(),
        'performance.avg_response_time' => fn () => (new PerformanceMetrics())->collect()['avg_response_time'],
        'security.ssl_expiry' => fn () => $beacon('getSSLCertificateExpiry'),
        'security.file_permissions' => fn () => $beacon('checkFilePermissions'),
        'security.maintenance_mode' => fn () => $beacon('isInMaintenanceMode'),
        'logs' => fn () => $beacon('getLogSizes'),
        'sessions.active' => fn () => $beacon('getActiveSessions'),
    ];

    if (!isset($metrics[$path])) {
        throw new InvalidArgumentException("No metric mapped for '{$path}'");
    }

    return $metrics[$path]();
}
