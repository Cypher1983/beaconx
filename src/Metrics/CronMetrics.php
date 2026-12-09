<?php

namespace WatchTowerX\BeaconX\Metrics;

use WatchTowerX\BeaconX\Concerns\LogsThrottledWarnings;
use WatchTowerX\BeaconX\Cron\StatusFile;

/**
 * The latest run of each system cron job wrapped by vendor/bin/beaconx-cron,
 * read from the status files it writes to beacon.cron_dir.
 */
class CronMetrics
{
    use LogsThrottledWarnings;

    public function collect(): array
    {
        return ['jobs' => $this->getJobs()];
    }

    public static function directory(): string
    {
        return config('beacon.cron_dir') ?: storage_path('beaconx/cron');
    }

    /**
     * One entry per status file, sorted by job name.
     */
    private function getJobs(): array
    {
        try {
            $directory = self::directory();

            if (!is_dir($directory)) {
                return [];
            }

            $status = new StatusFile($directory);
            $jobs = [];

            foreach (glob($directory . '/*.json') ?: [] as $path) {
                $name = basename($path, '.json');

                if (!StatusFile::isValidName($name) || ($record = $status->read($name)) === null) {
                    continue;
                }

                $jobs[] = $this->job($name, $record);
            }

            usort($jobs, fn (array $a, array $b) => strcmp($a['name'], $b['name']));

            return $jobs;
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to read cron job status', $e);

            return [];
        }
    }

    /**
     * The reported fields of a status file, with the types the hub expects
     * whatever the file holds. The file name is the job's name.
     */
    private function job(string $name, array $record): array
    {
        $string = fn (string $key) => is_string($record[$key] ?? null) ? $record[$key] : null;
        $int = fn (string $key) => is_int($record[$key] ?? null) ? $record[$key] : null;

        $status = $string('status');

        return [
            'name' => $name,
            // running, success or failed
            'status' => in_array($status, ['running', 'success', 'failed'], true) ? $status : null,
            'started_at' => $string('started_at'),
            'finished_at' => $string('finished_at'),
            'duration_ms' => $int('duration_ms'),
            'exit_code' => $int('exit_code'),
            'last_success_at' => $string('last_success_at'),
            'hostname' => $string('hostname'),
        ];
    }
}
