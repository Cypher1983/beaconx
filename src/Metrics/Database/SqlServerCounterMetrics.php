<?php

namespace WatchTowerX\BeaconX\Metrics\Database;

/**
 * SQL Server performance counters: batch requests, SQL compilations and tempdb usage.
 */
class SqlServerCounterMetrics extends MetricGroup
{
    public function getDbMssqlBatchRequestsPerSec(): ?int
    {
        try {
            $driver = $this->connections->monitorDriver();

            if ($driver !== 'sqlsrv') return null;

            $row = $this->connections->monitorDb()->selectOne(
                "SELECT cntr_value FROM sys.dm_os_performance_counters
                 WHERE counter_name = 'Batch Requests/sec'
                 AND object_name LIKE '%SQL Statistics%'"
            );

            // Despite its name the counter is a running total; the rate is
            // its growth since the previous report
            return $this->counters->perSecond('mssql_batch_requests', $row ? (int) $row->cntr_value : null);
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get MSSQL batch requests/sec', $e);
            return null;
        }
    }

    public function getDbMssqlSqlCompilationsPerSec(): ?int
    {
        try {
            $driver = $this->connections->monitorDriver();

            if ($driver !== 'sqlsrv') return null;

            $row = $this->connections->monitorDb()->selectOne(
                "SELECT cntr_value FROM sys.dm_os_performance_counters
                 WHERE counter_name = 'SQL Compilations/sec'
                 AND object_name LIKE '%SQL Statistics%'"
            );

            // A running total, like Batch Requests/sec
            return $this->counters->perSecond('mssql_sql_compilations', $row ? (int) $row->cntr_value : null);
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get SQL compilations/sec', $e);
            return null;
        }
    }

    public function getDbMssqlTempdbUsageMb(): ?float
    {
        try {
            $driver = $this->connections->monitorDriver();

            if ($driver !== 'sqlsrv') return null;

            $row = $this->connections->monitorDb()->selectOne(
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
}
