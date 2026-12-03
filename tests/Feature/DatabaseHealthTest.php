<?php

it('reports a healthy SQLite database', function () {
    $health = metric('database');

    expect($health['status'])->toBe('healthy')
        ->and($health['driver'])->toBe('sqlite')
        ->and($health['latency_ms'])->toBeFloat()
        // Server metrics are not available on SQLite
        ->and($health['locks'])->toBeNull()
        ->and($health['size_mb'])->toBeNull()
        ->and($health['largest_tables'])->toBe([]);
});

it('runs on a timeout-protected copy without touching the app connection', function () {
    config(['beacon.query_timeout' => 7, 'database.connections.testing.options' => [PDO::ATTR_CASE => PDO::CASE_NATURAL]]);

    metric('database');

    expect(config('database.connections.beaconx_testing.options'))
        ->toHaveKey(PDO::ATTR_TIMEOUT, 7)
        ->toHaveKey(PDO::ATTR_CASE, PDO::CASE_NATURAL)
        ->and(config('database.connections.testing.options'))
        ->not->toHaveKey(PDO::ATTR_TIMEOUT);
});

it('reports unhealthy when the default database cannot be reached', function () {
    config([
        'database.connections.broken' => ['driver' => 'sqlite', 'database' => sys_get_temp_dir() . '/beaconx-missing-' . uniqid() . '.sqlite', 'prefix' => ''],
        'database.default' => 'broken',
    ]);

    $health = metric('database');

    expect($health['status'])->toBe('unhealthy')
        ->and($health['error'])->toBeString()->not->toBeEmpty()
        ->and($health['latency_ms'])->toBe(0);
});

it('stays healthy when only the monitoring connection is broken', function () {
    config([
        'database.connections.broken_monitor' => ['driver' => 'sqlite', 'database' => sys_get_temp_dir() . '/beaconx-missing-' . uniqid() . '.sqlite', 'prefix' => ''],
        'beacon.system_db_connection' => 'broken_monitor',
    ]);

    $health = metric('database');

    expect($health['status'])->toBe('healthy')
        ->and($health['locks'])->toBeNull()
        ->and($health['connections_active'])->toBeNull();
});
