<?php

namespace WatchTowerX\BeaconX\Metrics\System;

use Illuminate\Support\Facades\Cache;

/**
 * Pending and security update counts on dnf systems (RHEL, AlmaLinux, Rocky,
 * Fedora, CloudLinux 8+), where no file keeps them. dnf is slow, so this runs
 * only when enabled (WATCHTOWER_CHECK_OS_UPDATES), at most every few hours,
 * and only against the metadata the system's own dnf-makecache timer keeps
 * (--cacheonly): no network, and no second cache for the web server's user.
 */
class DnfUpdates
{
    /** dnf takes seconds; the counts change when the timer refreshes metadata */
    private const CACHE_HOURS = 6;

    private const CACHE_KEY = 'beaconx:os-updates:dnf';

    /** A hung dnf (a held rpmdb lock) must not hold up the beacon */
    private const TIMEOUT_SECONDS = 60;

    private const DNF = '/usr/bin/dnf';

    /** check-update's exit codes: updates pending, none pending */
    private const EXIT_UPDATES = 100;

    private const EXIT_NONE = 0;

    /**
     * The counts, cached; nulls where dnf is missing, cannot run or fails.
     * A failure is cached too, so a broken dnf is not retried every report.
     *
     * @return array{pending: ?int, security: ?int, checked_at: ?string}
     */
    public static function read(): array
    {
        $none = ['pending' => null, 'security' => null, 'checked_at' => null];

        if (PHP_OS_FAMILY !== 'Linux' || !@is_executable(self::DNF) || !function_exists('exec')) {
            return $none;
        }

        try {
            return Cache::remember(self::CACHE_KEY, now()->addHours(self::CACHE_HOURS), fn () => self::run());
        } catch (\Throwable $e) {
            // Without a cache, dnf would run with every report
            return $none;
        }
    }

    /**
     * @return array{pending: ?int, security: ?int, checked_at: ?string}
     */
    private static function run(): array
    {
        $pending = self::count('');
        $security = $pending === null ? null : self::count('--security');

        return [
            'pending' => $pending,
            'security' => $security,
            'checked_at' => $pending === null ? null : gmdate('Y-m-d\TH:i:s\Z'),
        ];
    }

    private static function count(string $options): ?int
    {
        $output = [];
        $code = null;
        @exec(
            'LC_ALL=C timeout ' . self::TIMEOUT_SECONDS . ' ' . self::DNF
            . ' -q --cacheonly check-update ' . $options . ' 2>/dev/null',
            $output,
            $code
        );

        return self::parseCheckUpdate(implode("\n", $output), $code);
    }

    /**
     * The packages `dnf check-update` lists, from its output and exit code;
     * null when it failed (exit 1, or 124 on timeout).
     *
     *   kernel.x86_64          4.18.0-553.30.1.el8_10    baseos
     *   a-very-long-package-name.noarch
     *                          1.2-3.el8                 appstream
     *   Obsoleting Packages
     *   ...
     */
    public static function parseCheckUpdate(string $output, ?int $exitCode): ?int
    {
        if ($exitCode === self::EXIT_NONE) {
            return 0;
        }
        if ($exitCode !== self::EXIT_UPDATES) {
            return null;
        }

        $count = 0;
        foreach (preg_split('/\R/', $output) as $line) {
            // What the updates replace is listed after, under its own heading
            if (str_starts_with($line, 'Obsoleting Packages')) {
                break;
            }
            // One package per name.arch at the start of a line; a wrapped entry continues indented
            if (preg_match('/^[A-Za-z0-9_.+-]+\.[A-Za-z0-9_]+(\s|$)/', $line) === 1) {
                $count++;
            }
        }

        return $count;
    }
}
