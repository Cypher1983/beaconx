<?php

namespace WatchTowerX\BeaconX\Metrics\Database;

/**
 * The server's version, and connections and query activity: connection counts and limits, aborted connections, thread cache, long-running, waiting and slow queries, idle-in-transaction connections, full table scans and temp tables written to disk.
 */
class ConnectionActivityMetrics extends MetricGroup
{
    /** Longer than any version string a supported server reports */
    private const SERVER_VERSION_MAX_LENGTH = 100;

    /**
     * The database server's version as it reports it: "8.0.40", "10.6.28-MariaDB",
     * "16.4 (Debian 16.4-1.pgdg120+1)", "16.0.4135.4" (SQL Server), "3.45.1" (SQLite)
     */
    public function getDbServerVersion(): ?string
    {
        try {
            $sql = match ($this->connections->monitorDriver()) {
                'mysql', 'mariadb' => 'SELECT VERSION() AS v',
                'pgsql' => "SELECT current_setting('server_version') AS v",
                'sqlsrv' => "SELECT CAST(SERVERPROPERTY('ProductVersion') AS nvarchar(128)) AS v",
                'sqlite' => 'SELECT sqlite_version() AS v',
                default => null,
            };
            if ($sql === null) return null;

            $version = trim((string) ($this->connections->monitorDb()->selectOne($sql)?->v ?? ''));

            return $version === '' ? null : substr($version, 0, self::SERVER_VERSION_MAX_LENGTH);
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get database server version', $e);
            return null;
        }
    }

    public function getDbConnectionStats(): array
    {
        $default = ['active' => null, 'max' => null, 'used_pct' => null];

        try {
            $driver = $this->connections->monitorDriver();

            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                $status = $this->connections->monitorDb()->select("SHOW STATUS WHERE Variable_name IN ('Threads_connected','Max_used_connections')");
                $vars = $this->connections->monitorDb()->select("SHOW VARIABLES WHERE Variable_name = 'max_connections'");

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
                // Every client connection counts against max_connections, idle
                // ones included; background processes (autovacuum etc.) do not
                $active = $this->connections->monitorDb()->selectOne("SELECT COUNT(*) AS cnt FROM pg_stat_activity WHERE backend_type = 'client backend'");
                $max = $this->connections->monitorDb()->selectOne("SELECT setting FROM pg_settings WHERE name = 'max_connections'");

                $activeCount = $active ? (int) $active->cnt : null;
                $maxCount = $max ? (int) $max->setting : null;
                $usedPct = ($activeCount !== null && $maxCount) ? round($activeCount / $maxCount * 100, 2) : null;

                return ['active' => $activeCount, 'max' => $maxCount, 'used_pct' => $usedPct];
            }

            if ($driver === 'sqlsrv') {
                try {
                    $row = $this->connections->monitorDb()->selectOne('SELECT COUNT(*) AS cnt FROM sys.dm_exec_sessions WHERE is_user_process = 1');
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

    public function getDbAbortedConnections(): ?int
    {
        try {
            $driver = $this->connections->monitorDriver();

            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                $row = $this->connections->monitorDb()->selectOne("SHOW GLOBAL STATUS LIKE 'Aborted_connects'");
                return $row ? (int) $row->Value : null;
            }

            return null;
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get aborted connections', $e);
            return null;
        }
    }

    public function getDbThreadCacheHitRatio(): ?float
    {
        try {
            $driver = $this->connections->monitorDriver();

            if (!in_array($driver, ['mysql', 'mariadb'], true)) return null;

            $rows = $this->connections->monitorDb()->select("SHOW GLOBAL STATUS WHERE Variable_name IN ('Connections','Threads_created')");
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

    public function getDbLongRunningQueries(): ?int
    {
        try {
            $driver = $this->connections->monitorDriver();

            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                // Exclude server threads (event scheduler, replication, binlog dump)
                // which run indefinitely and would always count as long-running.
                $row = $this->connections->monitorDb()->selectOne(
                    "SELECT COUNT(*) AS cnt FROM information_schema.PROCESSLIST
                     WHERE TIME > 10
                       AND COMMAND NOT IN ('Sleep', 'Daemon', 'Binlog Dump', 'Binlog Dump GTID')
                       AND USER NOT IN ('system user', 'event_scheduler')"
                );
                return $row ? (int) $row->cnt : null;
            }

            if ($driver === 'pgsql') {
                // Client sessions only: a replication sender's query started
                // when replication did, and autovacuum workers run for long
                $row = $this->connections->monitorDb()->selectOne(
                    "SELECT COUNT(*) AS cnt FROM pg_stat_activity
                     WHERE backend_type = 'client backend' AND state = 'active'
                       AND query_start < NOW() - INTERVAL '10 seconds'"
                );
                return $row ? (int) $row->cnt : null;
            }

            if ($driver === 'sqlsrv') {
                try {
                    // User sessions only: the engine's background tasks (lazy
                    // writer, checkpoint, log writer) have run since start-up
                    $row = $this->connections->monitorDb()->selectOne(
                        'SELECT COUNT(*) AS cnt FROM sys.dm_exec_requests r
                         JOIN sys.dm_exec_sessions s ON s.session_id = r.session_id
                         WHERE s.is_user_process = 1 AND r.total_elapsed_time > 10000'
                    );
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

    public function getDbWaitingQueries(): ?int
    {
        try {
            $driver = $this->connections->monitorDriver();

            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                // Exclude server threads, e.g. the event scheduler's permanent
                // "Waiting on empty queue" state and replication I/O waits.
                $row = $this->connections->monitorDb()->selectOne(
                    "SELECT COUNT(*) AS cnt FROM information_schema.PROCESSLIST
                     WHERE STATE != '' AND STATE != 'Sleep' AND STATE LIKE '%wait%'
                       AND COMMAND NOT IN ('Sleep', 'Daemon', 'Binlog Dump', 'Binlog Dump GTID')
                       AND USER NOT IN ('system user', 'event_scheduler')"
                );
                return $row ? (int) $row->cnt : null;
            }

            if ($driver === 'pgsql') {
                // Client sessions only: a replication sender waits for WAL
                // (WalSenderMain) for as long as it runs
                $row = $this->connections->monitorDb()->selectOne(
                    "SELECT COUNT(*) AS cnt FROM pg_stat_activity
                     WHERE backend_type = 'client backend' AND wait_event IS NOT NULL AND state = 'active'"
                );
                return $row ? (int) $row->cnt : null;
            }

            if ($driver === 'sqlsrv') {
                try {
                    $row = $this->connections->monitorDb()->selectOne(
                        'SELECT COUNT(*) AS cnt FROM sys.dm_exec_requests r
                         JOIN sys.dm_exec_sessions s ON s.session_id = r.session_id
                         WHERE s.is_user_process = 1 AND r.blocking_session_id > 0'
                    );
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

    public function getDbSlowQueryCount(): ?int
    {
        try {
            $driver = $this->connections->monitorDriver();

            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                // Counted since start-up; report those since the previous report
                $row = $this->connections->monitorDb()->selectOne("SHOW GLOBAL STATUS LIKE 'Slow_queries'");
                return $this->counters->sinceLast('slow_queries', $row ? (int) $row->Value : null);
            }

            if ($driver === 'pgsql') {
                $row = $this->connections->monitorDb()->selectOne(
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

    public function getDbIdleInTransactionConnections(): ?int
    {
        try {
            $driver = $this->connections->monitorDriver();

            if ($driver !== 'pgsql') return null;

            $row = $this->connections->monitorDb()->selectOne(
                "SELECT COUNT(*) AS cnt FROM pg_stat_activity WHERE state = 'idle in transaction'"
            );
            return $row ? (int) $row->cnt : null;
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get idle-in-transaction connections', $e);
            return null;
        }
    }

    public function getDbFullTableScanRate(): ?int
    {
        try {
            $driver = $this->connections->monitorDriver();

            if (!in_array($driver, ['mysql', 'mariadb'], true)) return null;

            $rows = $this->connections->monitorDb()->select("SHOW GLOBAL STATUS WHERE Variable_name IN ('Select_scan','Select_full_join')");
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

    public function getDbTmpTableDiskRatio(): ?float
    {
        try {
            $driver = $this->connections->monitorDriver();

            if (!in_array($driver, ['mysql', 'mariadb'], true)) return null;

            $rows = $this->connections->monitorDb()->select("SHOW GLOBAL STATUS WHERE Variable_name IN ('Created_tmp_disk_tables','Created_tmp_tables')");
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
}
