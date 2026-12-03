<?php

use Illuminate\Support\Facades\Schema;
use WatchTowerX\BeaconX\Beacon;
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
function metric(string $path, ?Beacon $beacon = null): mixed
{
    $methods = [
        'workload' => 'getWorkloadStats',
        'database' => 'getDatabaseHealth',
        'cache' => 'getCacheStats',
        'performance.avg_response_time' => 'getAvgResponseTime',
        'security.ssl_expiry' => 'getSSLCertificateExpiry',
        'security.file_permissions' => 'checkFilePermissions',
        'security.maintenance_mode' => 'isInMaintenanceMode',
        'logs' => 'getLogSizes',
        'sessions.active' => 'getActiveSessions',
    ];

    if (!isset($methods[$path])) {
        throw new InvalidArgumentException("No metric mapped for '{$path}'");
    }

    $method = new ReflectionMethod(Beacon::class, $methods[$path]);
    $method->setAccessible(true);

    return $method->invoke($beacon ?? new Beacon());
}
