<?php

namespace WatchTowerX\BeaconX\Metrics\System;

/**
 * Reads the OpenSSH server settings that decide how hard it is to break in:
 * whether root may log in, whether passwords are accepted, and the port.
 * Read as sshd reads them: keywords in any case, the first value set wins,
 * Include files read in place (sorted, relative paths under /etc/ssh), and
 * nothing after a Match line, whose settings only apply to some connections
 * (in an included file a Match block ends with that file, as in sshd). A setting left unset is reported with OpenSSH's default.
 */
class SshdConfig
{
    private const CONFIG = '/etc/ssh/sshd_config';

    private const CONFIG_DIR = '/etc/ssh/';

    /** Include files including others; sshd itself stops at 16 */
    private const MAX_INCLUDE_DEPTH = 4;

    /** OpenSSH's defaults since 7.0 */
    private const DEFAULTS = ['permitrootlogin' => 'prohibit-password', 'passwordauthentication' => 'yes', 'port' => '22'];

    private const MAX_PORT = 65535;

    /**
     * The settings of this host's sshd, read under a root ("" for the real
     * one; tests pass a temp dir), or null when sshd_config cannot be read.
     *
     * @return array{permit_root_login: string, password_authentication: bool, port: int}|null
     */
    public static function readUnder(string $root = ''): ?array
    {
        $path = $root . self::CONFIG;
        $contents = is_readable($path) ? @file_get_contents($path) : false;

        if ($contents === false) {
            return null;
        }

        $settings = [];
        self::read($contents, $root, $settings, 0);

        return self::result($settings);
    }

    /**
     * The settings in one file's contents, with no Include read; for tests.
     *
     * @return array{permit_root_login: string, password_authentication: bool, port: int}
     */
    public static function parse(string $contents): array
    {
        $settings = [];
        self::read($contents, null, $settings, 0);

        return self::result($settings);
    }

    /**
     * Collects the first value of each setting into $settings, up to the
     * file's first Match line.
     *
     * @param  array<string, string>  $settings
     */
    private static function read(string $contents, ?string $root, array &$settings, int $depth): void
    {
        foreach (preg_split('/\R/', $contents) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')
                || preg_match('/^(\S+?)(?:\s*=\s*|\s+)(.+)$/', $line, $match) !== 1) {
                continue;
            }

            $keyword = strtolower($match[1]);
            $value = trim(preg_replace('/\s+#.*$/', '', $match[2]) ?? '', " \t\"");

            if ($keyword === 'match') {
                return;
            }

            if ($keyword === 'include') {
                if ($root !== null && $depth < self::MAX_INCLUDE_DEPTH) {
                    self::include($value, $root, $settings, $depth + 1);
                }

                continue;
            }

            if (array_key_exists($keyword, self::DEFAULTS) && !isset($settings[$keyword])) {
                $settings[$keyword] = strtolower($value);
            }
        }
    }

    /**
     * @param  array<string, string>  $settings
     */
    private static function include(string $patterns, string $root, array &$settings, int $depth): void
    {
        foreach (preg_split('/\s+/', $patterns) ?: [] as $pattern) {
            $pattern = str_starts_with($pattern, '/') ? $pattern : self::CONFIG_DIR . $pattern;
            $files = glob($root . $pattern) ?: [];
            sort($files, SORT_STRING);

            foreach ($files as $file) {
                $contents = is_file($file) && is_readable($file) ? @file_get_contents($file) : false;

                if ($contents !== false) {
                    self::read($contents, $root, $settings, $depth);
                }
            }
        }
    }

    /**
     * @param  array<string, string>  $settings
     * @return array{permit_root_login: string, password_authentication: bool, port: int}
     */
    private static function result(array $settings): array
    {
        $settings += self::DEFAULTS;
        $port = preg_match('/^\d{1,5}$/', $settings['port']) === 1 ? (int) $settings['port'] : 0;

        return [
            'permit_root_login' => $settings['permitrootlogin'],
            'password_authentication' => $settings['passwordauthentication'] === 'yes',
            'port' => $port >= 1 && $port <= self::MAX_PORT ? $port : (int) self::DEFAULTS['port'],
        ];
    }
}
