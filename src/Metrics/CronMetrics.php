<?php

namespace WatchTowerX\BeaconX\Metrics;

use DateTimeImmutable;
use Illuminate\Support\Facades\Cache;
use WatchTowerX\BeaconX\Concerns\LogsThrottledWarnings;
use WatchTowerX\BeaconX\Cron\Overdue;
use WatchTowerX\BeaconX\Cron\RunLog;
use WatchTowerX\BeaconX\Cron\StatusFile;

/**
 * The latest run of each system cron job wrapped by vendor/bin/beaconx-cron,
 * read from the status files it writes to beacon.cron_dir, and every run that
 * finished since the last report the hub accepted, from its run logs.
 */
class CronMetrics
{
    use LogsThrottledWarnings;

    /** Runs sent in one report; the newest are kept. */
    public const MAX_RUNS = 500;

    /** How long the hub's last accepted run is remembered; after that the logs are sent again. */
    private const SENT_DAYS = 30;

    private const SENT_KEY_PREFIX = 'beaconx:cron:runs-sent:';

    public function collect(): array
    {
        return ['jobs' => $this->getJobs(), 'runs' => $this->getRuns()];
    }

    /**
     * Remembers the newest run the hub accepted (its finished_at), so the next
     * report sends only runs after it. Called by beacon:transmit after a
     * successful report that carried runs.
     */
    public static function markSent(string $finishedAt): void
    {
        try {
            Cache::put(self::sentKey(), $finishedAt, now()->addDays(self::SENT_DAYS));
        } catch (\Throwable $e) {
            // Without a cache the logs are sent with every report; the hub keeps each run once
        }
    }

    /**
     * The newest finished_at among the runs of a report, or null without any.
     */
    public static function newestFinishedAt(array $runs): ?string
    {
        $times = array_filter(array_map(fn ($run) => is_array($run) ? ($run['finished_at'] ?? null) : null, $runs), 'is_string');

        return $times === [] ? null : max($times);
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
     * Runs from every job's log that finished after the last run the hub
     * accepted, oldest first, the newest MAX_RUNS of them.
     */
    private function getRuns(): array
    {
        try {
            $directory = self::directory();

            if (!is_dir($directory)) {
                return [];
            }

            $log = new RunLog($directory);
            $after = self::lastSent();
            $runs = [];

            foreach (glob($directory . '/*' . RunLog::SUFFIX) ?: [] as $path) {
                $name = substr(basename($path), 0, -strlen(RunLog::SUFFIX));

                if (!StatusFile::isValidName($name)) {
                    continue;
                }

                foreach ($log->since($name, $after) as $run) {
                    $runs[] = $this->run($name, $run);
                }
            }

            usort($runs, fn (array $a, array $b) => strcmp((string) $a['finished_at'], (string) $b['finished_at']));

            return array_slice($runs, -self::MAX_RUNS);
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to read cron job runs', $e);

            return [];
        }
    }

    /**
     * A logged run's reported fields, typed as the hub expects. The log's file
     * name is the job's name.
     */
    private function run(string $name, array $run): array
    {
        $string = fn (string $key) => is_string($run[$key] ?? null) ? $run[$key] : null;
        $int = fn (string $key) => is_int($run[$key] ?? null) ? $run[$key] : null;

        return [
            'name' => $name,
            'status' => in_array($run['status'] ?? null, ['success', 'failed'], true) ? $run['status'] : null,
            'started_at' => $string('started_at'),
            'finished_at' => $string('finished_at'),
            'duration_ms' => $int('duration_ms'),
            'exit_code' => $int('exit_code'),
        ];
    }

    private static function lastSent(): ?string
    {
        try {
            $sent = Cache::get(self::sentKey());

            return is_string($sent) ? $sent : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Per cron directory, so applications sharing a cache keep apart */
    private static function sentKey(): string
    {
        return self::SENT_KEY_PREFIX . md5(self::directory());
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
