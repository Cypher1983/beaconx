<?php

namespace WatchTowerX\BeaconX\Metrics\System;

/**
 * Whether the operating system waits for a reboot. Debian and Ubuntu flag it
 * with /var/run/reboot-required, which package hooks create when a kernel,
 * libc or other core package is upgraded and the reboot clears. Read
 * directly, so no shell or package manager runs.
 */
class OsUpdates
{
    /** Created by update-notifier-common's hooks on Debian and Ubuntu */
    private const REBOOT_REQUIRED_FILE = '/var/run/reboot-required';

    /** Present on every dpkg-based system, where the flag above applies */
    private const DPKG_DIR = '/var/lib/dpkg';

    /**
     * @return array{reboot_required: ?bool}
     */
    public static function read(): array
    {
        return PHP_OS_FAMILY === 'Linux' ? self::readUnder('') : ['reboot_required' => null];
    }

    /**
     * As read(), with the system's files under $root (for tests).
     *
     * @return array{reboot_required: ?bool}
     */
    public static function readUnder(string $root): array
    {
        // Elsewhere nothing sets the flag, so its absence would mean nothing
        $debian = @is_dir($root . self::DPKG_DIR);

        return ['reboot_required' => $debian ? @file_exists($root . self::REBOOT_REQUIRED_FILE) : null];
    }
}
