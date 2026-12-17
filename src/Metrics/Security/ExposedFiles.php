<?php

namespace WatchTowerX\BeaconX\Metrics\Security;

/**
 * Files that give an application's secrets away: a `.env` other users on the
 * server can read, and files in the web root anyone can download (an `.env`,
 * a `.git` directory, backups, dumps, phpinfo pages). Only names and
 * permissions are read, never contents.
 */
class ExposedFiles
{
    /** The permission bit that lets every user on the server read a file. */
    private const WORLD_READABLE = 0o004;

    /** The permission bits, without the file type. */
    private const PERMISSION_BITS = 0o7777;

    /** Names (lower case) that should never be in a web root. */
    private const RISKY_NAMES = [
        '.git', '.svn', '.hg', '.htpasswd', '.ssh',
        'phpinfo.php', 'info.php', 'adminer.php',
        'composer.json', 'composer.lock', 'auth.json', 'error_log',
    ];

    /** Endings (lower case) of backups, dumps, archives and logs. */
    private const RISKY_SUFFIXES = [
        '.sql', '.sql.gz', '.sqlite', '.bak', '.old', '.orig', '.swp',
        '.zip', '.tar', '.tar.gz', '.tgz', '.rar', '.7z', '.log',
    ];

    /** More are reported as this many: the list is a sign, not an inventory. */
    private const MAX_FILES = 50;

    /**
     * A file's permissions as an octal string ("0640"), or null on Windows,
     * whose permissions PHP cannot read, and for a missing file.
     */
    public static function mode(string $path, string $osFamily = PHP_OS_FAMILY): ?string
    {
        if ($osFamily === 'Windows' || ! file_exists($path)) {
            return null;
        }

        // PHP caches stat results; read the permissions as they are now.
        clearstatcache(true, $path);
        $perms = @fileperms($path);

        return $perms === false ? null : self::modeString($perms);
    }

    /**
     * The risky entries directly in a web root, by name, sorted: any `.env*`,
     * the names in RISKY_NAMES and the endings in RISKY_SUFFIXES. Not
     * recursive, so a large public directory costs one listing.
     *
     * @return list<string>
     */
    public static function publicFiles(string $directory): array
    {
        $entries = is_dir($directory) ? @scandir($directory) : false;

        if ($entries === false) {
            return [];
        }

        $risky = array_values(array_filter($entries, self::isRisky(...)));
        sort($risky, SORT_STRING);

        return array_slice($risky, 0, self::MAX_FILES);
    }

    private static function isRisky(string $name): bool
    {
        $lower = strtolower($name);

        if (str_starts_with($lower, '.env') || in_array($lower, self::RISKY_NAMES, true)) {
            return true;
        }

        foreach (self::RISKY_SUFFIXES as $suffix) {
            if (str_ends_with($lower, $suffix)) {
                return true;
            }
        }

        return false;
    }

    /** fileperms()' value as "0640". */
    public static function modeString(int $perms): string
    {
        return sprintf('%04o', $perms & self::PERMISSION_BITS);
    }

    /** Whether a mode string ("0644") lets every user read the file. */
    public static function worldReadable(?string $mode): ?bool
    {
        return $mode === null ? null : (octdec($mode) & self::WORLD_READABLE) !== 0;
    }
}
