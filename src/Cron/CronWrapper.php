<?php

namespace WatchTowerX\BeaconX\Cron;

use InvalidArgumentException;
use Throwable;

/**
 * Runs a cron job and records its outcome in a status file, and each
 * finished run in the job's run log, for
 *
 *   beaconx-cron [--dir=PATH] <name> -- <command> [arguments...]
 *
 * The job runs without a shell, with the wrapper's stdin, stdout and stderr,
 * and its exit code becomes the wrapper's, so cron mail and `&&` chains work
 * as before. Recording never stops the job: if the status file cannot be
 * written, a warning goes to stderr and the job runs anyway. The command line
 * is never recorded, because its arguments can hold secrets.
 *
 * Runs without Laravel, so it uses plain PHP only.
 */
class CronWrapper
{
    /** Exit code for a wrong invocation (BSD EX_USAGE) */
    public const USAGE_ERROR = 64;

    /** Exit code when the command cannot be started, as a shell reports it */
    public const NOT_STARTED = 127;

    public const USAGE = 'Usage: beaconx-cron [--dir=PATH] <name> -- <command> [arguments...]';

    private RunLog $runs;

    /**
     * @param array $stdio Descriptors the job runs with: stdin, stdout, stderr
     * @param RunLog|null $runs Where finished runs go; beside the status files by default
     */
    public function __construct(private StatusFile $status, private array $stdio = [], ?RunLog $runs = null)
    {
        $this->stdio = $stdio ?: [STDIN, STDOUT, STDERR];
        $this->runs = $runs ?? new RunLog($status->directory());
    }

    /**
     * Run from the command line: parse the arguments, run the job and return
     * the exit code to leave with.
     *
     * @param string $defaultDirectory Status directory without --dir or WATCHTOWER_CRON_DIR
     */
    public static function main(array $argv, string $defaultDirectory, array $stdio = []): int
    {
        $stderr = $stdio[2] ?? STDERR;

        try {
            [$name, $directory, $command] = self::parseArguments(array_slice($argv, 1));
        } catch (InvalidArgumentException $e) {
            fwrite($stderr, "beaconx-cron: {$e->getMessage()}\n" . self::USAGE . "\n");

            return self::USAGE_ERROR;
        }

        $directory ??= getenv('WATCHTOWER_CRON_DIR') ?: $defaultDirectory;

        return (new self(new StatusFile($directory), $stdio))->run($name, $command);
    }

    /**
     * @return array{0: string, 1: ?string, 2: list<string>} name, directory, command
     *
     * @throws InvalidArgumentException
     */
    public static function parseArguments(array $arguments): array
    {
        $directory = null;
        $name = null;

        while ($arguments !== []) {
            $argument = array_shift($arguments);

            if ($argument === '--') {
                break;
            }

            if (str_starts_with($argument, '--dir=')) {
                $directory = substr($argument, 6);
            } elseif (str_starts_with($argument, '-') || $name !== null) {
                throw new InvalidArgumentException("unexpected argument {$argument}");
            } else {
                $name = $argument;
            }
        }

        if ($name === null) {
            throw new InvalidArgumentException('missing job name');
        }

        if (!StatusFile::isValidName($name)) {
            throw new InvalidArgumentException("invalid job name {$name} (letters, digits, '.', '-' and '_' only)");
        }

        if ($directory === '') {
            throw new InvalidArgumentException('empty --dir');
        }

        if ($arguments === []) {
            throw new InvalidArgumentException('missing command after --');
        }

        return [$name, $directory, array_values($arguments)];
    }

    /**
     * Run the job, record it, and return its exit code.
     */
    public function run(string $name, array $command): int
    {
        $previous = $this->read($name);
        $started = hrtime(true);

        $record = [
            'name' => $name,
            'status' => 'running',
            'started_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'finished_at' => null,
            'duration_ms' => null,
            'exit_code' => null,
            'pid' => getmypid() ?: null,
            'hostname' => gethostname() ?: null,
            'last_success_at' => $previous['last_success_at'] ?? null,
        ];

        $this->write($name, $record);

        $exitCode = $this->execute($command);

        $record['status'] = $exitCode === 0 ? 'success' : 'failed';
        $record['finished_at'] = gmdate('Y-m-d\TH:i:s\Z');
        $record['duration_ms'] = intdiv(hrtime(true) - $started, 1_000_000);
        $record['exit_code'] = $exitCode;

        if ($exitCode === 0) {
            $record['last_success_at'] = $record['finished_at'];
        }

        $this->write($name, $record);
        $this->append($name, $record);

        return $exitCode;
    }

    /**
     * Run the command to completion. A job killed by a signal exits with
     * 128 + the signal number, as a shell reports it.
     */
    private function execute(array $command): int
    {
        $process = @proc_open($command, $this->stdio, $pipes);

        if (!is_resource($process)) {
            $this->warn('cannot start ' . $command[0]);

            return self::NOT_STARTED;
        }

        // proc_get_status() reports the exit code once, on the first call
        // after the job exits, so poll it rather than rely on proc_close()
        while (($status = proc_get_status($process))['running']) {
            usleep(20_000);
        }

        proc_close($process);

        if ($status['signaled']) {
            return 128 + $status['termsig'];
        }

        return $status['exitcode'];
    }

    private function read(string $name): ?array
    {
        try {
            return $this->status->read($name);
        } catch (Throwable) {
            return null;
        }
    }

    private function write(string $name, array $record): void
    {
        try {
            $this->status->write($name, $record);
        } catch (Throwable $e) {
            $this->warn("cannot record the run ({$e->getMessage()})");
        }
    }

    private function append(string $name, array $record): void
    {
        try {
            $this->runs->append($name, $record);
        } catch (Throwable $e) {
            $this->warn("cannot record the run in its log ({$e->getMessage()})");
        }
    }

    private function warn(string $message): void
    {
        fwrite($this->stdio[2], "beaconx-cron: {$message}\n");
    }
}
