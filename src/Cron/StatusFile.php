<?php

namespace WatchTowerX\BeaconX\Cron;

use RuntimeException;

/**
 * The status files `beaconx-cron` keeps for wrapped cron jobs: one JSON file
 * per job, `<directory>/<name>.json`, holding the job's latest run.
 *
 * Runs without Laravel, so it uses plain PHP only.
 */
class StatusFile
{
    public function __construct(private string $directory)
    {
    }

    /**
     * Job names become file names, so they are limited to letters, digits,
     * dots, dashes and underscores, and cannot start with a dot.
     */
    public static function isValidName(string $name): bool
    {
        return preg_match('/^[A-Za-z0-9_-][A-Za-z0-9._-]{0,99}$/', $name) === 1;
    }

    public function directory(): string
    {
        return $this->directory;
    }

    public function path(string $name): string
    {
        if (!self::isValidName($name)) {
            throw new RuntimeException("Invalid cron job name: {$name}");
        }

        return rtrim($this->directory, '/\\') . DIRECTORY_SEPARATOR . $name . '.json';
    }

    /**
     * The job's last record, or null if it has none or it cannot be read.
     */
    public function read(string $name): ?array
    {
        $path = $this->path($name);

        if (!is_file($path)) {
            return null;
        }

        $record = json_decode((string) @file_get_contents($path), true);

        return is_array($record) ? $record : null;
    }

    /**
     * Replace the job's record. Written to a temporary file and renamed into
     * place, so a reader never sees half a record.
     *
     * @throws RuntimeException when the directory or file cannot be written
     */
    public function write(string $name, array $record): void
    {
        $path = $this->path($name);

        if (!is_dir($this->directory) && !@mkdir($this->directory, 0775, true) && !is_dir($this->directory)) {
            throw new RuntimeException("Cannot create directory {$this->directory}");
        }

        $temporary = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $json = json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";

        if (@file_put_contents($temporary, $json) === false) {
            throw new RuntimeException("Cannot write {$temporary}");
        }

        if (!@rename($temporary, $path)) {
            @unlink($temporary);

            throw new RuntimeException("Cannot replace {$path}");
        }
    }
}
