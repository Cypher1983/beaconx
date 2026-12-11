<?php

namespace WatchTowerX\BeaconX\Metrics;

use WatchTowerX\BeaconX\Concerns\LogsThrottledWarnings;
use WatchTowerX\BeaconX\Metrics\System\CpuInfo;
use WatchTowerX\BeaconX\Metrics\System\DiskUsage;
use WatchTowerX\BeaconX\Metrics\System\DnfUpdates;
use WatchTowerX\BeaconX\Metrics\System\Iostat;
use WatchTowerX\BeaconX\Metrics\System\MemInfo;
use WatchTowerX\BeaconX\Metrics\System\OsUpdates;
use WatchTowerX\BeaconX\Metrics\System\ProcNetDev;
use WatchTowerX\BeaconX\Metrics\System\ProcStat;
use WatchTowerX\BeaconX\Metrics\System\ProcUptime;
use WatchTowerX\BeaconX\Metrics\System\WindowsCim;

/**
 * Host metrics: disk, memory, CPU, network, disk I/O and uptime, and the
 * host's size: CPU cores, total memory and disk size, and its pending OS
 * updates and reboot.
 */
class SystemMetrics
{
    use LogsThrottledWarnings;

    /**
     * Windows RAM, CPU and uptime from one PowerShell call per report; null
     * off Windows or where PowerShell gives nothing (wmic is the fallback)
     *
     * @var array{ram: ?float, cpu: ?float, uptime: ?int, ram_total_mb: ?int}|null
     */
    private ?array $windowsCim = null;

    public function collect(): array
    {
        $this->windowsCim = PHP_OS_FAMILY === 'Windows' ? $this->readWindowsCim() : null;

        return [
            'disk' => $this->getDiskPercentage(),
            'ram' => $this->getRamPercentage(),
            'cpu' => $this->getCpuPercentage(),
            'network' => $this->getNetworkStats(),
            'disk_io' => $this->getDiskIO(),
            'uptime' => $this->getUptime(),
            'load_avg' => $this->getLoadAverage(),
            'cpu_cores' => $this->getCpuCores(),
            'ram_total_mb' => $this->getRamTotalMb(),
            'disk_total_gb' => $this->getDiskTotalGb(),
            'updates' => $this->getOsUpdates(),
        ];
    }

    /**
     * Whether the OS waits for a reboot after updates and how many updates
     * are pending; null where it cannot tell
     *
     * @return array{reboot_required: ?bool, pending: ?int, security: ?int, checked_at: ?string}
     */
    private function getOsUpdates(): array
    {
        try {
            $updates = OsUpdates::read();

            // Where no file keeps the counts, dnf can count them, if enabled
            if ($updates['pending'] === null && config('beacon.check_os_updates')) {
                $updates = [...$updates, ...DnfUpdates::read()];
            }

            return $updates;
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to check for OS updates', $e);
            return ['reboot_required' => null, 'pending' => null, 'security' => null, 'checked_at' => null];
        }
    }

    /**
     * Logical CPUs, or null where they cannot be counted
     */
    private function getCpuCores(): ?int
    {
        try {
            if (PHP_OS_FAMILY === 'Windows') {
                // Set by Windows for every process
                $cores = (int) getenv('NUMBER_OF_PROCESSORS');
                return $cores > 0 ? $cores : null;
            }

            $cpuinfo = @file_get_contents('/proc/cpuinfo');
            return $cpuinfo === false ? null : CpuInfo::cores($cpuinfo);
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to count CPU cores', $e);
            return null;
        }
    }

    /**
     * Total memory in MB, or null where it cannot be read
     */
    private function getRamTotalMb(): ?int
    {
        try {
            if (PHP_OS_FAMILY === 'Windows') {
                return $this->windowsCim['ram_total_mb'] ?? null;
            }

            $meminfo = @file_get_contents('/proc/meminfo');
            return $meminfo === false ? null : MemInfo::totalMb($meminfo);
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get total memory', $e);
            return null;
        }
    }

    /**
     * Size in GiB of the disk reported as system.disk, or null where it cannot be read
     */
    private function getDiskTotalGb(): ?float
    {
        try {
            return DiskUsage::totalGb(DiskUsage::path());
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get disk size', $e);
            return null;
        }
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

    /**
     * RAM, CPU and uptime through CIM (PowerShell), which works where wmic
     * is removed (Windows 11 24H2, Server 2025)
     */
    private function readWindowsCim(): ?array
    {
        try {
            return WindowsCim::read();
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to read Windows metrics through CIM', $e);
            return null;
        }
    }

    private function getRamPercentage()
    {
        try {
            if (PHP_OS_FAMILY === 'Windows') {
                if (isset($this->windowsCim['ram'])) return $this->windowsCim['ram'];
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
            // The file `free` reads: needs neither procps nor shell_exec
            $meminfo = @file_get_contents('/proc/meminfo');
            if ($meminfo === false) return 0;
            return MemInfo::usedPercent($meminfo) ?? 0;
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get RAM usage', $e);
            return 0;
        }
    }

    private function getCpuPercentage(): float
    {
        try {
            if (PHP_OS_FAMILY === 'Windows') {
                if (isset($this->windowsCim['cpu'])) return $this->windowsCim['cpu'];
                // One LoadPercentage per processor (socket): average them
                $cpu = @shell_exec('wmic cpu get loadpercentage /value');
                if ($cpu && preg_match_all('/LoadPercentage=(\d+)/', $cpu, $matches)) {
                    return round(array_sum($matches[1]) / count($matches[1]), 2);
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
        $default = ['reads' => 0, 'writes' => 0, 'devices' => []];

        if (PHP_OS_FAMILY === 'Windows') {
            return $default;
        }
        try {
            // Reads and writes per second, summed over every whole disk;
            // partitions, RAID, LVM and loop devices are left out.
            // LC_ALL=C keeps the decimal separator a dot.
            $iostat = @shell_exec('LC_ALL=C iostat -dx 1 1 2>/dev/null');
            if (!$iostat) return $default;

            $devices = Iostat::devices($iostat);
            if ($devices === []) return $default;

            return [
                'reads' => round(array_sum(array_column($devices, 'reads')), 2),
                'writes' => round(array_sum(array_column($devices, 'writes')), 2),
                'devices' => array_map(
                    fn (string $name, array $rates) => ['name' => $name] + $rates,
                    array_keys($devices),
                    $devices
                ),
            ];
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get disk I/O', $e);
            return $default;
        }
    }

    private function getUptime(): int
    {
        try {
            if (PHP_OS_FAMILY === 'Windows') {
                if (isset($this->windowsCim['uptime'])) return $this->windowsCim['uptime'];
                $output = @shell_exec('wmic os get LastBootUpTime /Value 2>nul');
                if (!$output) return 0;
                // Local time plus its offset from UTC in minutes, e.g.
                // 20261201194617.704671+120: read as UTC, then remove the offset
                preg_match('/LastBootUpTime=(\d{14})\.\d+([+-]\d+)/', $output, $match);
                if (empty($match[1])) return 0;
                $boot = \DateTime::createFromFormat('YmdHis', $match[1], new \DateTimeZone('UTC'));
                return $boot ? (int) (time() - ($boot->getTimestamp() - (int) $match[2] * 60)) : 0;
            }
            // Read directly: works where shell_exec is disabled
            $uptime = @file_get_contents('/proc/uptime');
            if ($uptime === false) return 0;
            return ProcUptime::seconds($uptime) ?? 0;
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get uptime', $e);
            return 0;
        }
    }
}
