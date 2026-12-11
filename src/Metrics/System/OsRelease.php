<?php

namespace WatchTowerX\BeaconX\Metrics\System;

/**
 * The operating system's name, version and kernel. On Linux the name and
 * version come from os-release, which every current distribution ships:
 *
 *   NAME="Ubuntu"
 *   VERSION="24.04.1 LTS (Noble Numbat)"
 *   VERSION_ID="24.04"
 *
 * Read directly, so no shell or lsb_release is needed.
 */
class OsRelease
{
    /** Where systemd's os-release(5) says to look, in order */
    private const FILES = ['/etc/os-release', '/usr/lib/os-release'];

    /**
     * @return array{os_name: ?string, os_version: ?string, kernel: ?string}
     */
    public static function read(): array
    {
        // php_uname can be listed in disable_functions
        $uname = fn (string $mode) => function_exists('php_uname') ? (trim((string) @php_uname($mode)) ?: null) : null;

        if (PHP_OS_FAMILY === 'Windows') {
            // e.g. "build 26100 (Windows Server 2025)"
            return ['os_name' => 'Windows', 'os_version' => $uname('v'), 'kernel' => $uname('r')];
        }

        $release = ['name' => null, 'version' => null];
        foreach (self::FILES as $file) {
            $contents = is_readable($file) ? @file_get_contents($file) : false;
            if ($contents !== false) {
                $release = self::parse($contents);
                break;
            }
        }

        return ['os_name' => $release['name'], 'os_version' => $release['version'], 'kernel' => $uname('r')];
    }

    /**
     * Name and version from os-release contents. The version is VERSION
     * without its codename ("24.04.1 LTS", "12"), else VERSION_ID.
     *
     * @return array{name: ?string, version: ?string}
     */
    public static function parse(string $contents): array
    {
        $values = [];
        foreach (preg_split('/\R/', $contents) as $line) {
            if (preg_match('/^([A-Z0-9_]+)=(.*)$/', trim($line), $match)) {
                $values[$match[1]] = trim(trim($match[2]), '"\'');
            }
        }

        $version = trim(preg_replace('/\s*\(.*\)\s*$/', '', $values['VERSION'] ?? ''));

        return [
            'name' => ($values['NAME'] ?? '') ?: null,
            'version' => $version ?: (($values['VERSION_ID'] ?? '') ?: null),
        ];
    }
}
