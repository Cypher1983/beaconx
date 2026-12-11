<?php

use Illuminate\Support\Facades\DB;
use WatchTowerX\BeaconX\Tests\IntegrationTestCase;

beforeEach(function () {
    if (IntegrationTestCase::driver() !== 'sqlsrv') {
        $this->markTestSkipped('SQL Server only');
    }

    seedIntegrationTables();
});

it('collects every SQL Server metric without a warning', function () {
    [$db, $warnings] = collectDatabaseWithWarnings();

    expect($db['status'])->toBe('healthy', $db['error'] ?? '')
        ->and($db)->toHaveCount(40)
        ->and($warnings)->toBe([]);
});

it('reports the metrics every SQL Server has', function (string $key) {
    // Counters reported per interval are null until there is a previous reading
    metric('database');
    [$db] = collectDatabaseWithWarnings();

    expect($db[$key])->not->toBeNull("{$key} is null");
})->with([
    'locks', 'connections_active', 'long_running_queries', 'waiting_queries',
    'size_mb', 'page_life_expectancy', 'mssql_buffer_cache_hit_ratio',
    'mssql_batch_requests_per_sec', 'mssql_sql_compilations_per_sec',
    'mssql_tempdb_used_mb', 'server_version',
]);

it('reports fragmented indexes as a list', function () {
    [$db] = collectDatabaseWithWarnings();

    expect($db['mssql_fragmented_indexes'])->toBeArray();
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
