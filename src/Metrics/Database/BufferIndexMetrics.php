<?php

namespace WatchTowerX\BeaconX\Metrics\Database;

/**
 * Buffer cache and index health: InnoDB, PostgreSQL and SQL Server buffer hit ratios, page life expectancy, unused indexes and fragmented SQL Server indexes.
 */
class BufferIndexMetrics extends MetricGroup
{
    public function getDbBufferPoolHitRatio(): ?float
    {
        try {
            $driver = $this->connections->monitorDriver();

            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                $rows = $this->connections->monitorDb()->select("SHOW GLOBAL STATUS WHERE Variable_name IN ('Innodb_buffer_pool_read_requests','Innodb_buffer_pool_reads')");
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
                $row = $this->connections->monitorDb()->selectOne('SELECT SUM(heap_blks_hit) AS hits, SUM(heap_blks_read) AS reads FROM pg_statio_user_tables');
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

    public function getDbMssqlBufferCacheHitRatio(): ?float
    {
        try {
            $driver = $this->connections->monitorDriver();

            if ($driver !== 'sqlsrv') return null;

            $rows = $this->connections->monitorDb()->select(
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

    public function getDbPageLifeExpectancy(): ?int
    {
        try {
            $driver = $this->connections->monitorDriver();

            if ($driver !== 'sqlsrv') return null;

            $row = $this->connections->monitorDb()->selectOne(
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

    public function getDbUnusedIndexCount(): ?int
    {
        try {
            $driver = $this->connections->monitorDriver();

            if ($driver === 'pgsql') {
                $row = $this->connections->monitorDb()->selectOne(
                    "SELECT COUNT(*) AS cnt FROM pg_stat_user_indexes
                     WHERE idx_scan = 0 AND indexrelname NOT LIKE '%pkey%'"
                );
                return $row ? (int) $row->cnt : null;
            }

            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                $dbName = $this->connections->appDatabaseName();
                $row = $this->connections->monitorDb()->selectOne(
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

    /**
     * null when unsupported or failed, [] when no index is fragmented, so a
     * healthy result can be cached without caching a failure.
     */
    public function getDbMssqlFragmentedIndexes(): ?array
    {
        try {
            $driver = $this->connections->monitorDriver();

            if ($driver !== 'sqlsrv') return null;

            $rows = $this->connections->monitorDb()->select(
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
}
