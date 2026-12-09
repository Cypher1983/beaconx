<?php

beforeEach(function () {
    $this->directory = sys_get_temp_dir() . '/beaconx-cron-' . bin2hex(random_bytes(4));
});

afterEach(function () {
    array_map('unlink', glob($this->directory . '/*') ?: []);

    if (is_dir($this->directory)) {
        rmdir($this->directory);
    }
});

/**
 * Run bin/beaconx-cron as cron would, returning its exit code and output.
 *
 * @return array{0: int, 1: string, 2: string} exit code, stdout, stderr
 */
function runBeaconxCron(string ...$arguments): array
{
    $process = proc_open(
        [PHP_BINARY, dirname(__DIR__, 2) . '/bin/beaconx-cron', ...$arguments],
        [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
        $pipes,
    );

    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);

    return [proc_close($process), $stdout, $stderr];
}

it('runs the job, passes its output and exit code on, and records it', function () {
    [$exitCode, $stdout] = runBeaconxCron(
        '--dir=' . $this->directory,
        'backup',
        '--',
        PHP_BINARY,
        '-r',
        'echo "backed up"; exit(4);',
    );

    expect($exitCode)->toBe(4)
        ->and($stdout)->toBe('backed up')
        ->and(json_decode(file_get_contents($this->directory . '/backup.json'), true))
        ->toMatchArray(['name' => 'backup', 'status' => 'failed', 'exit_code' => 4]);
});

it('prints usage for a wrong invocation', function () {
    [$exitCode, , $stderr] = runBeaconxCron('backup');

    expect($exitCode)->toBe(64)
        ->and($stderr)->toContain('Usage: beaconx-cron');
});
