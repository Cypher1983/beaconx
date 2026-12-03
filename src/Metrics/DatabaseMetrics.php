<?php

namespace WatchTowerX\BeaconX\Metrics;

use Illuminate\Support\Facades\Cache;
use WatchTowerX\BeaconX\Database\MonitorConnections;
use WatchTowerX\BeaconX\Metrics\Database\BufferIndexMetrics;
use WatchTowerX\BeaconX\Metrics\Database\ConnectionActivityMetrics;
use WatchTowerX\BeaconX\Metrics\Database\ReplicationPostgresMetrics;
use WatchTowerX\BeaconX\Metrics\Database\SqlServerCounterMetrics;
use WatchTowerX\BeaconX\Metrics\Database\StorageMetrics;
use WatchTowerX\BeaconX\Metrics\Database\TransactionLockMetrics;

/**
 * Database health: a connectivity check on the application's connection, then
 * server metrics on the monitoring connection. Schema-wide metrics are cached
 * between runs (beacon.heavy_metrics_ttl).
 */
class DatabaseMetrics
{
    private ConnectionActivityMetrics $activity;

    private TransactionLockMetrics $locks;

    private StorageMetrics $storage;

    private BufferIndexMetrics $bufferIndex;

    private ReplicationPostgresMetrics $replication;

    private SqlServerCounterMetrics $sqlServer;

    public function __construct(private MonitorConnections $connections)
    {
        $this->activity = new ConnectionActivityMetrics($connections);
        $this->locks = new TransactionLockMetrics($connections);
        $this->storage = new StorageMetrics($connections);
        $this->bufferIndex = new BufferIndexMetrics($connections);
        $this->replication = new ReplicationPostgresMetrics($connections);
        $this->sqlServer = new SqlServerCounterMetrics($connections);
    }

    public function collect(): array
    {
        try {
            $db = $this->connections->appDb();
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

            $locks = $this->locks->getDatabaseLockCount();
            $connections = $this->activity->getDbConnectionStats();
            $longRunning = $this->activity->getDbLongRunningQueries();
            $deadlocks = $this->locks->getDbDeadlockCount();
            $bufferPoolHitRatio = $this->bufferIndex->getDbBufferPoolHitRatio();
            $replicationLag = $this->replication->getDbReplicationLag();
            $dbSize = $this->remember('size_mb', fn () => $this->storage->getDbSizeMb());
            $deadTuples = $this->replication->getDbDeadTuples();
            $abortedConnections = $this->activity->getDbAbortedConnections();
            $slowQueries = $this->activity->getDbSlowQueryCount();
            $waitingQueries = $this->activity->getDbWaitingQueries();
            $largestTables = $this->remember('largest_tables', fn () => $this->storage->getDbLargestTables());
            $autovacuumStaleness = $this->replication->getDbAutovacuumStaleness();
            $rowLockWaits = $this->locks->getDbRowLockWaits();
            $undoHistoryLength = $this->locks->getDbUndoHistoryLength();
            $pageLifeExpectancy = $this->bufferIndex->getDbPageLifeExpectancy();
            $unusedIndexes = $this->remember('unused_indexes', fn () => $this->bufferIndex->getDbUnusedIndexCount());
            $oldestTxnAge = $this->locks->getDbOldestOpenTransactionAge();
            $tmpDiskRatio = $this->activity->getDbTmpTableDiskRatio();
            $fullTableScans = $this->activity->getDbFullTableScanRate();
            $tableFragmentation = $this->remember('table_fragmentation_mb', fn () => $this->storage->getDbTableFragmentationMb());
            $bgwriterPressure = $this->replication->getDbBgwriterBackendWrites();
            $mssqlBufferCacheHit = $this->bufferIndex->getDbMssqlBufferCacheHitRatio();
            $mssqlBatchRequests = $this->sqlServer->getDbMssqlBatchRequestsPerSec();
            $mssqlTempdbMb = $this->sqlServer->getDbMssqlTempdbUsageMb();
            $binlogDiskMb = $this->storage->getDbBinlogDiskUsageMb();
            $threadCacheHitRatio = $this->activity->getDbThreadCacheHitRatio();
            $tablesWithoutPk = $this->remember('tables_without_pk', fn () => $this->storage->getDbTablesWithoutPrimaryKey());
            $idleInTxn = $this->activity->getDbIdleInTransactionConnections();
            $replicationSlotLag = $this->replication->getDbReplicationSlotWalRetentionMb();
            $forcedCheckpointRatio = $this->replication->getDbForcedCheckpointRatio();
            $fragmentedIndexes = $this->remember('mssql_fragmented_indexes', fn () => $this->bufferIndex->getDbMssqlFragmentedIndexes()) ?? [];
            $mssqlCompilations = $this->sqlServer->getDbMssqlSqlCompilationsPerSec();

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

        $key = 'beaconx:metric:' . $metric . ':' . md5($this->connections->monitorConnectionName() . '|' . $this->connections->appDatabaseName());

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
}
