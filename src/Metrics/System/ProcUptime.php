<?php

namespace WatchTowerX\BeaconX\Metrics\System;

/**
 * Reads the time since boot from Linux's /proc/uptime: two numbers in
 * seconds, the uptime and the time all CPUs together spent idle,
 *
 *   350735.47 1398765.12
 */
class ProcUptime
{
    /**
     * Whole seconds since boot, or null if the contents cannot be read.
     */
    public static function seconds(string $contents): ?int
    {
        if (!preg_match('/^\s*(\d+(?:\.\d+)?)\s/', $contents . ' ', $match)) {
            return null;
        }

        return (int) $match[1];
    }
}
