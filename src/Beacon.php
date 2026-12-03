<?php

namespace WatchTowerX\BeaconX;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class Beacon
{
    /** @var array<string, string> Timeout-protected connection names, keyed by source connection */
    private array $timeoutConnections = [];

    /** @var array<string, \Throwable> Connection failures, keyed by source connection */
    private array $failedConnections = [];

    public function emit(): array
    {
        $start = hrtime(true);

        $payload = [
            'identity' => config('app.name'),
            'meta' => $this->getMeta(),
            'system' => [
                'disk' => $this->getDiskPercentage(),
                'ram' => $this->getRamPercentage(),
                'cpu' => $this->getCpuPercentage(),
                'network' => $this->getNetworkStats(),
                'disk_io' => $this->getDiskIO(),
                'uptime' => $this->getUptime(),
            ],
            'workload' => $this->getWorkloadStats(),
            'database' => $this->getDatabaseHealth(),
            'cache' => $this->getCacheStats(),
            'performance' => [
                'avg_response_time' => $this->getAvgResponseTime(),
            ],
            'security' => [
                'ssl_expiry' => $this->getSSLCertificateExpiry(),
                'file_permissions' => $this->checkFilePermissions(),
                // Debug mode in production exposes stack traces and environment details
                'debug_mode' => (bool) config('app.debug'),
                'maintenance_mode' => $this->isInMaintenanceMode(),
            ],
            'logs' => $this->getLogSizes(),
            'sessions' => [
                'active' => $this->getActiveSessions(),
            ],
            'runtime' => [
                'php' => PHP_VERSION,
                'laravel' => app()->version(),
                // Windows, Linux, Darwin, BSD, Solaris or Unknown
                'os' => PHP_OS_FAMILY,
            ]
        ];

        $payload['meta']['collection_ms'] = (int) round((hrtime(true) - $start) / 1e6);

        return $payload;
    }

    /**
     * Log a warning at most once per throttle window for each distinct message,
     * so a metric that fails on every run does not flood the application log.
     * Logs unthrottled if the cache is unavailable.
     */
    private function warn(string $message, \Throwable $e): void
    {
        $minutes = (int) config('beacon.log_throttle_minutes', 60);

        try {
            if ($minutes > 0 && !Cache::add('beaconx:warned:' . md5($message), true, now()->addMinutes($minutes))) {
                return;
            }
        } catch (\Throwable $cacheError) {
            // Cache unavailable: fall through and log without throttling
        }

        Log::warning($message, ['error' => $e->getMessage()]);
    }

    /**
     * Cache an expensive metric between runs for beacon.heavy_metrics_ttl minutes.
     * The key includes the connection and database, so tenants never share a
     * result. null and [] (failed or unsupported) are not cached, so they are
     * retried on the next run. Runs uncached if the cache is unavailable.
     */
    private function remember(string $metric, callable $callback): mixed
    {
        $minutes = (int) config('beacon.heavy_metrics_ttl', 15);
        if ($minutes <= 0) {
            return $callback();
        }

        $key = 'beaconx:metric:' . $metric . ':' . md5($this->monitorConnectionName() . '|' . $this->appDatabaseName());

        try {
            $cached = Cache::get($key);
            if ($cached !== null) {
                return $cached;
            }
        } catch (\Throwable $e) {
            return $callback();
        }

        $value = $callback();

        if ($value !== null && $value !== []) {
            try {
                Cache::put($key, $value, now()->addMinutes($minutes));
            } catch (\Throwable $e) {
                // Cache unavailable: the value is still returned, just not cached
            }
        }

        return $value;
    }

    /**
     * The installed BeaconX package version (e.g. "v8.4.0"), or null if
     * Composer's runtime API cannot report it.
     */
    public static function version(): ?string
    {
        try {
            if (class_exists(\Composer\InstalledVersions::class)
                && \Composer\InstalledVersions::isInstalled('watchtowerx/beaconx')) {
                return \Composer\InstalledVersions::getPrettyVersion('watchtowerx/beaconx');
            }
        } catch (\Throwable $e) {
            // Version is informational only
        }

        return null;
    }

    /**
     * Describes the report itself: when it was collected and by which beacon.
     */
    private function getMeta(): array
    {
        return [
            'collected_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'beaconx_version' => self::version(),
            // Tells apart servers that share an APP_NAME; a container ID in Docker
            'hostname' => gethostname() ?: null,
            'environment' => config('app.env'),
        ];
    }

    private function getWorkloadStats(): array
    {
        try {
            // jobs.created_at is an unsigned integer (Unix timestamp), so compare
            // against a timestamp rather than using whereDate(), which casts the
            // column to a date and fails on PostgreSQL and SQL Server.
            return [
                // The job counts below only reflect the database queue driver
                'queue_driver' => config('queue.default'),
                'failed_jobs' => Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : 0,
                'pending_jobs' => Schema::hasTable('jobs') ? DB::table('jobs')->count() : 0,
                'processed_today' => Schema::hasTable('jobs') ? DB::table('jobs')->where('created_at', '>=', today()->getTimestamp())->count() : 0,
            ];
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get workload stats', $e);
            return ['queue_driver' => config('queue.default'), 'failed_jobs' => 0, 'pending_jobs' => 0, 'processed_today' => 0];
        }
    }

    private function getDiskPercentage()
    {
        try {
            $root = PHP_OS_FAMILY === 'Windows' ? 'C:\\' : '/';
            $free = disk_free_space($root);
            $total = disk_total_space($root);
            if (!$free || !$total) return 0;
            return round((1 - ($free / $total)) * 100, 2);
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get disk usage', $e);
            return 0;
        }
    }

    private function getRamPercentage()
    {
        try {
            if (PHP_OS_FAMILY === 'Windows') {
                $mem = @shell_exec('wmic OS get TotalVisibleMemorySize,FreePhysicalMemory /value');
                if (!$mem) return 0;
                preg_match('/TotalVisibleMemorySize=(\d+)/', $mem, $totalMatch);
                preg_match('/FreePhysicalMemory=(\d+)/', $mem, $freeMatch);
                if (!$totalMatch || !$freeMatch) return 0;
                $total = (int) $totalMatch[1];
                $free = (int) $freeMatch[1];
                $used = $total - $free;
                return round(($used / $total) * 100, 2);
            }
            $mem = @shell_exec('free -m');
            if (!$mem) return 0;
            $lines = explode("\n", trim($mem));
            if (count($lines) < 2) return 0;
            $stats = preg_split('/\s+/', $lines[1]);
            return count($stats) > 2 ? round(($stats[2] / $stats[1]) * 100, 2) : 0;
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get RAM usage', $e);
            return 0;
        }
    }

    private function getCpuPercentage(): float
    {
        try {
            if (PHP_OS_FAMILY === 'Windows') {
                $cpu = @shell_exec('wmic cpu get loadpercentage /value');
                $matches = [];
                if ($cpu && preg_match('/LoadPercentage=(\d+)/', $cpu, $matches)) {
                    return (float) $matches[1];
                }
                return 0;
            }
            $load = @sys_getloadavg();
            if (!$load) return 0;
            $cpuCount = (int) @shell_exec('nproc') ?: 1;
            return round(min($load[0] / $cpuCount * 100, 100), 2);
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get CPU usage', $e);
            return 0;
        }
    }

    private function getNetworkStats(): array
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return ['rx' => 0, 'tx' => 0];
        }
        try {
            $netstat = @shell_exec('cat /proc/net/dev 2>/dev/null | grep -E "(eth0|enp|wlan)" | head -1');
            if (!$netstat) return ['rx' => 0, 'tx' => 0];

            $parts = preg_split('/\s+/', trim($netstat));
            if (count($parts) < 10) return ['rx' => 0, 'tx' => 0];

            return [
                'rx' => (int) $parts[1],
                'tx' => (int) $parts[9],
            ];
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get network stats', $e);
            return ['rx' => 0, 'tx' => 0];
        }
    }

    private function getDiskIO(): array
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return ['reads' => 0, 'writes' => 0];
        }
        try {
            // Extended stats include r/s and w/s; column order differs between
            // sysstat versions, so locate the columns by their header names.
            // LC_ALL=C keeps the decimal separator a dot.
            $iostat = @shell_exec('LC_ALL=C iostat -dx 1 1 2>/dev/null');
            if (!$iostat) return ['reads' => 0, 'writes' => 0];

            $header = null;
            foreach (explode("\n", $iostat) as $line) {
                $cols = preg_split('/\s+/', trim($line));
                if (str_starts_with($cols[0], 'Device')) {
                    $header = $cols;
                    continue;
                }
                if ($header && preg_match('/^(sd|vd|xvd|nvme)/', $cols[0])) {
                    $r = array_search('r/s', $header, true);
                    $w = array_search('w/s', $header, true);
                    if ($r === false || $w === false || !isset($cols[$r], $cols[$w])) break;

                    return [
                        'reads' => round((float) $cols[$r], 2),
                        'writes' => round((float) $cols[$w], 2),
                    ];
                }
            }

            return ['reads' => 0, 'writes' => 0];
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get disk I/O', $e);
            return ['reads' => 0, 'writes' => 0];
        }
    }

    private function getUptime(): int
    {
        try {
            if (PHP_OS_FAMILY === 'Windows') {
                $output = @shell_exec('wmic os get LastBootUpTime /Value 2>nul');
                if (!$output) return 0;
                preg_match('/LastBootUpTime=(\d{14})/', $output, $match);
                if (empty($match[1])) return 0;
                $boot = \DateTime::createFromFormat('YmdHis', substr($match[1], 0, 14));
                return $boot ? (int) (time() - $boot->getTimestamp()) : 0;
            }
            $uptime = @shell_exec('cat /proc/uptime 2>/dev/null');
            if (!$uptime) return 0;
            $parts = explode(' ', trim($uptime));
            return isset($parts[0]) ? (int) $parts[0] : 0;
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get uptime', $e);
            return 0;
        }
    }

    /**
     * Timeout-protected copy of the application's default connection.
     */
    private function appDb(): Connection
    {
        return $this->timeoutConnection(config('database.default'));
    }

    /**
     * Timeout-protected copy of the elevated monitoring connection
     * (beacon.system_db_connection), falling back to the default connection.
     */
    private function monitorDb(): Connection
    {
        return $this->timeoutConnection($this->monitorConnectionName());
    }

    private function monitorDriver(): ?string
    {
        return config('database.connections.' . $this->monitorConnectionName() . '.driver');
    }

    private function monitorConnectionName(): string
    {
        return config('beacon.system_db_connection') ?: config('database.default');
    }

    /**
     * The application's database (schema) name. Schema-scoped metrics inspect
     * this database even when queries run on the monitoring connection.
     */
    private function appDatabaseName(): ?string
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

    private function getDatabaseHealth(): array
    {
        try {
            $db = $this->appDb();
            $start = microtime(true);
            $maxTimeout = 3;

            $db->select('SELECT 1');
            $latency = microtime(true) - $start;

            if ($latency > $maxTimeout) {
                return [
                    'status' => 'unhealthy',
                    'error' => "Database query timeout (>{$maxTimeout}s)",
                    'latency_ms' => (float) number_format($latency * 1000, 2, '.', ''),
                ];
            }

            $locks = $this->getDatabaseLockCount();
            $connections = $this->getDbConnectionStats();
            $longRunning = $this->getDbLongRunningQueries();
            $deadlocks = $this->getDbDeadlockCount();
            $bufferPoolHitRatio = $this->getDbBufferPoolHitRatio();
            $replicationLag = $this->getDbReplicationLag();
            $dbSize = $this->remember('size_mb', fn () => $this->getDbSizeMb());
            $deadTuples = $this->getDbDeadTuples();
            $abortedConnections = $this->getDbAbortedConnections();
            $slowQueries = $this->getDbSlowQueryCount();
            $waitingQueries = $this->getDbWaitingQueries();
            $largestTables = $this->remember('largest_tables', fn () => $this->getDbLargestTables());
            $autovacuumStaleness = $this->getDbAutovacuumStaleness();
            $rowLockWaits = $this->getDbRowLockWaits();
            $undoHistoryLength = $this->getDbUndoHistoryLength();
            $pageLifeExpectancy = $this->getDbPageLifeExpectancy();
            $unusedIndexes = $this->remember('unused_indexes', fn () => $this->getDbUnusedIndexCount());
            $oldestTxnAge = $this->getDbOldestOpenTransactionAge();
            $tmpDiskRatio = $this->getDbTmpTableDiskRatio();
            $fullTableScans = $this->getDbFullTableScanRate();
            $tableFragmentation = $this->remember('table_fragmentation_mb', fn () => $this->getDbTableFragmentationMb());
            $bgwriterPressure = $this->getDbBgwriterBackendWrites();
            $mssqlBufferCacheHit = $this->getDbMssqlBufferCacheHitRatio();
            $mssqlBatchRequests = $this->getDbMssqlBatchRequestsPerSec();
            $mssqlTempdbMb = $this->getDbMssqlTempdbUsageMb();
            $binlogDiskMb = $this->getDbBinlogDiskUsageMb();
            $threadCacheHitRatio = $this->getDbThreadCacheHitRatio();
            $tablesWithoutPk = $this->remember('tables_without_pk', fn () => $this->getDbTablesWithoutPrimaryKey());
            $idleInTxn = $this->getDbIdleInTransactionConnections();
            $replicationSlotLag = $this->getDbReplicationSlotWalRetentionMb();
            $forcedCheckpointRatio = $this->getDbForcedCheckpointRatio();
            $fragmentedIndexes = $this->remember('mssql_fragmented_indexes', fn () => $this->getDbMssqlFragmentedIndexes()) ?? [];
            $mssqlCompilations = $this->getDbMssqlSqlCompilationsPerSec();

            return [
                'status' => 'healthy',
                'driver' => config('database.connections.' . config('database.default') . '.driver'),
                'latency_ms' => (float) number_format($latency * 1000, 2, '.', ''),
                'locks' => $locks,
                'connections_active' => $connections['active'],
                'connections_max' => $connections['max'],
                'connections_used_pct' => $connections['used_pct'],
                'long_running_queries' => $longRunning,
                'waiting_queries' => $waitingQueries,
                'idle_in_transaction_connections' => $idleInTxn,
                'oldest_open_txn_seconds' => $oldestTxnAge,
                'deadlocks' => $deadlocks,
                'row_lock_waits' => $rowLockWaits['count'],
                'row_lock_avg_wait_ms' => $rowLockWaits['avg_ms'],
                'undo_history_length' => $undoHistoryLength,
                'aborted_connections' => $abortedConnections,
                'thread_cache_hit_ratio' => $threadCacheHitRatio,
                'slow_queries' => $slowQueries,
                'tmp_tables_to_disk_pct' => $tmpDiskRatio,
                'full_table_scans' => $fullTableScans,
                'table_fragmentation_mb' => $tableFragmentation,
                'tables_without_pk' => $tablesWithoutPk,
                'buffer_pool_hit_ratio' => $bufferPoolHitRatio,
                'bgwriter_backend_writes' => $bgwriterPressure,
                'forced_checkpoint_ratio' => $forcedCheckpointRatio,
                'replication_slot_wal_retention_mb' => $replicationSlotLag,
                'page_life_expectancy' => $pageLifeExpectancy,
                'mssql_buffer_cache_hit_ratio' => $mssqlBufferCacheHit,
                'mssql_batch_requests_per_sec' => $mssqlBatchRequests,
                'mssql_sql_compilations_per_sec' => $mssqlCompilations,
                'mssql_tempdb_used_mb' => $mssqlTempdbMb,
                'mssql_fragmented_indexes' => $fragmentedIndexes,
                'replication_lag_seconds' => $replicationLag,
                'binlog_disk_usage_mb' => $binlogDiskMb,
                'size_mb' => $dbSize,
                'dead_tuples' => $deadTuples,
                'unused_indexes' => $unusedIndexes,
                'autovacuum_max_staleness_seconds' => $autovacuumStaleness,
                'largest_tables' => $largestTables,
            ];
        } catch (\Throwable $e) {
            return [
                'status' => 'unhealthy',
                'error' => $e->getMessage(),
                'latency_ms' => 0,
            ];
        }
    }

    private function getDatabaseLockCount(): ?int
    {
        try {
            $db = $this->monitorDb();
            $driver = $this->monitorDriver();

            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                try {
                    $row = $db->selectOne('SELECT COUNT(*) AS cnt FROM performance_schema.data_locks');
                    return isset($row->cnt) ? (int) $row->cnt : 0;
                } catch (\Throwable $e) {
                    try {
                        $row = $db->selectOne('SELECT COUNT(*) AS cnt FROM information_schema.innodb_locks');
                        return isset($row->cnt) ? (int) $row->cnt : 0;
                    } catch (\Throwable $e2) {
                        return 0;
                    }
                }
            } elseif ($driver === 'pgsql') {
                $row = $db->selectOne('SELECT COUNT(*) AS cnt FROM pg_locks');
            } elseif ($driver === 'sqlsrv') {
                try {
                    $row = $db->selectOne('SELECT COUNT(*) AS cnt FROM sys.dm_tran_locks');
                    return isset($row->cnt) ? (int) $row->cnt : 0;
                } catch (\Throwable $e) {
                    $errorMsg = $e->getMessage();
                    if (
                        str_contains($errorMsg, 'permission was denied') ||
                        str_contains($errorMsg, 'Login failed')
                    ) {
                        return null;
                    }
                    throw $e;
                }
            } else {
                return null;
            }

            return isset($row->cnt) ? (int) $row->cnt : 0;
        } catch (\Throwable $e) {
            $errorMsg = $e->getMessage();
            if (
                !str_contains($errorMsg, 'permission was denied') &&
                !str_contains($errorMsg, 'Login failed')
            ) {
                $this->warn('BeaconX: Failed to get database lock count', $e);
            }
            return null;
        }
    }

    private function getDbConnectionStats(): array
    {
        $default = ['active' => null, 'max' => null, 'used_pct' => null];

        try {
            $driver = $this->monitorDriver();

            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                $status = $this->monitorDb()->select("SHOW STATUS WHERE Variable_name IN ('Threads_connected','Max_used_connections')");
                $vars = $this->monitorDb()->select("SHOW VARIABLES WHERE Variable_name = 'max_connections'");

                $active = null;
                foreach ($status as $row) {
                    if ($row->Variable_name === 'Threads_connected') {
                        $active = (int) $row->Value;
                    }
                }
                $max = isset($vars[0]) ? (int) $vars[0]->Value : null;
                $usedPct = ($active !== null && $max) ? round($active / $max * 100, 2) : null;

                return ['active' => $active, 'max' => $max, 'used_pct' => $usedPct];
            }

            if ($driver === 'pgsql') {
                $active = $this->monitorDb()->selectOne("SELECT COUNT(*) AS cnt FROM pg_stat_activity WHERE state = 'active'");
                $max = $this->monitorDb()->selectOne("SELECT setting FROM pg_settings WHERE name = 'max_connections'");

                $activeCount = $active ? (int) $active->cnt : null;
                $maxCount = $max ? (int) $max->setting : null;
                $usedPct = ($activeCount !== null && $maxCount) ? round($activeCount / $maxCount * 100, 2) : null;

                return ['active' => $activeCount, 'max' => $maxCount, 'used_pct' => $usedPct];
            }

            if ($driver === 'sqlsrv') {
                try {
                    $row = $this->monitorDb()->selectOne('SELECT COUNT(*) AS cnt FROM sys.dm_exec_sessions WHERE is_user_process = 1');
                    $activeCount = $row ? (int) $row->cnt : null;
                    return ['active' => $activeCount, 'max' => null, 'used_pct' => null];
                } catch (\Throwable $e) {
                    $msg = $e->getMessage();
                    if (str_contains($msg, 'permission was denied') || str_contains($msg, 'Login failed')) {
                        return $default;
                    }
                    throw $e;
                }
            }

            return $default;
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get connection stats', $e);
            return $default;
        }
    }

    private function getDbLongRunningQueries(): ?int
    {
        try {
            $driver = $this->monitorDriver();

            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                // Exclude server threads (event scheduler, replication, binlog dump)
                // which run indefinitely and would always count as long-running.
                $row = $this->monitorDb()->selectOne(
                    "SELECT COUNT(*) AS cnt FROM information_schema.PROCESSLIST
                     WHERE TIME > 10
                       AND COMMAND NOT IN ('Sleep', 'Daemon', 'Binlog Dump', 'Binlog Dump GTID')
                       AND USER NOT IN ('system user', 'event_scheduler')"
                );
                return $row ? (int) $row->cnt : null;
            }

            if ($driver === 'pgsql') {
                $row = $this->monitorDb()->selectOne("SELECT COUNT(*) AS cnt FROM pg_stat_activity WHERE state = 'active' AND query_start < NOW() - INTERVAL '10 seconds'");
                return $row ? (int) $row->cnt : null;
            }

            if ($driver === 'sqlsrv') {
                try {
                    $row = $this->monitorDb()->selectOne('SELECT COUNT(*) AS cnt FROM sys.dm_exec_requests WHERE total_elapsed_time > 10000');
                    return $row ? (int) $row->cnt : null;
                } catch (\Throwable $e) {
                    $msg = $e->getMessage();
                    if (str_contains($msg, 'permission was denied') || str_contains($msg, 'Login failed')) {
                        return null;
                    }
                    throw $e;
                }
            }

            return null;
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get long-running query count', $e);
            return null;
        }
    }

    private function getDbDeadlockCount(): ?int
    {
        try {
            $driver = $this->monitorDriver();

            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                $row = $this->monitorDb()->selectOne("SHOW GLOBAL STATUS LIKE 'Innodb_deadlocks'");
                return $row ? (int) $row->Value : null;
            }

            if ($driver === 'pgsql') {
                $row = $this->monitorDb()->selectOne('SELECT SUM(deadlocks) AS cnt FROM pg_stat_database');
                return $row ? (int) $row->cnt : null;
            }

            return null;
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get deadlock count', $e);
            return null;
        }
    }

    private function getDbBufferPoolHitRatio(): ?float
    {
        try {
            $driver = $this->monitorDriver();

            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                $rows = $this->monitorDb()->select("SHOW GLOBAL STATUS WHERE Variable_name IN ('Innodb_buffer_pool_read_requests','Innodb_buffer_pool_reads')");
                $stats = [];
                foreach ($rows as $row) {
                    $stats[$row->Variable_name] = (float) $row->Value;
                }
                $requests = $stats['Innodb_buffer_pool_read_requests'] ?? 0;
                $diskReads = $stats['Innodb_buffer_pool_reads'] ?? 0;
                if ($requests === 0.0) return null;
                return round((($requests - $diskReads) / $requests) * 100, 2);
            }

            if ($driver === 'pgsql') {
                $row = $this->monitorDb()->selectOne('SELECT SUM(heap_blks_hit) AS hits, SUM(heap_blks_read) AS reads FROM pg_statio_user_tables');
                if (!$row) return null;
                $hits = (float) $row->hits;
                $reads = (float) $row->reads;
                $total = $hits + $reads;
                return $total > 0 ? round(($hits / $total) * 100, 2) : null;
            }

            return null;
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get buffer pool hit ratio', $e);
            return null;
        }
    }

    private function getDbReplicationLag(): ?float
    {
        try {
            $driver = $this->monitorDriver();

            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                // SHOW REPLICA STATUS: MySQL 8.0.22+ / MariaDB 10.5.1+.
                // SHOW SLAVE STATUS: older servers (removed in MySQL 8.4).
                $rows = [];
                foreach (['SHOW REPLICA STATUS', 'SHOW SLAVE STATUS'] as $statement) {
                    try {
                        $rows = $this->monitorDb()->select($statement);
                        break;
                    } catch (\Throwable $e) {
                        // Not supported by this server version; try the next statement
                    }
                }
                if (empty($rows)) return null;
                $lag = $rows[0]->Seconds_Behind_Source ?? $rows[0]->Seconds_Behind_Master ?? null;
                return $lag !== null ? (float) $lag : null;
            }

            if ($driver === 'pgsql') {
                $row = $this->monitorDb()->selectOne("SELECT EXTRACT(EPOCH FROM (now() - pg_last_xact_replay_timestamp())) AS lag");
                if (!$row || $row->lag === null) return null;
                return round((float) $row->lag, 2);
            }

            return null;
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get replication lag', $e);
            return null;
        }
    }

    private function getDbSizeMb(): ?float
    {
        try {
            $driver = $this->monitorDriver();
            $dbName = $this->appDatabaseName();

            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                $row = $this->monitorDb()->selectOne(
                    "SELECT ROUND(SUM(data_length + index_length) / 1024 / 1024, 2) AS size_mb
                     FROM information_schema.tables WHERE table_schema = ?",
                    [$dbName]
                );
                return $row && $row->size_mb !== null ? (float) $row->size_mb : null;
            }

            if ($driver === 'pgsql') {
                $row = $this->monitorDb()->selectOne('SELECT ROUND(pg_database_size(current_database()) / 1024.0 / 1024.0, 2) AS size_mb');
                return $row ? (float) $row->size_mb : null;
            }

            if ($driver === 'sqlsrv') {
                try {
                    $row = $this->monitorDb()->selectOne(
                        "SELECT ROUND(SUM(size) * 8.0 / 1024, 2) AS size_mb FROM sys.database_files WHERE type_desc = 'ROWS'"
                    );
                    return $row ? (float) $row->size_mb : null;
                } catch (\Throwable $e) {
                    return null;
                }
            }

            return null;
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get database size', $e);
            return null;
        }
    }

    private function getDbDeadTuples(): ?int
    {
        try {
            $driver = $this->monitorDriver();

            if ($driver !== 'pgsql') return null;

            $row = $this->monitorDb()->selectOne('SELECT SUM(n_dead_tup) AS cnt FROM pg_stat_user_tables');
            return $row ? (int) $row->cnt : null;
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get dead tuple count', $e);
            return null;
        }
    }

    private function getDbAbortedConnections(): ?int
    {
        try {
            $driver = $this->monitorDriver();

            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                $row = $this->monitorDb()->selectOne("SHOW GLOBAL STATUS LIKE 'Aborted_connects'");
                return $row ? (int) $row->Value : null;
            }

            return null;
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get aborted connections', $e);
            return null;
        }
    }

    private function getDbSlowQueryCount(): ?int
    {
        try {
            $driver = $this->monitorDriver();

            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                $row = $this->monitorDb()->selectOne("SHOW GLOBAL STATUS LIKE 'Slow_queries'");
                return $row ? (int) $row->Value : null;
            }

            if ($driver === 'pgsql') {
                $row = $this->monitorDb()->selectOne(
                    "SELECT COUNT(*) AS cnt FROM pg_stat_statements WHERE mean_exec_time > 1000"
                );
                return $row ? (int) $row->cnt : null;
            }

            return null;
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get slow query count', $e);
            return null;
        }
    }

    private function getDbWaitingQueries(): ?int
    {
        try {
            $driver = $this->monitorDriver();

            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                // Exclude server threads, e.g. the event scheduler's permanent
                // "Waiting on empty queue" state and replication I/O waits.
                $row = $this->monitorDb()->selectOne(
                    "SELECT COUNT(*) AS cnt FROM information_schema.PROCESSLIST
                     WHERE STATE != '' AND STATE != 'Sleep' AND STATE LIKE '%wait%'
                       AND COMMAND NOT IN ('Sleep', 'Daemon', 'Binlog Dump', 'Binlog Dump GTID')
                       AND USER NOT IN ('system user', 'event_scheduler')"
                );
                return $row ? (int) $row->cnt : null;
            }

            if ($driver === 'pgsql') {
                $row = $this->monitorDb()->selectOne("SELECT COUNT(*) AS cnt FROM pg_stat_activity WHERE wait_event IS NOT NULL AND state = 'active'");
                return $row ? (int) $row->cnt : null;
            }

            if ($driver === 'sqlsrv') {
                try {
                    $row = $this->monitorDb()->selectOne('SELECT COUNT(*) AS cnt FROM sys.dm_exec_requests WHERE blocking_session_id > 0');
                    return $row ? (int) $row->cnt : null;
                } catch (\Throwable $e) {
                    return null;
                }
            }

            return null;
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get waiting query count', $e);
            return null;
        }
    }

    private function getDbLargestTables(): array
    {
        try {
            $driver = $this->monitorDriver();
            $dbName = $this->appDatabaseName();

            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                $rows = $this->monitorDb()->select(
                    "SELECT table_name AS table_name, ROUND((data_length + index_length) / 1024 / 1024, 2) AS size_mb
                     FROM information_schema.tables
                     WHERE table_schema = ?
                     ORDER BY size_mb DESC LIMIT 5",
                    [$dbName]
                );
                return array_map(fn($r) => ['table' => $r->table_name, 'size_mb' => (float) $r->size_mb], $rows);
            }

            if ($driver === 'pgsql') {
                $rows = $this->monitorDb()->select(
                    "SELECT relname AS table_name, ROUND(pg_total_relation_size(relid) / 1024.0 / 1024.0, 2) AS size_mb
                     FROM pg_stat_user_tables
                     ORDER BY pg_total_relation_size(relid) DESC LIMIT 5"
                );
                return array_map(fn($r) => ['table' => $r->table_name, 'size_mb' => (float) $r->size_mb], $rows);
            }

            if ($driver === 'sqlsrv') {
                try {
                    $rows = $this->monitorDb()->select(
                        "SELECT TOP 5 t.name AS table_name,
                            ROUND((SUM(a.total_pages) * 8) / 1024.0, 2) AS size_mb
                         FROM sys.tables t
                         INNER JOIN sys.indexes i ON t.object_id = i.object_id
                         INNER JOIN sys.partitions p ON i.object_id = p.object_id AND i.index_id = p.index_id
                         INNER JOIN sys.allocation_units a ON p.partition_id = a.container_id
                         GROUP BY t.name ORDER BY size_mb DESC"
                    );
                    return array_map(fn($r) => ['table' => $r->table_name, 'size_mb' => (float) $r->size_mb], $rows);
                } catch (\Throwable $e) {
                    return [];
                }
            }

            return [];
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get largest tables', $e);
            return [];
        }
    }

    private function getDbAutovacuumStaleness(): ?int
    {
        try {
            $driver = $this->monitorDriver();

            if ($driver !== 'pgsql') return null;

            $row = $this->monitorDb()->selectOne(
                "SELECT EXTRACT(EPOCH FROM (NOW() - MIN(GREATEST(last_autovacuum, last_autoanalyze))))::int AS staleness
                 FROM pg_stat_user_tables
                 WHERE last_autovacuum IS NOT NULL OR last_autoanalyze IS NOT NULL"
            );

            return $row && $row->staleness !== null ? (int) $row->staleness : null;
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get autovacuum staleness', $e);
            return null;
        }
    }

    private function getDbRowLockWaits(): array
    {
        $default = ['count' => null, 'avg_ms' => null];
        try {
            $driver = $this->monitorDriver();

            if (!in_array($driver, ['mysql', 'mariadb'], true)) return $default;

            $rows = $this->monitorDb()->select("SHOW GLOBAL STATUS WHERE Variable_name IN ('Innodb_row_lock_waits','Innodb_row_lock_time_avg')");
            $stats = [];
            foreach ($rows as $row) {
                $stats[$row->Variable_name] = $row->Value;
            }

            return [
                'count' => isset($stats['Innodb_row_lock_waits']) ? (int) $stats['Innodb_row_lock_waits'] : null,
                'avg_ms' => isset($stats['Innodb_row_lock_time_avg']) ? (float) $stats['Innodb_row_lock_time_avg'] : null,
            ];
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get row lock waits', $e);
            return $default;
        }
    }

    private function getDbUndoHistoryLength(): ?int
    {
        try {
            $driver = $this->monitorDriver();

            if (!in_array($driver, ['mysql', 'mariadb'], true)) return null;

            $rows = $this->monitorDb()->select('SHOW ENGINE INNODB STATUS');
            if (empty($rows)) return null;

            $status = $rows[0]->Status ?? '';
            if (preg_match('/History list length\s+(\d+)/i', $status, $m)) {
                return (int) $m[1];
            }

            return null;
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get undo history length', $e);
            return null;
        }
    }

    private function getDbPageLifeExpectancy(): ?int
    {
        try {
            $driver = $this->monitorDriver();

            if ($driver !== 'sqlsrv') return null;

            $row = $this->monitorDb()->selectOne(
                "SELECT cntr_value FROM sys.dm_os_performance_counters
                 WHERE counter_name = 'Page life expectancy'
                 AND object_name LIKE '%Buffer Manager%'"
            );

            return $row ? (int) $row->cntr_value : null;
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get page life expectancy', $e);
            return null;
        }
    }

    private function getDbUnusedIndexCount(): ?int
    {
        try {
            $driver = $this->monitorDriver();

            if ($driver === 'pgsql') {
                $row = $this->monitorDb()->selectOne(
                    "SELECT COUNT(*) AS cnt FROM pg_stat_user_indexes
                     WHERE idx_scan = 0 AND indexrelname NOT LIKE '%pkey%'"
                );
                return $row ? (int) $row->cnt : null;
            }

            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                $dbName = $this->appDatabaseName();
                $row = $this->monitorDb()->selectOne(
                    "SELECT COUNT(*) AS cnt FROM sys.schema_unused_indexes
                     WHERE object_schema = ?",
                    [$dbName]
                );
                return $row ? (int) $row->cnt : null;
            }

            return null;
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get unused index count', $e);
            return null;
        }
    }

    private function getDbOldestOpenTransactionAge(): ?int
    {
        try {
            $driver = $this->monitorDriver();

            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                $row = $this->monitorDb()->selectOne(
                    "SELECT TIMESTAMPDIFF(SECOND, MIN(trx_started), NOW()) AS age FROM information_schema.INNODB_TRX"
                );
                return $row && $row->age !== null ? (int) $row->age : null;
            }

            if ($driver === 'pgsql') {
                $row = $this->monitorDb()->selectOne(
                    "SELECT EXTRACT(EPOCH FROM (NOW() - MIN(xact_start)))::int AS age
                     FROM pg_stat_activity
                     WHERE xact_start IS NOT NULL AND state != 'idle'"
                );
                return $row && $row->age !== null ? (int) $row->age : null;
            }

            if ($driver === 'sqlsrv') {
                try {
                    $row = $this->monitorDb()->selectOne(
                        "SELECT MAX(DATEDIFF(SECOND, transaction_begin_time, GETDATE())) AS age
                         FROM sys.dm_tran_active_transactions"
                    );
                    return $row && $row->age !== null ? (int) $row->age : null;
                } catch (\Throwable $e) {
                    return null;
                }
            }

            return null;
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get oldest open transaction age', $e);
            return null;
        }
    }

    private function getDbTmpTableDiskRatio(): ?float
    {
        try {
            $driver = $this->monitorDriver();

            if (!in_array($driver, ['mysql', 'mariadb'], true)) return null;

            $rows = $this->monitorDb()->select("SHOW GLOBAL STATUS WHERE Variable_name IN ('Created_tmp_disk_tables','Created_tmp_tables')");
            $stats = [];
            foreach ($rows as $row) {
                $stats[$row->Variable_name] = (int) $row->Value;
            }

            $total = $stats['Created_tmp_tables'] ?? 0;
            $disk = $stats['Created_tmp_disk_tables'] ?? 0;

            return $total > 0 ? round(($disk / $total) * 100, 2) : null;
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get tmp table disk ratio', $e);
            return null;
        }
    }

    private function getDbFullTableScanRate(): ?int
    {
        try {
            $driver = $this->monitorDriver();

            if (!in_array($driver, ['mysql', 'mariadb'], true)) return null;

            $rows = $this->monitorDb()->select("SHOW GLOBAL STATUS WHERE Variable_name IN ('Select_scan','Select_full_join')");
            $total = 0;
            foreach ($rows as $row) {
                $total += (int) $row->Value;
            }

            return $total;
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get full table scan rate', $e);
            return null;
        }
    }

    private function getDbTableFragmentationMb(): ?float
    {
        try {
            $driver = $this->monitorDriver();

            if (!in_array($driver, ['mysql', 'mariadb'], true)) return null;

            $dbName = $this->appDatabaseName();
            $row = $this->monitorDb()->selectOne(
                "SELECT ROUND(SUM(DATA_FREE) / 1024 / 1024, 2) AS fragmented_mb
                 FROM information_schema.tables
                 WHERE table_schema = ? AND DATA_FREE > 0",
                [$dbName]
            );

            return $row && $row->fragmented_mb !== null ? (float) $row->fragmented_mb : 0.0;
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get table fragmentation', $e);
            return null;
        }
    }

    private function pgServerVersionNum(): int
    {
        $row = $this->monitorDb()->selectOne("SELECT current_setting('server_version_num')::int AS version_num");
        return $row ? (int) $row->version_num : 0;
    }

    private function getDbBgwriterBackendWrites(): ?int
    {
        try {
            $driver = $this->monitorDriver();

            if ($driver !== 'pgsql') return null;

            // PostgreSQL 17 removed buffers_backend from pg_stat_bgwriter;
            // backend writes are now reported per backend type in pg_stat_io.
            $row = $this->pgServerVersionNum() >= 170000
                ? $this->monitorDb()->selectOne("SELECT COALESCE(SUM(writes), 0) AS buffers_backend FROM pg_stat_io WHERE backend_type = 'client backend'")
                : $this->monitorDb()->selectOne('SELECT buffers_backend FROM pg_stat_bgwriter');
            return $row ? (int) $row->buffers_backend : null;
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get bgwriter backend writes', $e);
            return null;
        }
    }

    private function getDbMssqlBufferCacheHitRatio(): ?float
    {
        try {
            $driver = $this->monitorDriver();

            if ($driver !== 'sqlsrv') return null;

            $rows = $this->monitorDb()->select(
                "SELECT counter_name, cntr_value FROM sys.dm_os_performance_counters
                 WHERE counter_name IN ('Buffer cache hit ratio','Buffer cache hit ratio base')
                 AND object_name LIKE '%Buffer Manager%'"
            );

            $values = [];
            foreach ($rows as $row) {
                $values[trim($row->counter_name)] = (float) $row->cntr_value;
            }

            $base = $values['Buffer cache hit ratio base'] ?? 0;
            $hit  = $values['Buffer cache hit ratio'] ?? null;

            if ($hit === null || $base == 0) return null;
            return round(($hit / $base) * 100, 2);
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get MSSQL buffer cache hit ratio', $e);
            return null;
        }
    }

    private function getDbMssqlBatchRequestsPerSec(): ?int
    {
        try {
            $driver = $this->monitorDriver();

            if ($driver !== 'sqlsrv') return null;

            $row = $this->monitorDb()->selectOne(
                "SELECT cntr_value FROM sys.dm_os_performance_counters
                 WHERE counter_name = 'Batch Requests/sec'
                 AND object_name LIKE '%SQL Statistics%'"
            );

            return $row ? (int) $row->cntr_value : null;
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get MSSQL batch requests/sec', $e);
            return null;
        }
    }

    private function getDbMssqlTempdbUsageMb(): ?float
    {
        try {
            $driver = $this->monitorDriver();

            if ($driver !== 'sqlsrv') return null;

            $row = $this->monitorDb()->selectOne(
                "SELECT ROUND(SUM(version_store_reserved_page_count
                    + internal_object_reserved_page_count + user_object_reserved_page_count) * 8.0 / 1024, 2) AS used_mb
                 FROM tempdb.sys.dm_db_file_space_usage"
            );

            return $row && $row->used_mb !== null ? (float) $row->used_mb : null;
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get tempdb usage', $e);
            return null;
        }
    }

    private function getDbBinlogDiskUsageMb(): ?float
    {
        try {
            $driver = $this->monitorDriver();

            if (!in_array($driver, ['mysql', 'mariadb'], true)) return null;

            $rows = $this->monitorDb()->select('SHOW BINARY LOGS');
            if (empty($rows)) return null;

            $totalBytes = array_sum(array_map(fn($r) => (int) ($r->File_size ?? $r->{'File_size'} ?? 0), $rows));
            return round($totalBytes / 1024 / 1024, 2);
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function getDbThreadCacheHitRatio(): ?float
    {
        try {
            $driver = $this->monitorDriver();

            if (!in_array($driver, ['mysql', 'mariadb'], true)) return null;

            $rows = $this->monitorDb()->select("SHOW GLOBAL STATUS WHERE Variable_name IN ('Connections','Threads_created')");
            $stats = [];
            foreach ($rows as $row) {
                $stats[$row->Variable_name] = (int) $row->Value;
            }

            $connections = $stats['Connections'] ?? 0;
            $created = $stats['Threads_created'] ?? 0;

            return $connections > 0 ? round((1 - $created / $connections) * 100, 2) : null;
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get thread cache hit ratio', $e);
            return null;
        }
    }

    private function getDbTablesWithoutPrimaryKey(): ?int
    {
        try {
            $driver = $this->monitorDriver();
            $dbName = $this->appDatabaseName();

            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                $row = $this->monitorDb()->selectOne(
                    "SELECT COUNT(*) AS cnt
                     FROM information_schema.tables t
                     LEFT JOIN information_schema.table_constraints c
                         ON t.table_schema = c.table_schema
                         AND t.table_name = c.table_name
                         AND c.constraint_type = 'PRIMARY KEY'
                     WHERE t.table_schema = ?
                       AND t.table_type = 'BASE TABLE'
                       AND c.constraint_name IS NULL",
                    [$dbName]
                );
                return $row ? (int) $row->cnt : null;
            }

            if ($driver === 'pgsql') {
                $row = $this->monitorDb()->selectOne(
                    "SELECT COUNT(*) AS cnt
                     FROM information_schema.tables t
                     LEFT JOIN information_schema.table_constraints c
                         ON t.table_schema = c.table_schema
                         AND t.table_name = c.table_name
                         AND c.constraint_type = 'PRIMARY KEY'
                     WHERE t.table_schema = 'public'
                       AND t.table_type = 'BASE TABLE'
                       AND c.constraint_name IS NULL"
                );
                return $row ? (int) $row->cnt : null;
            }

            return null;
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get tables without PK count', $e);
            return null;
        }
    }

    private function getDbIdleInTransactionConnections(): ?int
    {
        try {
            $driver = $this->monitorDriver();

            if ($driver !== 'pgsql') return null;

            $row = $this->monitorDb()->selectOne(
                "SELECT COUNT(*) AS cnt FROM pg_stat_activity WHERE state = 'idle in transaction'"
            );
            return $row ? (int) $row->cnt : null;
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get idle-in-transaction connections', $e);
            return null;
        }
    }

    private function getDbReplicationSlotWalRetentionMb(): ?float
    {
        try {
            $driver = $this->monitorDriver();

            if ($driver !== 'pgsql') return null;

            $row = $this->monitorDb()->selectOne(
                "SELECT ROUND(SUM(pg_wal_lsn_diff(pg_current_wal_lsn(), restart_lsn)) / 1024.0 / 1024.0, 2) AS retained_mb
                 FROM pg_replication_slots"
            );
            return $row && $row->retained_mb !== null ? (float) $row->retained_mb : null;
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get replication slot WAL retention', $e);
            return null;
        }
    }

    private function getDbForcedCheckpointRatio(): ?float
    {
        try {
            $driver = $this->monitorDriver();

            if ($driver !== 'pgsql') return null;

            // PostgreSQL 17 moved checkpoint counters to pg_stat_checkpointer
            $row = $this->pgServerVersionNum() >= 170000
                ? $this->monitorDb()->selectOne('SELECT num_timed AS checkpoints_timed, num_requested AS checkpoints_req FROM pg_stat_checkpointer')
                : $this->monitorDb()->selectOne('SELECT checkpoints_timed, checkpoints_req FROM pg_stat_bgwriter');
            if (!$row) return null;

            $timed = (int) $row->checkpoints_timed;
            $req   = (int) $row->checkpoints_req;
            $total = $timed + $req;

            return $total > 0 ? round(($req / $total) * 100, 2) : null;
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get forced checkpoint ratio', $e);
            return null;
        }
    }

    /**
     * null when unsupported or failed, [] when no index is fragmented, so a
     * healthy result can be cached without caching a failure.
     */
    private function getDbMssqlFragmentedIndexes(): ?array
    {
        try {
            $driver = $this->monitorDriver();

            if ($driver !== 'sqlsrv') return null;

            $rows = $this->monitorDb()->select(
                "SELECT TOP 5
                     OBJECT_NAME(s.object_id) AS table_name,
                     i.name AS index_name,
                     ROUND(s.avg_fragmentation_in_percent, 1) AS fragmentation_pct
                 FROM sys.dm_db_index_physical_stats(DB_ID(), NULL, NULL, NULL, 'LIMITED') s
                 INNER JOIN sys.indexes i ON s.object_id = i.object_id AND s.index_id = i.index_id
                 WHERE s.avg_fragmentation_in_percent > 30
                   AND s.page_count > 100
                 ORDER BY s.avg_fragmentation_in_percent DESC"
            );

            return array_map(fn($r) => [
                'table' => $r->table_name,
                'index' => $r->index_name,
                'fragmentation_pct' => (float) $r->fragmentation_pct,
            ], $rows);
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get fragmented indexes', $e);
            return null;
        }
    }

    private function getDbMssqlSqlCompilationsPerSec(): ?int
    {
        try {
            $driver = $this->monitorDriver();

            if ($driver !== 'sqlsrv') return null;

            $row = $this->monitorDb()->selectOne(
                "SELECT cntr_value FROM sys.dm_os_performance_counters
                 WHERE counter_name = 'SQL Compilations/sec'
                 AND object_name LIKE '%SQL Statistics%'"
            );
            return $row ? (int) $row->cntr_value : null;
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get SQL compilations/sec', $e);
            return null;
        }
    }

    private function getCacheStats(): array
    {
        try {
            $cache = app('cache');
            $store = $cache->getStore();

            $stats = [
                'driver' => config('cache.default'),
                'size' => 0,
                'hits' => 0,
                'misses' => 0,
            ];

            if ($store instanceof \Illuminate\Cache\RedisStore) {
                try {
                    $redis = $store->connection();
                    $info = $redis->info();
                    // phpredis returns a flat array; predis groups fields by section
                    $stats['hits'] = (int) ($info['keyspace_hits'] ?? $info['Stats']['keyspace_hits'] ?? 0);
                    $stats['misses'] = (int) ($info['keyspace_misses'] ?? $info['Stats']['keyspace_misses'] ?? 0);
                    // DBSIZE counts keys in the database the cache connection has
                    // selected (REDIS_CACHE_DB, usually 1), for phpredis and predis alike.
                    $stats['size'] = (int) $redis->dbsize();
                } catch (\Throwable $e) {
                    // Redis stats not available
                }
            }

            return $stats;
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get cache stats', $e);
            return ['driver' => 'unknown', 'size' => 0, 'hits' => 0, 'misses' => 0];
        }
    }

    private function getAvgResponseTime(): float
    {
        try {
            if (!Schema::hasTable('request_logs')) {
                return 0;
            }

            return round(DB::table('request_logs')
                ->where('created_at', '>=', now()->subHour())
                ->avg('response_time') ?? 0, 2);
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get average response time', $e);
            return 0;
        }
    }

    private function getSSLCertificateExpiry(): ?int
    {
        try {
            $parts = parse_url((string) config('app.url'));
            $url = $parts['host'] ?? null;
            if (!$url) return null;

            // Plain HTTP sites have no certificate to check
            if (strtolower($parts['scheme'] ?? 'https') === 'http') return null;
            $port = $parts['port'] ?? 443;

            // Capture the certificate without verifying it, so an expired or
            // self-signed certificate is still read and reported.
            $context = stream_context_create([
                "ssl" => [
                    "capture_peer_cert" => true,
                    "verify_peer" => false,
                    "verify_peer_name" => false,
                    "allow_self_signed" => true,
                    "SNI_enabled" => true,
                    "peer_name" => $url,
                ]
            ]);

            $fp = @stream_socket_client("ssl://{$url}:{$port}", $errno, $errstr, 10, STREAM_CLIENT_CONNECT, $context);
            if (!$fp) return null;

            $params = stream_context_get_params($fp);
            $cert = $params['options']['ssl']['peer_certificate'] ?? null;
            if (!$cert) return null;

            $certInfo = openssl_x509_parse($cert);
            if (!$certInfo || !isset($certInfo['validTo_time_t'])) return null;

            return $certInfo['validTo_time_t'] - time();
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to check SSL certificate', $e);
            return null;
        }
    }

    private function checkFilePermissions(): array
    {
        try {
            $criticalFiles = [
                '.env' => base_path('.env'),
                'storage' => storage_path(),
                'bootstrap/cache' => base_path('bootstrap/cache'),
            ];

            $results = [];
            foreach ($criticalFiles as $name => $path) {
                if (file_exists($path)) {
                    $results[$name] = [
                        'exists' => true,
                        'writable' => is_writable($path),
                        'readable' => is_readable($path),
                    ];
                } else {
                    $results[$name] = ['exists' => false];
                }
            }
            return $results;
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to check file permissions', $e);
            return [];
        }
    }

    /**
     * Whether the application is down via `php artisan down`; null if unknown.
     */
    private function isInMaintenanceMode(): ?bool
    {
        try {
            return app()->isDownForMaintenance();
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to check maintenance mode', $e);
            return null;
        }
    }

    private function getLogSizes(): array
    {
        try {
            $logPath = storage_path('logs');
            if (!is_dir($logPath)) return [];

            $logs = glob($logPath . '/*.log');
            $sizes = [];

            foreach ($logs as $log) {
                $sizes[basename($log)] = filesize($log);
            }

            return $sizes;
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get log sizes', $e);
            return [];
        }
    }

    private function getActiveSessions(): int
    {
        try {
            $driver = config('session.driver');

            if ($driver === 'database' && Schema::hasTable('sessions')) {
                return DB::table('sessions')
                    ->where('last_activity', '>=', now()->subMinutes(30)->timestamp)
                    ->count();
            } elseif ($driver === 'redis') {
                return 0;
            } elseif ($driver === 'file') {
                $sessionPath = config('session.files') ?: session_save_path() ?: sys_get_temp_dir() . '/sessions';
                if (!is_dir($sessionPath)) return 0;

                // Laravel names session files by the bare session ID (no prefix);
                // glob('*') skips dotfiles such as .gitignore.
                $files = glob($sessionPath . '/*') ?: [];
                $active = 0;
                foreach ($files as $file) {
                    if (is_file($file) && filemtime($file) >= time() - 1800) {
                        $active++;
                    }
                }
                return $active;
            }

            return 0;
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get active sessions', $e);
            return 0;
        }
    }
}
