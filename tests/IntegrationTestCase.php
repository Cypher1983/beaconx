<?php

namespace WatchTowerX\BeaconX\Tests;

/**
 * Runs against a real database server described by environment variables:
 *
 *   DB_INTEGRATION_DRIVER    mysql, mariadb, pgsql or sqlsrv (required)
 *   DB_INTEGRATION_HOST      default 127.0.0.1
 *   DB_INTEGRATION_PORT      default: the driver's standard port
 *   DB_INTEGRATION_DATABASE  default beaconx
 *   DB_INTEGRATION_USERNAME
 *   DB_INTEGRATION_PASSWORD
 *
 * Tests are skipped when DB_INTEGRATION_DRIVER is not set.
 */
abstract class IntegrationTestCase extends TestCase
{
    private const PORTS = ['mysql' => 3306, 'mariadb' => 3306, 'pgsql' => 5432, 'sqlsrv' => 1433];

    protected function setUp(): void
    {
        if (!self::driver()) {
            $this->markTestSkipped('Set DB_INTEGRATION_DRIVER to run against a real database server.');
        }

        parent::setUp();
    }

    public static function driver(): ?string
    {
        return getenv('DB_INTEGRATION_DRIVER') ?: null;
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $driver = self::driver();

        $app['config']->set('database.connections.integration', [
            'driver' => $driver,
            'host' => getenv('DB_INTEGRATION_HOST') ?: '127.0.0.1',
            'port' => (int) (getenv('DB_INTEGRATION_PORT') ?: self::PORTS[$driver] ?? 0),
            'database' => getenv('DB_INTEGRATION_DATABASE') ?: 'beaconx',
            'username' => getenv('DB_INTEGRATION_USERNAME') ?: '',
            'password' => getenv('DB_INTEGRATION_PASSWORD') ?: '',
            'prefix' => '',
            'charset' => in_array($driver, ['mysql', 'mariadb'], true) ? 'utf8mb4' : 'utf8',
            // SQL Server containers use a self-signed certificate
            'trust_server_certificate' => true,
        ]);
        $app['config']->set('database.default', 'integration');
    }
}
