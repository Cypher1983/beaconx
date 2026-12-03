<?php

namespace WatchTowerX\BeaconX\Metrics\Database;

/**
 * Transactions and locks: active locks, deadlocks, row lock waits, InnoDB undo history and the oldest open transaction.
 */
class TransactionLockMetrics extends MetricGroup
{
    public function getDatabaseLockCount(): ?int
    {
        try {
            $db = $this->connections->monitorDb();
            $driver = $this->connections->monitorDriver();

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

    /**
     * Deadlocks since the previous report (null on the first). Servers only
     * count them since start-up.
     */
    public function getDbDeadlockCount(): ?int
    {
        return $this->counters->sinceLast('deadlocks', $this->totalDeadlocks());
    }

    private function totalDeadlocks(): ?int
    {
        try {
            $driver = $this->connections->monitorDriver();

            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                // MariaDB has an Innodb_deadlocks status variable; MySQL only
                // counts deadlocks in INNODB_METRICS (enabled by default)
                $row = $this->connections->monitorDb()->selectOne("SHOW GLOBAL STATUS LIKE 'Innodb_deadlocks'");
                if ($row) {
                    return (int) $row->Value;
                }

                $row = $this->connections->monitorDb()->selectOne(
                    "SELECT `COUNT` AS cnt FROM information_schema.INNODB_METRICS WHERE NAME = 'lock_deadlocks' AND STATUS = 'enabled'"
                );
                return $row ? (int) $row->cnt : null;
            }

            if ($driver === 'pgsql') {
                $row = $this->connections->monitorDb()->selectOne('SELECT SUM(deadlocks) AS cnt FROM pg_stat_database');
                return $row ? (int) $row->cnt : null;
            }

            return null;
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get deadlock count', $e);
            return null;
        }
    }

    public function getDbRowLockWaits(): array
    {
        $default = ['count' => null, 'avg_ms' => null];
        try {
            $driver = $this->connections->monitorDriver();

            if (!in_array($driver, ['mysql', 'mariadb'], true)) return $default;

            $rows = $this->connections->monitorDb()->select("SHOW GLOBAL STATUS WHERE Variable_name IN ('Innodb_row_lock_waits','Innodb_row_lock_time_avg')");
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

    public function getDbUndoHistoryLength(): ?int
    {
        try {
            $driver = $this->connections->monitorDriver();

            if (!in_array($driver, ['mysql', 'mariadb'], true)) return null;

            $rows = $this->connections->monitorDb()->select('SHOW ENGINE INNODB STATUS');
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

    public function getDbOldestOpenTransactionAge(): ?int
    {
        try {
            $driver = $this->connections->monitorDriver();

            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                $row = $this->connections->monitorDb()->selectOne(
                    "SELECT TIMESTAMPDIFF(SECOND, MIN(trx_started), NOW()) AS age FROM information_schema.INNODB_TRX"
                );
                return $row && $row->age !== null ? (int) $row->age : null;
            }

            if ($driver === 'pgsql') {
                $row = $this->connections->monitorDb()->selectOne(
                    "SELECT EXTRACT(EPOCH FROM (NOW() - MIN(xact_start)))::int AS age
                     FROM pg_stat_activity
                     WHERE xact_start IS NOT NULL AND state != 'idle'"
                );
                return $row && $row->age !== null ? (int) $row->age : null;
            }

            if ($driver === 'sqlsrv') {
                try {
                    $row = $this->connections->monitorDb()->selectOne(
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
}
