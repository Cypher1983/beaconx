<?php

namespace WatchTowerX\BeaconX\Database;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * The database connections BeaconX queries: timeout-protected copies of the
 * application's default connection and of the optional elevated monitoring
 * connection. One instance is shared by every database metric in a run, so
 * each copy is registered once and a failed connection is only waited on once.
 */
class MonitorConnections
{
    /** @var array<string, string> Timeout-protected connection names, keyed by source connection */
    private array $timeoutConnections = [];

    /** @var array<string, \Throwable> Connection failures, keyed by source connection */
    private array $failedConnections = [];

    /**
     * Timeout-protected copy of the application's default connection.
     */
    public function appDb(): Connection
    {
        return $this->timeoutConnection(config('database.default'));
    }

    /**
     * Timeout-protected copy of the elevated monitoring connection
     * (beacon.system_db_connection), falling back to the default connection.
     */
    public function monitorDb(): Connection
    {
        return $this->timeoutConnection($this->monitorConnectionName());
    }

    public function monitorDriver(): ?string
    {
        return config('database.connections.' . $this->monitorConnectionName() . '.driver');
    }

    public function monitorConnectionName(): string
    {
        return config('beacon.system_db_connection') ?: config('database.default');
    }

    /**
     * The application's database (schema) name. Schema-scoped metrics inspect
     * this database even when queries run on the monitoring connection.
     */
    public function appDatabaseName(): ?string
    {
        return config('database.connections.' . config('database.default') . '.database');
    }

    /**
     * Register (once per run) a copy of the $source connection with connect and
     * statement timeouts, so a hung database cannot block the beacon. A failed
     * connection is remembered so later metrics fail fast instead of each
     * waiting for the connect timeout again.
     */
    private function timeoutConnection(string $source): Connection
    {
        if (isset($this->failedConnections[$source])) {
            throw $this->failedConnections[$source];
        }

        if (!isset($this->timeoutConnections[$source])) {
            try {
                $name = "beaconx_{$source}";
                $config = config("database.connections.{$source}");
                if (!is_array($config)) {
                    throw new \InvalidArgumentException("Database connection [{$source}] not configured.");
                }

                $timeout = max(1, (int) config('beacon.query_timeout', 5));
                $driver = $config['driver'] ?? null;

                if ($driver === 'sqlsrv') {
                    $config['login_timeout'] = $timeout;
                    $config['options'] = [\PDO::SQLSRV_ATTR_QUERY_TIMEOUT => $timeout] + ($config['options'] ?? []);
                } else {
                    $config['options'] = [\PDO::ATTR_TIMEOUT => $timeout] + ($config['options'] ?? []);
                }

                config(["database.connections.{$name}" => $config]);
                DB::purge($name);

                $db = DB::connection($name);
                $db->getPdo(); // connect now, so connection failures surface here
                $this->applyStatementTimeout($db, $driver, $timeout);

                $this->timeoutConnections[$source] = $name;
            } catch (\Throwable $e) {
                $this->failedConnections[$source] = $e;
                throw $e;
            }
        }

        return DB::connection($this->timeoutConnections[$source]);
    }

    private function applyStatementTimeout(Connection $db, ?string $driver, int $timeout): void
    {
        $statements = match ($driver) {
            // max_execution_time: MySQL 5.7.8+ (ms); max_statement_time: MariaDB 10.1+ (s)
            'mysql', 'mariadb' => [
                'SET SESSION max_execution_time = ' . ($timeout * 1000),
                'SET SESSION max_statement_time = ' . $timeout,
            ],
            'pgsql' => ["SET statement_timeout = '{$timeout}s'"],
            default => [], // sqlsrv uses SQLSRV_ATTR_QUERY_TIMEOUT
        };

        foreach ($statements as $sql) {
            try {
                $db->statement($sql);
                return;
            } catch (\Throwable $e) {
                // Not supported by this server; try the next statement
            }
        }
    }
}
