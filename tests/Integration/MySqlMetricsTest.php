<?php

use Illuminate\Support\Facades\DB;
use WatchTowerX\BeaconX\Tests\IntegrationTestCase;

beforeEach(function () {
    if (!in_array(IntegrationTestCase::driver(), ['mysql', 'mariadb'], true)) {
        $this->markTestSkipped('MySQL / MariaDB only');
    }

    seedIntegrationTables();
});

it('collects every MySQL metric without a warning', function () {
    [$db, $warnings] = collectDatabaseWithWarnings();

    expect($db['status'])->toBe('healthy', $db['error'] ?? '')
        ->and($db)->toHaveCount(40)
        ->and($warnings)->toBe([]);
});

it('reports the metrics every MySQL server has', function (string $key) {
    // Counters reported per interval are null until there is a previous reading
    metric('database');
    [$db] = collectDatabaseWithWarnings();

    expect($db[$key])->not->toBeNull("{$key} is null");
})->with([
    'locks', 'connections_active', 'connections_max', 'connections_used_pct',
    'aborted_connections', 'thread_cache_hit_ratio', 'long_running_queries',
    'waiting_queries', 'slow_queries', 'deadlocks', 'row_lock_waits',
    'row_lock_avg_wait_ms', 'undo_history_length', 'full_table_scans',
    'buffer_pool_hit_ratio', 'size_mb', 'table_fragmentation_mb',
    'tables_without_pk', 'unused_indexes', 'server_version',
]);

it('finds the seeded tables', function () {
    [$db] = collectDatabaseWithWarnings();

    expect($db['tables_without_pk'])->toBeGreaterThanOrEqual(1)
        ->and(array_column($db['largest_tables'], 'table'))->toContain('beaconx_items');
});

it('counts idle connections, not only busy ones', function () {
    // The test's own connection stays open and idle while BeaconX queries
    // on its own copy, so at least two connections are open
    DB::connection()->getPdo();

    [$db] = collectDatabaseWithWarnings();

    expect($db['connections_active'])->toBeGreaterThanOrEqual(2);
});
