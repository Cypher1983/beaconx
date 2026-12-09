<?php

namespace WatchTowerX\BeaconX\Metrics;

use DateTimeImmutable;
use WatchTowerX\BeaconX\Concerns\LogsThrottledWarnings;
use WatchTowerX\BeaconX\Cron\Overdue;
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
     * One entry per status file and per job in beacon.cron_jobs, sorted by
     * job name.
     */
    private function getJobs(): array
    {
        try {
            $records = $this->readRecords();
            $schedules = $this->expectedSchedules();

            // A configured job that has never run has no status file yet
            $records += array_fill_keys(array_keys($schedules), []);
            ksort($records, SORT_STRING);

            $jobs = [];

            foreach ($records as $name => $record) {
                $jobs[] = $this->job((string) $name, $record, $schedules[$name] ?? null);
            }

            return $jobs;
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to read cron job status', $e);

            return [];
        }
    }

    /**
     * The status file records, by job name.
     */
    private function readRecords(): array
    {
        $directory = self::directory();

        if (!is_dir($directory)) {
            return [];
        }

        $status = new StatusFile($directory);
        $records = [];

        foreach (glob($directory . '/*.json') ?: [] as $path) {
            $name = basename($path, '.json');

            if (StatusFile::isValidName($name) && ($record = $status->read($name)) !== null) {
                $records[$name] = $record;
            }
        }

        return $records;
    }

    /**
     * beacon.cron_jobs as name => [schedule, grace, timezone]. Entries that
     * cannot be used are left out with a warning.
     */
    private function expectedSchedules(): array
    {
        $configured = config('beacon.cron_jobs');
        $schedules = [];

        foreach (is_array($configured) ? $configured : [] as $name => $entry) {
            $entry = is_string($entry) ? ['schedule' => $entry] : $entry;

            if (!StatusFile::isValidName((string) $name) || !is_string($entry['schedule'] ?? null)) {
                $this->warn('BeaconX: Ignoring invalid cron_jobs entry', new \InvalidArgumentException("Job {$name} needs a valid name and a schedule"));
                continue;
            }

            $schedules[(string) $name] = [
                'schedule' => $entry['schedule'],
                'grace' => (int) ($entry['grace'] ?? 5),
                'timezone' => (string) ($entry['timezone'] ?? (config('app.timezone') ?: 'UTC')),
            ];
        }

        return $schedules;
    }

    /**
     * Whether the job has missed a run, or null without a usable schedule.
     */
    private function isOverdue(string $name, ?array $schedule, ?string $startedAt): ?bool
    {
        if ($schedule === null) {
            return null;
        }

        try {
            return Overdue::check(
                $schedule['schedule'],
                $startedAt,
                new DateTimeImmutable(),
                $schedule['grace'],
                $schedule['timezone'],
            );
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to check cron schedule', new \InvalidArgumentException("Job {$name}: {$e->getMessage()}", 0, $e));

            return null;
        }
    }

    /**
     * The reported fields of a status file, with the types the hub expects
     * whatever the file holds. The file name is the job's name.
     */
    private function job(string $name, array $record, ?array $schedule): array
    {
        $string = fn (string $key) => is_string($record[$key] ?? null) ? $record[$key] : null;
        $int = fn (string $key) => is_int($record[$key] ?? null) ? $record[$key] : null;

        $status = $string('status');

        if ($status === 'running' && $this->wrapperIsGone($record)) {
            $status = 'interrupted';
        }

        return [
            'name' => $name,
            // running, success, failed, or interrupted when the job ended
            // without recording its outcome
            'status' => in_array($status, ['running', 'success', 'failed', 'interrupted'], true) ? $status : null,
            'started_at' => $string('started_at'),
            'finished_at' => $string('finished_at'),
            'duration_ms' => $int('duration_ms'),
            'exit_code' => $int('exit_code'),
            'last_success_at' => $string('last_success_at'),
            'hostname' => $string('hostname'),
            // The schedule from beacon.cron_jobs; overdue is null without one
            'schedule' => $schedule['schedule'] ?? null,
            'overdue' => $this->isOverdue($name, $schedule, $string('started_at')),
        ];
    }

    /**
     * Whether the wrapper that wrote a running record has exited without
     * recording the outcome (killed, or the server rebooted). Only known for
     * jobs on this host, and not on Windows: otherwise the job stays running.
     */
    private function wrapperIsGone(array $record): bool
    {
        $pid = $record['pid'] ?? null;

        if (!is_int($pid) || $pid < 1 || PHP_OS_FAMILY === 'Windows'
            || ($record['hostname'] ?? null) !== gethostname()) {
            return false;
        }

        if (is_dir('/proc/self')) {
            return !file_exists("/proc/{$pid}");
        }

        if (function_exists('posix_kill')) {
            // EPERM (1): the process exists but belongs to another user
            return !posix_kill($pid, 0) && posix_get_last_error() !== 1;
        }

        return false;
    }
}
