<?php

namespace WatchTowerX\BeaconX\Cron;

use RuntimeException;

/**
 * The finished runs `beaconx-cron` records for a wrapped cron job, so every
 * run reaches the hub, not only the latest one a report happens to see: one
 * JSON line per run in `<directory>/<name>.runs.jsonl`, the newest
 * MAX_RUNS kept.
 *
 * Runs without Laravel, so it uses plain PHP only.
 */
class RunLog
{
    /** Runs kept per job; older ones are dropped when a run is added. */
    public const MAX_RUNS = 200;

    public const SUFFIX = '.runs.jsonl';

    private const FIELDS = ['name', 'status', 'started_at', 'finished_at', 'duration_ms', 'exit_code'];

    public function __construct(private string $directory)
    {
    }

    public function path(string $name): string
    {
        if (!StatusFile::isValidName($name)) {
            throw new RuntimeException("Invalid cron job name: {$name}");
        }

        return rtrim($this->directory, '/\\') . DIRECTORY_SEPARATOR . $name . self::SUFFIX;
    }

    /**
     * Add a finished run. The file is locked while it is read and rewritten,
     * so two runs of the same job finishing together both stay.
     *
     * @throws RuntimeException when the file cannot be written
     */
    public function append(string $name, array $run): void
    {
        $path = $this->path($name);

        if (!is_dir($this->directory) && !@mkdir($this->directory, 0775, true) && !is_dir($this->directory)) {
            throw new RuntimeException("Cannot create directory {$this->directory}");
        }

        $handle = @fopen($path, 'c+');

        if ($handle === false) {
            throw new RuntimeException("Cannot open {$path}");
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                throw new RuntimeException("Cannot lock {$path}");
            }

            $lines = array_filter(explode("\n", (string) stream_get_contents($handle)), fn (string $line) => $line !== '');
            $lines[] = json_encode(array_intersect_key($run, array_flip(self::FIELDS)), JSON_UNESCAPED_SLASHES);
            $lines = array_slice(array_values($lines), -self::MAX_RUNS);

            rewind($handle);
            ftruncate($handle, 0);
            fwrite($handle, implode("\n", $lines) . "\n");
            fflush($handle);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * The job's recorded runs that finished after $after (an ISO 8601 UTC
     * time as the wrapper writes it), oldest first. Lines that do not parse
     * are skipped.
     *
     * @return list<array>
     */
    public function since(string $name, ?string $after): array
    {
        $path = $this->path($name);

        if (!is_file($path)) {
            return [];
        }

        $runs = [];

        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $run = json_decode($line, true);

            if (!is_array($run) || !is_string($run['finished_at'] ?? null)) {
                continue;
            }

            if ($after === null || strcmp($run['finished_at'], $after) > 0) {
                $runs[] = $run;
            }
        }

        return $runs;
    }
}
