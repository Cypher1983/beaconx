<?php

namespace WatchTowerX\BeaconX\Metrics\Database;

/**
 * Replication and PostgreSQL maintenance: replication lag, replication slot WAL retention, dead tuples, autovacuum staleness, backend buffer writes and forced checkpoints.
 */
class ReplicationPostgresMetrics extends MetricGroup
{
    public function getDbReplicationLag(): ?float
    {
        try {
            $driver = $this->connections->monitorDriver();

            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                // SHOW REPLICA STATUS: MySQL 8.0.22+ / MariaDB 10.5.1+.
                // SHOW SLAVE STATUS: older servers (removed in MySQL 8.4).
                $rows = [];
                foreach (['SHOW REPLICA STATUS', 'SHOW SLAVE STATUS'] as $statement) {
                    try {
                        $rows = $this->connections->monitorDb()->select($statement);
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
                $row = $this->connections->monitorDb()->selectOne("SELECT EXTRACT(EPOCH FROM (now() - pg_last_xact_replay_timestamp())) AS lag");
                if (!$row || $row->lag === null) return null;
                return round((float) $row->lag, 2);
            }

            return null;
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get replication lag', $e);
            return null;
        }
    }

    public function getDbReplicationSlotWalRetentionMb(): ?float
    {
        try {
            $driver = $this->connections->monitorDriver();

            if ($driver !== 'pgsql') return null;

            $row = $this->connections->monitorDb()->selectOne(
                "SELECT ROUND(SUM(pg_wal_lsn_diff(pg_current_wal_lsn(), restart_lsn)) / 1024.0 / 1024.0, 2) AS retained_mb
                 FROM pg_replication_slots"
            );
            return $row && $row->retained_mb !== null ? (float) $row->retained_mb : null;
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get replication slot WAL retention', $e);
            return null;
        }
    }

    public function getDbDeadTuples(): ?int
    {
        try {
            $driver = $this->connections->monitorDriver();

            if ($driver !== 'pgsql') return null;

            $row = $this->connections->monitorDb()->selectOne('SELECT SUM(n_dead_tup) AS cnt FROM pg_stat_user_tables');
            return $row ? (int) $row->cnt : null;
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get dead tuple count', $e);
            return null;
        }
    }

    public function getDbAutovacuumStaleness(): ?int
    {
        try {
            $driver = $this->connections->monitorDriver();

            if ($driver !== 'pgsql') return null;

            $row = $this->connections->monitorDb()->selectOne(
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

    public function getDbBgwriterBackendWrites(): ?int
    {
        try {
            $driver = $this->connections->monitorDriver();

            if ($driver !== 'pgsql') return null;

            // PostgreSQL 17 removed buffers_backend from pg_stat_bgwriter;
            // backend writes are now reported per backend type in pg_stat_io.
            $row = $this->pgServerVersionNum() >= 170000
                ? $this->connections->monitorDb()->selectOne("SELECT COALESCE(SUM(writes), 0) AS buffers_backend FROM pg_stat_io WHERE backend_type = 'client backend'")
                : $this->connections->monitorDb()->selectOne('SELECT buffers_backend FROM pg_stat_bgwriter');
            return $row ? (int) $row->buffers_backend : null;
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get bgwriter backend writes', $e);
            return null;
        }
    }

    public function getDbForcedCheckpointRatio(): ?float
    {
        try {
            $driver = $this->connections->monitorDriver();

            if ($driver !== 'pgsql') return null;

            // PostgreSQL 17 moved checkpoint counters to pg_stat_checkpointer
            $row = $this->pgServerVersionNum() >= 170000
                ? $this->connections->monitorDb()->selectOne('SELECT num_timed AS checkpoints_timed, num_requested AS checkpoints_req FROM pg_stat_checkpointer')
                : $this->connections->monitorDb()->selectOne('SELECT checkpoints_timed, checkpoints_req FROM pg_stat_bgwriter');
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

    private function pgServerVersionNum(): int
    {
        $row = $this->connections->monitorDb()->selectOne("SELECT current_setting('server_version_num')::int AS version_num");
        return $row ? (int) $row->version_num : 0;
    }
}
