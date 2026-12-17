<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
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
use WatchTowerX\BeaconX\Metrics\WorkloadMetrics;
use WatchTowerX\BeaconX\Tests\IntegrationTestCase;
use WatchTowerX\BeaconX\Tests\TestCase;

// Each test starts from an empty file-backed database
uses(TestCase::class)
    ->beforeEach(function () {
        foreach (['jobs', 'failed_jobs', 'sessions', 'request_logs'] as $table) {
            Schema::dropIfExists($table);
        }
    })
    ->in('Feature');

uses(IntegrationTestCase::class)->in('Integration');

/**
 * Create two small tables on the integration database (one without a primary
 * key), so storage and index metrics have something to measure.
 */
function seedIntegrationTables(): void
{
    Schema::dropIfExists('beaconx_items');
    Schema::dropIfExists('beaconx_no_pk');

    Schema::create('beaconx_items', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->index('name');
    });
    Schema::create('beaconx_no_pk', function (Blueprint $table) {
        $table->string('value');
    });

    DB::table('beaconx_items')->insert(array_map(fn ($i) => ['name' => "item {$i}"], range(1, 50)));
    DB::table('beaconx_no_pk')->insert(['value' => 'x']);
}

/**
 * Collect the database metrics, returning them with every warning BeaconX
 * logged while doing so ("message: error").
 *
 * @return array{0: array, 1: list<string>}
 */
function collectDatabaseWithWarnings(): array
{
    $log = new class {
        public array $warnings = [];

        public function warning($message, array $context = []): void
        {
            $this->warnings[] = $message . ': ' . ($context['error'] ?? '');
        }

        public function __call($method, $arguments)
        {
        }
    };
    Log::swap($log);

    $metrics = metric('database');

    return [$metrics, $log->warnings];
}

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
        'cron' => fn () => new CronMetrics(),
        'composer' => fn () => new ComposerMetrics(),
        'npm' => fn () => new NpmMetrics(),
    ];

    if (!isset($collectors[$category])) {
        throw new InvalidArgumentException("No collector mapped for '{$category}'");
    }

    $result = $collectors[$category]()->collect();

    return $key === null ? $result : $result[$key];
}
