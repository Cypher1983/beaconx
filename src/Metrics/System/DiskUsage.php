<?php

namespace WatchTowerX\BeaconX\Metrics\System;

/**
 * Usage of the disk BeaconX reports as system.disk: the one holding
 * beacon.disk_path, or the application's own directory by default.
 */
class DiskUsage
{
    public static function path(): string
    {
        return config('beacon.disk_path') ?: base_path();
    }

    /**
     * Percentage of the disk holding $path that is in use, or null if the
     * path does not exist or its disk cannot be read.
     */
    public static function percent(string $path): ?float
    {
        if (!file_exists($path)) {
            return null;
        }

        $free = @disk_free_space($path);
        $total = @disk_total_space($path);

        return self::usedPercent($free, $total);
    }

    /**
     * Percentage in use from the free and total bytes, as disk_free_space()
     * and disk_total_space() return them, or null if they could not be read.
     * 0 bytes free is a full disk, not a failed read.
     */
    public static function usedPercent(float|false $free, float|false $total): ?float
    {
        if ($free === false || !$total) {
            return null;
        }

        return round((1 - ($free / $total)) * 100, 2);
    }

    /**
     * Size of the disk holding $path in GiB (as `df -h` counts), or null if
     * the path does not exist or its disk cannot be read.
     */
    public static function totalGb(string $path): ?float
    {
        if (!file_exists($path)) {
            return null;
        }

        $total = @disk_total_space($path);

        return $total ? round($total / 1024 ** 3, 1) : null;
    }
}
