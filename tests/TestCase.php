<?php

namespace WatchTowerX\BeaconX\Tests;

use Orchestra\Testbench\TestCase as Orchestra;
use WatchTowerX\BeaconX\BeaconServiceProvider;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [BeaconServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        // A file-backed SQLite database: BeaconX opens its own copy of the
        // connection, which would see an empty database with ':memory:'.
        $database = sys_get_temp_dir() . '/beaconx-test-' . getmypid() . '.sqlite';
        if (!file_exists($database)) {
            touch($database);
        }

        $app['config']->set('app.name', 'BeaconX Tests');
        $app['config']->set('app.url', 'http://localhost');
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => $database,
            'prefix' => '',
            'foreign_key_constraints' => false,
        ]);
        $app['config']->set('cache.default', 'array');
        $app['config']->set('session.driver', 'array');
        $app['config']->set('queue.default', 'sync');
    }
}
