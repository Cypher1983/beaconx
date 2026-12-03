<?php

namespace WatchTowerX\BeaconX\Metrics\Database;

/**
 * Storage: database size, largest tables, table fragmentation, tables without a primary key and binary log disk usage.
 */
class StorageMetrics extends MetricGroup
{
    public function getDbSizeMb(): ?float
    {
        try {
            $driver = $this->connections->monitorDriver();
            $dbName = $this->connections->appDatabaseName();

            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                $row = $this->connections->monitorDb()->selectOne(
                    "SELECT ROUND(SUM(data_length + index_length) / 1024 / 1024, 2) AS size_mb
                     FROM information_schema.tables WHERE table_schema = ?",
                    [$dbName]
                );
                return $row && $row->size_mb !== null ? (float) $row->size_mb : null;
            }

            if ($driver === 'pgsql') {
                $row = $this->connections->monitorDb()->selectOne('SELECT ROUND(pg_database_size(current_database()) / 1024.0 / 1024.0, 2) AS size_mb');
                return $row ? (float) $row->size_mb : null;
            }

            if ($driver === 'sqlsrv') {
                try {
                    $row = $this->connections->monitorDb()->selectOne(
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

    public function getDbLargestTables(): array
    {
        try {
            $driver = $this->connections->monitorDriver();
            $dbName = $this->connections->appDatabaseName();

            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                $rows = $this->connections->monitorDb()->select(
                    "SELECT table_name AS table_name, ROUND((data_length + index_length) / 1024 / 1024, 2) AS size_mb
                     FROM information_schema.tables
                     WHERE table_schema = ?
                     ORDER BY size_mb DESC LIMIT 5",
                    [$dbName]
                );
                return array_map(fn($r) => ['table' => $r->table_name, 'size_mb' => (float) $r->size_mb], $rows);
            }

            if ($driver === 'pgsql') {
                $rows = $this->connections->monitorDb()->select(
                    "SELECT relname AS table_name, ROUND(pg_total_relation_size(relid) / 1024.0 / 1024.0, 2) AS size_mb
                     FROM pg_stat_user_tables
                     ORDER BY pg_total_relation_size(relid) DESC LIMIT 5"
                );
                return array_map(fn($r) => ['table' => $r->table_name, 'size_mb' => (float) $r->size_mb], $rows);
            }

            if ($driver === 'sqlsrv') {
                try {
                    $rows = $this->connections->monitorDb()->select(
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

    public function getDbTableFragmentationMb(): ?float
    {
        try {
            $driver = $this->connections->monitorDriver();

            if (!in_array($driver, ['mysql', 'mariadb'], true)) return null;

            $dbName = $this->connections->appDatabaseName();
            $row = $this->connections->monitorDb()->selectOne(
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

    public function getDbTablesWithoutPrimaryKey(): ?int
    {
        try {
            $driver = $this->connections->monitorDriver();
            $dbName = $this->connections->appDatabaseName();

            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                $row = $this->connections->monitorDb()->selectOne(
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
                $row = $this->connections->monitorDb()->selectOne(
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

    public function getDbBinlogDiskUsageMb(): ?float
    {
        try {
            $driver = $this->connections->monitorDriver();

            if (!in_array($driver, ['mysql', 'mariadb'], true)) return null;

            $rows = $this->connections->monitorDb()->select('SHOW BINARY LOGS');
            if (empty($rows)) return null;

            $totalBytes = array_sum(array_map(fn($r) => (int) ($r->File_size ?? $r->{'File_size'} ?? 0), $rows));
            return round($totalBytes / 1024 / 1024, 2);
        } catch (\Throwable $e) {
            return null;
        }
    }
}
