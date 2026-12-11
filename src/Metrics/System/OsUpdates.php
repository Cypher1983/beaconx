<?php

namespace WatchTowerX\BeaconX\Metrics\System;

/**
 * Whether the operating system waits for a reboot, and how many package
 * updates are pending. Debian and Ubuntu flag a reboot with
 * /var/run/reboot-required, which package hooks create when a kernel, libc
 * or other core package is upgraded and the reboot clears. Ubuntu's
 * update-notifier keeps the pending counts in a file (the summary shown at
 * login), refreshed by apt. Both are read directly, so no shell or package
 * manager runs.
 */
class OsUpdates
{
    /** Created by update-notifier-common's hooks on Debian and Ubuntu */
    private const REBOOT_REQUIRED_FILE = '/var/run/reboot-required';

    /** Present on every dpkg-based system, where the flag above applies */
    private const DPKG_DIR = '/var/lib/dpkg';

    /** Written by Ubuntu's update-notifier whenever apt's package lists change */
    private const UPDATES_AVAILABLE_FILE = '/var/lib/update-notifier/updates-available';

    /** "12 updates can be applied immediately." (22.04+), "12 packages can be updated." (older) */
    private const PENDING_PATTERN = '/^(\d+) (?:updates?|packages?) can be (?:applied|installed|updated)\b/m';

    /** "5 of these updates are standard security updates.", "5 updates are security updates." */
    private const SECURITY_PATTERN = '/^(\d+) (?:of these updates|updates?) (?:is|are) (?:a )?(?:standard )?security updates?\b/m';

    /**
     * @return array{reboot_required: ?bool, pending: ?int, security: ?int, checked_at: ?string}
     */
    public static function read(): array
    {
        return PHP_OS_FAMILY === 'Linux'
            ? self::readUnder('')
            : ['reboot_required' => null, 'pending' => null, 'security' => null, 'checked_at' => null];
    }

    /**
     * As read(), with the system's files under $root (for tests).
     *
     * @return array{reboot_required: ?bool, pending: ?int, security: ?int, checked_at: ?string}
     */
    public static function readUnder(string $root): array
    {
        // Elsewhere nothing sets the flag, so its absence would mean nothing
        $debian = @is_dir($root . self::DPKG_DIR);

        $file = $root . self::UPDATES_AVAILABLE_FILE;
        $contents = @is_readable($file) ? @file_get_contents($file) : false;
        $counts = $contents === false ? ['pending' => null, 'security' => null] : self::parseUpdatesAvailable($contents);
        $modified = $counts['pending'] === null ? false : @filemtime($file);

        return [
            'reboot_required' => $debian ? @file_exists($root . self::REBOOT_REQUIRED_FILE) : null,
            ...$counts,
            // When apt last refreshed the counts, so the hub can tell they are current
            'checked_at' => $modified === false ? null : gmdate('Y-m-d\TH:i:s\Z', $modified),
        ];
    }

    /**
     * Pending and security update counts from update-notifier's
     * updates-available, or nulls where it holds neither (another locale, or
     * an unknown wording). Updates offered only through ESM are not counted:
     * they cannot be installed without a subscription.
     *
     * @return array{pending: ?int, security: ?int}
     */
    public static function parseUpdatesAvailable(string $contents): array
    {
        if (preg_match(self::PENDING_PATTERN, $contents, $pending) !== 1) {
            return ['pending' => null, 'security' => null];
        }

        // Ubuntu 22.04+ leaves the security line out when there are none
        $security = preg_match(self::SECURITY_PATTERN, $contents, $match) === 1 ? (int) $match[1] : 0;

        return ['pending' => (int) $pending[1], 'security' => $security];
    }
}
