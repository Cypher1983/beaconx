<?php

namespace WatchTowerX\BeaconX\Metrics;

use WatchTowerX\BeaconX\Concerns\LogsThrottledWarnings;
use WatchTowerX\BeaconX\Metrics\System\DiskUsage;
use WatchTowerX\BeaconX\Metrics\System\ProcNetDev;
use WatchTowerX\BeaconX\Metrics\System\ProcStat;

/**
 * Host metrics: disk, memory, CPU, network, disk I/O and uptime.
 */
class SystemMetrics
{
    use LogsThrottledWarnings;

    public function collect(): array
    {
        return [
            'disk' => $this->getDiskPercentage(),
            'ram' => $this->getRamPercentage(),
            'cpu' => $this->getCpuPercentage(),
            'network' => $this->getNetworkStats(),
            'disk_io' => $this->getDiskIO(),
            'uptime' => $this->getUptime(),
            'load_avg' => $this->getLoadAverage(),
        ];
    }

    private function getDiskPercentage()
    {
        try {
            // The disk the application lives on (or beacon.disk_path), not
            // the root: in a container that is the container's own layer
            $path = DiskUsage::path();
            $percent = DiskUsage::percent($path);
            if ($percent === null) {
                throw new \RuntimeException("Cannot read the disk holding {$path}");
            }
            return $percent;
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get disk usage', $e);
            return 0;
        }
    }

    private function getRamPercentage()
    {
        try {
            if (PHP_OS_FAMILY === 'Windows') {
                $mem = @shell_exec('wmic OS get TotalVisibleMemorySize,FreePhysicalMemory /value');
                if (!$mem) return 0;
                preg_match('/TotalVisibleMemorySize=(\d+)/', $mem, $totalMatch);
                preg_match('/FreePhysicalMemory=(\d+)/', $mem, $freeMatch);
                if (!$totalMatch || !$freeMatch) return 0;
                $total = (int) $totalMatch[1];
                $free = (int) $freeMatch[1];
                $used = $total - $free;
                return round(($used / $total) * 100, 2);
            }
            $mem = @shell_exec('free -m');
            if (!$mem) return 0;
            $lines = explode("\n", trim($mem));
            if (count($lines) < 2) return 0;
            $stats = preg_split('/\s+/', $lines[1]);
            return count($stats) > 2 ? round(($stats[2] / $stats[1]) * 100, 2) : 0;
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get RAM usage', $e);
            return 0;
        }
    }

    private function getCpuPercentage(): float
    {
        try {
            if (PHP_OS_FAMILY === 'Windows') {
                $cpu = @shell_exec('wmic cpu get loadpercentage /value');
                $matches = [];
                if ($cpu && preg_match('/LoadPercentage=(\d+)/', $cpu, $matches)) {
                    return (float) $matches[1];
                }
                return 0;
            }

            // CPU usage over half a second. /proc/stat is Linux-only; elsewhere
            // (macOS, BSD) fall back to the load average per core
            $before = @file_get_contents('/proc/stat');
            if ($before !== false) {
                usleep(500000);
                $busy = ProcStat::busyPercent($before, (string) @file_get_contents('/proc/stat'));
                if ($busy !== null) {
                    return $busy;
                }
            }

            $load = @sys_getloadavg();
            if (!$load) return 0;
            $cpuCount = (int) @shell_exec('nproc') ?: 1;
            return round(min($load[0] / $cpuCount * 100, 100), 2);
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get CPU usage', $e);
            return 0;
        }
    }

    /**
     * The 1, 5 and 15 minute load averages: processes running or waiting to
     * run (on Linux, also those waiting for disk I/O). null where PHP cannot
     * read them (Windows).
     */
    private function getLoadAverage(): array
    {
        $default = ['1m' => null, '5m' => null, '15m' => null];

        try {
            $load = function_exists('sys_getloadavg') ? @sys_getloadavg() : false;
            if (!$load || count($load) < 3) return $default;

            return ['1m' => round($load[0], 2), '5m' => round($load[1], 2), '15m' => round($load[2], 2)];
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get load average', $e);
            return $default;
        }
    }

    private function getNetworkStats(): array
    {
        $default = ['rx' => 0, 'tx' => 0, 'interfaces' => []];

        if (PHP_OS_FAMILY === 'Windows') {
            return $default;
        }
        try {
            // Bytes since boot, summed over every real interface (eth*, ens*,
            // eno*, wlan*, ...); loopback and virtual ones are left out, and
            // so are bonds, VLANs and bridges, counted on what they sit on
            $netDev = @file_get_contents('/proc/net/dev');
            if ($netDev === false) return $default;

            $interfaces = ProcNetDev::interfaces($netDev, ProcNetDev::lowerDevices());

            return [
                'rx' => array_sum(array_column($interfaces, 'rx')),
                'tx' => array_sum(array_column($interfaces, 'tx')),
                'interfaces' => array_map(
                    fn (string $name, array $bytes) => ['name' => $name] + $bytes,
                    array_keys($interfaces),
                    $interfaces
                ),
            ];
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get network stats', $e);
            return $default;
        }
    }

    private function getDiskIO(): array
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return ['reads' => 0, 'writes' => 0];
        }
        try {
            // Extended stats include r/s and w/s; column order differs between
            // sysstat versions, so locate the columns by their header names.
            // LC_ALL=C keeps the decimal separator a dot.
            $iostat = @shell_exec('LC_ALL=C iostat -dx 1 1 2>/dev/null');
            if (!$iostat) return ['reads' => 0, 'writes' => 0];

            $header = null;
            foreach (explode("\n", $iostat) as $line) {
                $cols = preg_split('/\s+/', trim($line));
                if (str_starts_with($cols[0], 'Device')) {
                    $header = $cols;
                    continue;
                }
                if ($header && preg_match('/^(sd|vd|xvd|nvme)/', $cols[0])) {
                    $r = array_search('r/s', $header, true);
                    $w = array_search('w/s', $header, true);
                    if ($r === false || $w === false || !isset($cols[$r], $cols[$w])) break;

                    return [
                        'reads' => round((float) $cols[$r], 2),
                        'writes' => round((float) $cols[$w], 2),
                    ];
                }
            }

            return ['reads' => 0, 'writes' => 0];
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get disk I/O', $e);
            return ['reads' => 0, 'writes' => 0];
        }
    }

    private function getUptime(): int
    {
        try {
            if (PHP_OS_FAMILY === 'Windows') {
                $output = @shell_exec('wmic os get LastBootUpTime /Value 2>nul');
                if (!$output) return 0;
                preg_match('/LastBootUpTime=(\d{14})/', $output, $match);
                if (empty($match[1])) return 0;
                $boot = \DateTime::createFromFormat('YmdHis', substr($match[1], 0, 14));
                return $boot ? (int) (time() - $boot->getTimestamp()) : 0;
            }
            $uptime = @shell_exec('cat /proc/uptime 2>/dev/null');
            if (!$uptime) return 0;
            $parts = explode(' ', trim($uptime));
            return isset($parts[0]) ? (int) $parts[0] : 0;
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get uptime', $e);
            return 0;
        }
    }
}
