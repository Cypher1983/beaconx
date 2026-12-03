<?php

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
        ->and($db)->toHaveCount(39)
        ->and($warnings)->toBe([]);
});

it('reports the metrics every MySQL server has', function (string $key) {
    [$db] = collectDatabaseWithWarnings();

    expect($db[$key])->not->toBeNull("{$key} is null");
})->with([
    'locks', 'connections_active', 'connections_max', 'connections_used_pct',
    'aborted_connections', 'thread_cache_hit_ratio', 'long_running_queries',
    'waiting_queries', 'slow_queries', 'deadlocks', 'row_lock_waits',
    'row_lock_avg_wait_ms', 'undo_history_length', 'full_table_scans',
    'buffer_pool_hit_ratio', 'size_mb', 'table_fragmentation_mb',
    'tables_without_pk', 'unused_indexes',
]);

it('finds the seeded tables', function () {
    [$db] = collectDatabaseWithWarnings();

    expect($db['tables_without_pk'])->toBeGreaterThanOrEqual(1)
        ->and(array_column($db['largest_tables'], 'table'))->toContain('beaconx_items');
});
