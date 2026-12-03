<?php

namespace WatchTowerX\BeaconX\Metrics\System;

/**
 * Reads CPU usage from two snapshots of Linux's /proc/stat. Its first line
 * holds the time all CPUs together spent in each state since boot:
 *
 *   cpu  user nice system idle iowait irq softirq steal guest guest_nice
 *
 * CPU usage is the share of the time between the snapshots that was not
 * idle. Time waiting for disk I/O (iowait) counts as idle, as in top: the CPU
 * was free to run something else. guest and guest_nice are already counted
 * in user and nice, so they are left out.
 */
class ProcStat
{
    /**
     * Percentage of CPU time spent busy between the two snapshots, or null if
     * either cannot be read or no time passed.
     */
    public static function busyPercent(string $before, string $after): ?float
    {
        $start = self::cpuTimes($before);
        $end = self::cpuTimes($after);
        if ($start === null || $end === null) {
            return null;
        }

        $total = array_sum($end) - array_sum($start);
        $idle = self::idle($end) - self::idle($start);
        if ($total <= 0) {
            return null;
        }

        return round(max(0, min(100, ($total - $idle) / $total * 100)), 2);
    }

    /**
     * The aggregate "cpu" line's times, up to and including steal.
     *
     * @return list<int>|null
     */
    private static function cpuTimes(string $stat): ?array
    {
        if (!preg_match('/^cpu\s+([\d\s]+)$/m', $stat, $line)) {
            return null;
        }

        $times = array_map('intval', preg_split('/\s+/', trim($line[1])));

        return count($times) >= 4 ? array_slice($times, 0, 8) : null;
    }

    /** idle + iowait */
    private static function idle(array $times): int
    {
        return $times[3] + ($times[4] ?? 0);
    }
}
