<?php

use WatchTowerX\BeaconX\Cron\CronWrapper;
use WatchTowerX\BeaconX\Cron\StatusFile;

beforeEach(function () {
    $this->work = sys_get_temp_dir() . '/beaconx-cron-' . bin2hex(random_bytes(4));
    mkdir($this->work);
    $this->directory = $this->work . '/status';
    $this->status = new StatusFile($this->directory);

    // The job's stdin, stdout and stderr, as files the test can read
    $this->stdio = [
        fopen($this->work . '/stdin', 'w+'),
        fopen($this->work . '/stdout', 'w+'),
        fopen($this->work . '/stderr', 'w+'),
    ];

    $this->wrapper = new CronWrapper($this->status, $this->stdio);

    // A job that runs PHP code, with any arguments in $argv
    $this->php = fn (string $code, string ...$arguments) => [PHP_BINARY, '-r', $code, ...$arguments];
    $this->output = fn (int $descriptor) => file_get_contents($this->work . ($descriptor === 1 ? '/stdout' : '/stderr'));
});

afterEach(function () {
    array_map('fclose', $this->stdio);

    $remove = function (string $path) use (&$remove) {
        if (is_dir($path)) {
            array_map($remove, glob($path . '/*') ?: []);
            rmdir($path);
        } elseif (file_exists($path)) {
            unlink($path);
        }
    };

    $remove($this->work);
});

it('records a successful run', function () {
    $exitCode = $this->wrapper->run('backup', ($this->php)('exit(0);'));

    $record = $this->status->read('backup');

    expect($exitCode)->toBe(0)
        ->and($record)->toMatchArray(['name' => 'backup', 'status' => 'success', 'exit_code' => 0])
        ->and($record['started_at'])->toMatch('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/')
        ->and($record['finished_at'])->toMatch('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/')
        ->and($record['duration_ms'])->toBeInt()->toBeGreaterThanOrEqual(0)
        ->and($record['last_success_at'])->toBe($record['finished_at']);
});

it('records a failed run and passes its exit code on', function () {
    $exitCode = $this->wrapper->run('backup', ($this->php)('exit(3);'));

    expect($exitCode)->toBe(3)
        ->and($this->status->read('backup'))->toMatchArray([
            'status' => 'failed',
            'exit_code' => 3,
            'last_success_at' => null,
        ]);
});

it('keeps the last success through a failed run', function () {
    $this->wrapper->run('backup', ($this->php)('exit(0);'));
    $succeeded = $this->status->read('backup')['last_success_at'];

    $this->wrapper->run('backup', ($this->php)('exit(1);'));

    expect($this->status->read('backup'))->toMatchArray([
        'status' => 'failed',
        'last_success_at' => $succeeded,
    ]);
});

it('records the job as running while it runs', function () {
    // The job copies its own status file while it is still running
    $this->wrapper->run('backup', ($this->php)(
        'copy($argv[1], $argv[2]);',
        $this->directory . '/backup.json',
        $this->work . '/during.json',
    ));

    expect(json_decode(file_get_contents($this->work . '/during.json'), true))->toMatchArray([
        'status' => 'running',
        'finished_at' => null,
        'exit_code' => null,
        'pid' => getmypid(),
    ]);
});

it('passes the job its arguments and output', function () {
    $this->wrapper->run('backup', ($this->php)(
        'echo $argv[1]; fwrite(STDERR, $argv[2]);',
        'to stdout',
        'to stderr',
    ));

    expect(($this->output)(1))->toBe('to stdout')
        ->and(($this->output)(2))->toBe('to stderr');
});

it('never records the command line', function () {
    $this->wrapper->run('backup', ($this->php)('exit(0);', '--password=hunter2'));

    expect(file_get_contents($this->directory . '/backup.json'))
        ->not->toContain('hunter2')
        ->not->toContain('exit(0)');
});

it('still runs the job when the run cannot be recorded', function () {
    // A file where the status directory should be
    file_put_contents($this->directory, '');

    $exitCode = $this->wrapper->run('backup', ($this->php)('touch($argv[1]); exit(5);', $this->work . '/ran'));

    expect($exitCode)->toBe(5)
        ->and($this->work . '/ran')->toBeFile()
        ->and(($this->output)(2))->toContain('beaconx-cron: cannot record the run');
});

it('records a command that cannot be started as failed', function () {
    $exitCode = $this->wrapper->run('backup', [$this->work . '/no-such-command']);

    expect($exitCode)->toBe(CronWrapper::NOT_STARTED)
        ->and($this->status->read('backup'))->toMatchArray([
            'status' => 'failed',
            'exit_code' => CronWrapper::NOT_STARTED,
        ]);
});

it('reports a job killed by a signal as 128 + the signal', function () {
    $exitCode = $this->wrapper->run('backup', ($this->php)('posix_kill(posix_getpid(), 15);'));

    expect($exitCode)->toBe(128 + 15)
        ->and($this->status->read('backup')['status'])->toBe('failed');
})->skip(PHP_OS_FAMILY === 'Windows' || !function_exists('posix_kill'), 'Needs POSIX signals');

it('parses the name, directory and command', function () {
    expect(CronWrapper::parseArguments(['--dir=/var/cron', 'backup', '--', '/bin/backup', '--full']))
        ->toBe(['backup', '/var/cron', ['/bin/backup', '--full']]);

    expect(CronWrapper::parseArguments(['backup', '--', 'backup.sh']))
        ->toBe(['backup', null, ['backup.sh']]);
});

it('rejects arguments it cannot use', function (array $arguments) {
    CronWrapper::parseArguments($arguments);
})->throws(InvalidArgumentException::class)->with([
    'nothing' => [[]],
    'no command' => [['backup', '--']],
    'no separator' => [['backup', 'backup.sh']],
    'no name' => [['--', 'backup.sh']],
    'invalid name' => [['../backup', '--', 'backup.sh']],
    'unknown option' => [['--verbose', 'backup', '--', 'backup.sh']],
    'empty directory' => [['--dir=', 'backup', '--', 'backup.sh']],
]);

it('prints usage and runs nothing for a wrong invocation', function () {
    $exitCode = CronWrapper::main(['beaconx-cron', 'backup'], $this->directory, $this->stdio);

    expect($exitCode)->toBe(CronWrapper::USAGE_ERROR)
        ->and(($this->output)(2))->toContain(CronWrapper::USAGE)
        ->and($this->directory)->not->toBeDirectory();
});

it('writes to --dir, then WATCHTOWER_CRON_DIR, then the default directory', function () {
    $run = fn (string ...$options) => CronWrapper::main(
        ['beaconx-cron', ...$options, 'backup', '--', PHP_BINARY, '-r', 'exit(0);'],
        $this->work . '/default',
        $this->stdio,
    );

    $run();
    expect($this->work . '/default/backup.json')->toBeFile();

    putenv('WATCHTOWER_CRON_DIR=' . $this->work . '/env');

    try {
        $run();
        expect($this->work . '/env/backup.json')->toBeFile();

        $run('--dir=' . $this->work . '/option');
        expect($this->work . '/option/backup.json')->toBeFile();
    } finally {
        putenv('WATCHTOWER_CRON_DIR');
    }
});
