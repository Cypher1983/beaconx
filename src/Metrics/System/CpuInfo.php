<?php

namespace WatchTowerX\BeaconX\Metrics\System;

/**
 * Counts the logical CPUs in Linux's /proc/cpuinfo, which has one block per
 * CPU, each starting with its number:
 *
 *   processor	: 0
 *   vendor_id	: GenuineIntel
 *
 * The count `nproc --all` gives, without a shell. In a container this is the
 * host's CPUs, not a CPU limit set on the container.
 */
class CpuInfo
{
    /**
     * Number of logical CPUs, or null if the contents list none.
     */
    public static function cores(string $contents): ?int
    {
        $count = preg_match_all('/^processor\s*:/m', $contents);

        return $count > 0 ? $count : null;
    }
}
