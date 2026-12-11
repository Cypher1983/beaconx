<?php

use Illuminate\Support\Facades\DB;
use WatchTowerX\BeaconX\Tests\IntegrationTestCase;

beforeEach(function () {
    if (IntegrationTestCase::driver() !== 'pgsql') {
        $this->markTestSkipped('PostgreSQL only');
    }

    seedIntegrationTables();
});

it('collects every PostgreSQL metric without an unexpected warning', function () {
    [$db, $warnings] = collectDatabaseWithWarnings();

    // slow_queries needs the pg_stat_statements extension, which a stock
    // server does not load; that metric is expected to warn and report null.
    $unexpected = array_values(array_filter($warnings, fn ($w) => !(
        str_starts_with($w, 'BeaconX: Failed to get slow query count')
        && str_contains($w, 'pg_stat_statements')
    )));

    expect($db['status'])->toBe('healthy', $db['error'] ?? '')
        ->and($db)->toHaveCount(40)
        ->and($unexpected)->toBe([]);
});

it('reports the metrics every PostgreSQL server has', function (string $key) {
    // Counters reported per interval are null until there is a previous reading
    metric('database');
    [$db] = collectDatabaseWithWarnings();

    expect($db[$key])->not->toBeNull("{$key} is null");
})->with([
    'locks', 'connections_active', 'connections_max', 'connections_used_pct',
    'long_running_queries', 'waiting_queries', 'idle_in_transaction_connections',
    'deadlocks', 'size_mb', 'dead_tuples', 'bgwriter_backend_writes',
    'unused_indexes', 'tables_without_pk', 'server_version',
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

it('counts no server background work as long-running or waiting', function () {
    // An idle server: only client sessions count, so nothing is running long
    // or waiting, however long the server's own background tasks have run
    [$db] = collectDatabaseWithWarnings();

    expect($db['long_running_queries'])->toBe(0)
        ->and($db['waiting_queries'])->toBe(0);
});
