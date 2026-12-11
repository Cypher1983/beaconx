<?php

namespace WatchTowerX\BeaconX\Metrics\System;

/**
 * Reads memory usage from Linux's /proc/meminfo, one value per line in kB:
 *
 *   MemTotal:       16318412 kB
 *   MemFree:         1234567 kB
 *   MemAvailable:    9876543 kB
 *
 * This is the file `free` reads, so reading it directly needs no procps and
 * no shell_exec. Memory in use is what is not available: the page cache and
 * reclaimable buffers count as available, as in current `free`.
 */
class MemInfo
{
    /**
     * Percentage of memory in use, or null if the contents cannot be read.
     */
    public static function usedPercent(string $contents): ?float
    {
        $values = self::values($contents);

        $total = $values['MemTotal'] ?? 0;
        if ($total <= 0) {
            return null;
        }

        // MemAvailable needs Linux 3.14; before that, estimate it as free
        // memory plus the buffers and page cache the kernel can reclaim
        $available = $values['MemAvailable']
            ?? (isset($values['MemFree'], $values['Buffers'], $values['Cached'])
                ? $values['MemFree'] + $values['Buffers'] + $values['Cached']
                : null);
        if ($available === null) {
            return null;
        }

        return round(max(0, $total - $available) / $total * 100, 2);
    }

    /**
     * Total memory in MB (MemTotal), or null if the contents cannot be read.
     */
    public static function totalMb(string $contents): ?int
    {
        $total = self::values($contents)['MemTotal'] ?? 0;

        return $total > 0 ? (int) round($total / 1024) : null;
    }

    /**
     * @return array<string, int> kB per field
     */
    private static function values(string $contents): array
    {
        $values = [];
        foreach (explode("\n", $contents) as $line) {
            if (preg_match('/^(\w+):\s+(\d+)/', $line, $match)) {
                $values[$match[1]] = (int) $match[2];
            }
        }

        return $values;
    }
}
