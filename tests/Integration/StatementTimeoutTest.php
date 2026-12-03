<?php

use WatchTowerX\BeaconX\Database\MonitorConnections;
use WatchTowerX\BeaconX\Tests\IntegrationTestCase;

it('applies the statement timeout to its own connection', function () {
    config(['beacon.query_timeout' => 2]);
    $db = (new MonitorConnections())->monitorDb();

    $setting = match (IntegrationTestCase::driver()) {
        'mysql' => (int) $db->selectOne('SELECT @@SESSION.max_execution_time AS v')->v,
        'mariadb' => (float) $db->selectOne('SELECT @@SESSION.max_statement_time AS v')->v,
        'pgsql' => $db->selectOne('SHOW statement_timeout')->statement_timeout,
        default => $this->markTestSkipped('SQL Server sets the timeout on the PDO driver, not the session'),
    };

    $expected = match (IntegrationTestCase::driver()) {
        'mysql' => 2000,
        'mariadb' => 2.0,
        'pgsql' => '2s',
    };

    expect($setting)->toBe($expected);
});

it('interrupts a query that runs past the timeout', function () {
    config(['beacon.query_timeout' => 1]);
    $db = (new MonitorConnections())->monitorDb();

    $sql = match (IntegrationTestCase::driver()) {
        'mysql', 'mariadb' => 'SELECT SLEEP(3)',
        'pgsql' => 'SELECT pg_sleep(3)',
        'sqlsrv' => "WAITFOR DELAY '00:00:03'",
    };

    $start = microtime(true);
    try {
        // MySQL ends an interrupted SLEEP() early without an error; the other
        // servers raise one. Either way the query must not run its 3 seconds.
        $db->statement($sql);
    } catch (\Throwable $e) {
    }

    expect(microtime(true) - $start)->toBeLessThan(2.5);
});
