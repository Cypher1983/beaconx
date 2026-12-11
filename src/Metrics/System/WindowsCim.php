<?php

namespace WatchTowerX\BeaconX\Metrics\System;

/**
 * Reads Windows RAM, CPU and uptime through PowerShell's Get-CimInstance,
 * which queries the same WMI classes as wmic. wmic is removed from Windows 11
 * 24H2 and Server 2025.
 *
 * One PowerShell call returns all three as JSON, so PowerShell starts once
 * per report. The script goes in with -EncodedCommand, so no shell quoting
 * can break it.
 */
class WindowsCim
{
    /**
     * Uptime is worked out in PowerShell: LastBootUpTime is a local time, and
     * subtracting it from Get-Date needs no timezone conversion. CPU load is
     * averaged over every processor (one per socket).
     */
    private const SCRIPT = <<<'PS'
$os = Get-CimInstance Win32_OperatingSystem
$cpu = (Get-CimInstance Win32_Processor | Measure-Object -Property LoadPercentage -Average).Average
[pscustomobject]@{
    total_kb = [long] $os.TotalVisibleMemorySize
    free_kb = [long] $os.FreePhysicalMemory
    cpu = $cpu
    uptime = [long] ((Get-Date) - $os.LastBootUpTime).TotalSeconds
} | ConvertTo-Json -Compress
PS;

    /**
     * RAM and CPU in percent, uptime in seconds; a value that cannot be read
     * is null. null if PowerShell gives nothing usable.
     *
     * @return array{ram: ?float, cpu: ?float, uptime: ?int, ram_total_mb: ?int}|null
     */
    public static function read(): ?array
    {
        $output = @shell_exec(
            'powershell -NoProfile -NonInteractive -EncodedCommand ' . self::encode(self::SCRIPT) . ' 2>nul'
        );

        return is_string($output) ? self::parse($output) : null;
    }

    /**
     * @return array{ram: ?float, cpu: ?float, uptime: ?int, ram_total_mb: ?int}|null
     */
    public static function parse(string $json): ?array
    {
        $data = json_decode(trim($json), true);
        if (!is_array($data)) {
            return null;
        }

        $total = $data['total_kb'] ?? null;
        $free = $data['free_kb'] ?? null;
        $cpu = $data['cpu'] ?? null;
        $uptime = $data['uptime'] ?? null;

        $values = [
            'ram' => is_numeric($total) && is_numeric($free) && $total > 0
                ? round(max(0, $total - $free) / $total * 100, 2)
                : null,
            'cpu' => is_numeric($cpu) ? round((float) $cpu, 2) : null,
            'uptime' => is_numeric($uptime) && $uptime >= 0 ? (int) $uptime : null,
            'ram_total_mb' => is_numeric($total) && $total > 0 ? (int) round($total / 1024) : null,
        ];

        return array_filter($values, fn ($value) => $value !== null) === [] ? null : $values;
    }

    /**
     * -EncodedCommand takes base64 of UTF-16LE. The script is ASCII, so each
     * character is followed by a zero byte (no mbstring or iconv needed).
     */
    private static function encode(string $script): string
    {
        return base64_encode(preg_replace('/./s', "\$0\0", $script));
    }
}
