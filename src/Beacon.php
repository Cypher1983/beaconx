<?php

namespace WatchTowerX\BeaconX;

use WatchTowerX\BeaconX\Database\MonitorConnections;
use WatchTowerX\BeaconX\Metrics\CacheMetrics;
use WatchTowerX\BeaconX\Metrics\ComposerMetrics;
use WatchTowerX\BeaconX\Metrics\CronMetrics;
use WatchTowerX\BeaconX\Metrics\DatabaseMetrics;
use WatchTowerX\BeaconX\Metrics\LogMetrics;
use WatchTowerX\BeaconX\Metrics\NpmMetrics;
use WatchTowerX\BeaconX\Metrics\PerformanceMetrics;
use WatchTowerX\BeaconX\Metrics\SecurityMetrics;
use WatchTowerX\BeaconX\Metrics\SessionMetrics;
use WatchTowerX\BeaconX\Metrics\SystemMetrics;
use WatchTowerX\BeaconX\Metrics\System\OsRelease;
use WatchTowerX\BeaconX\Metrics\WorkloadMetrics;

class Beacon
{
    private MonitorConnections $connections;

    public function __construct()
    {
        $this->connections = new MonitorConnections();
    }

    public function emit(): array
    {
        $start = hrtime(true);

        $payload = [
            'identity' => config('app.name'),
            'meta' => $this->getMeta(),
            'system' => (new SystemMetrics())->collect(),
            'workload' => (new WorkloadMetrics())->collect(),
            'database' => (new DatabaseMetrics($this->connections))->collect(),
            'cache' => (new CacheMetrics())->collect(),
            'performance' => (new PerformanceMetrics())->collect(),
            'security' => (new SecurityMetrics())->collect(),
            'logs' => (new LogMetrics())->collect(),
            'sessions' => (new SessionMetrics())->collect(),
            'cron' => (new CronMetrics())->collect(),
            'runtime' => [
                'php' => PHP_VERSION,
                'laravel' => app()->version(),
                // Windows, Linux, Darwin, BSD, Solaris or Unknown
                'os' => PHP_OS_FAMILY,
                // os_name, os_version and kernel, e.g. Ubuntu, 24.04.1 LTS, 6.8.0-49-generic
                ...OsRelease::read(),
            ],
            'composer' => (new ComposerMetrics())->collect(),
            'npm' => (new NpmMetrics())->collect(),
        ];

        $payload['meta']['collection_ms'] = (int) round((hrtime(true) - $start) / 1e6);

        return $payload;
    }

    /**
     * The installed BeaconX package version (e.g. "v8.4.0"), or null if
     * Composer's runtime API cannot report it.
     */
    public static function version(): ?string
    {
        try {
            if (class_exists(\Composer\InstalledVersions::class)
                && \Composer\InstalledVersions::isInstalled('watchtowerx/beaconx')) {
                return \Composer\InstalledVersions::getPrettyVersion('watchtowerx/beaconx');
            }
        } catch (\Throwable $e) {
            // Version is informational only
        }

        return null;
    }

    /**
     * Describes the report itself: when it was collected and by which beacon.
     */
    private function getMeta(): array
    {
        return [
            'collected_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'beaconx_version' => self::version(),
            // Tells apart servers that share an APP_NAME; a container ID in Docker
            'hostname' => gethostname() ?: null,
            'environment' => config('app.env'),
        ];
    }
}
