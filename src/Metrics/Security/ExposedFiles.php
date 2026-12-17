<?php

namespace WatchTowerX\BeaconX\Metrics\Security;

/**
 * Files that give an application's secrets away: a `.env` other users on the
 * server can read. Only permissions are read, never contents.
 */
class ExposedFiles
{
    /** The permission bit that lets every user on the server read a file. */
    private const WORLD_READABLE = 0o004;

    /** The permission bits, without the file type. */
    private const PERMISSION_BITS = 0o7777;

    /**
     * A file's permissions as an octal string ("0640"), or null on Windows,
     * whose permissions PHP cannot read, and for a missing file.
     */
    public static function mode(string $path, string $osFamily = PHP_OS_FAMILY): ?string
    {
        if ($osFamily === 'Windows' || ! file_exists($path)) {
            return null;
        }

        $perms = @fileperms($path);

        return $perms === false ? null : self::modeString($perms);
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
