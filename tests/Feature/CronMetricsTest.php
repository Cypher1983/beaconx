<?php

use Illuminate\Support\Facades\Log;
use WatchTowerX\BeaconX\Cron\StatusFile;
use WatchTowerX\BeaconX\Metrics\CronMetrics;

beforeEach(function () {
    $this->directory = sys_get_temp_dir() . '/beaconx-cron-' . bin2hex(random_bytes(4));
    config(['beacon.cron_dir' => $this->directory]);
    $this->status = new StatusFile($this->directory);
});

afterEach(function () {
    if (is_dir($this->directory)) {
        // scandir(), not glob(): one test leaves a hidden file
        foreach (array_diff(scandir($this->directory), ['.', '..']) as $file) {
            unlink($this->directory . '/' . $file);
        }

        rmdir($this->directory);
    }
});

function cronRecord(array $overrides = []): array
{
    return array_merge([
        'name' => 'backup',
        'status' => 'success',
        'started_at' => '2026-12-09T02:00:00Z',
        'finished_at' => '2026-12-09T02:03:12Z',
        'duration_ms' => 192000,
        'exit_code' => 0,
        'pid' => 4242,
        'hostname' => 'web-1',
        'last_success_at' => '2026-12-09T02:03:12Z',
    ], $overrides);
}

it('reports each wrapped job, sorted by name', function () {
    $this->status->write('reports', cronRecord(['name' => 'reports', 'status' => 'failed', 'exit_code' => 2]));
    $this->status->write('backup', cronRecord());

    expect(metric('cron.jobs'))->toBe([
        [
            'name' => 'backup',
            'status' => 'success',
            'started_at' => '2026-12-09T02:00:00Z',
            'finished_at' => '2026-12-09T02:03:12Z',
            'duration_ms' => 192000,
            'exit_code' => 0,
            'last_success_at' => '2026-12-09T02:03:12Z',
            'hostname' => 'web-1',
        ],
        [
            'name' => 'reports',
            'status' => 'failed',
            'started_at' => '2026-12-09T02:00:00Z',
            'finished_at' => '2026-12-09T02:03:12Z',
            'duration_ms' => 192000,
            'exit_code' => 2,
            'last_success_at' => '2026-12-09T02:03:12Z',
            'hostname' => 'web-1',
        ],
    ]);
});

it('reports no jobs without a status directory', function () {
    expect(metric('cron'))->toBe(['jobs' => []]);
});

it('reads the default directory in storage', function () {
    config(['beacon.cron_dir' => null]);

    expect(CronMetrics::directory())->toBe(storage_path('beaconx/cron'));
});

it('takes the name from the file, not its contents', function () {
    $this->status->write('backup', cronRecord(['name' => 'something-else']));

    expect(metric('cron.jobs')[0]['name'])->toBe('backup');
});

it('reports fields of the wrong type as null', function () {
    $this->status->write('backup', [
        'status' => 'exploded',
        'started_at' => 12345,
        'duration_ms' => '192000',
        'exit_code' => null,
        'hostname' => ['web-1'],
    ]);

    expect(metric('cron.jobs'))->toBe([[
        'name' => 'backup',
        'status' => null,
        'started_at' => null,
        'finished_at' => null,
        'duration_ms' => null,
        'exit_code' => null,
        'last_success_at' => null,
        'hostname' => null,
    ]]);
});

it('skips files that are not status records', function () {
    $this->status->write('backup', cronRecord());
    file_put_contents($this->directory . '/broken.json', 'not json');
    file_put_contents($this->directory . '/.hidden.json', json_encode(cronRecord()));
    file_put_contents($this->directory . '/backup.json.1a2b3c4d.tmp', json_encode(cronRecord()));

    expect(array_column(metric('cron.jobs'), 'name'))->toBe(['backup']);
});

it('reports a job as running while its wrapper runs', function () {
    $this->status->write('backup', cronRecord([
        'status' => 'running',
        'pid' => getmypid(),
        'hostname' => gethostname(),
    ]));

    expect(metric('cron.jobs')[0]['status'])->toBe('running');
});

it('reports a job as interrupted when its wrapper is gone', function () {
    // The pid of a process that has exited
    $process = proc_open([PHP_BINARY, '-r', 'exit(0);'], [], $pipes);
    $pid = proc_get_status($process)['pid'];
    proc_close($process);

    $this->status->write('backup', cronRecord([
        'status' => 'running',
        'pid' => $pid,
        'hostname' => gethostname(),
    ]));

    expect(metric('cron.jobs')[0]['status'])->toBe('interrupted');
})->skip(PHP_OS_FAMILY === 'Windows', 'Processes are not checked on Windows');

it('leaves a running job on another host as running', function () {
    $this->status->write('backup', cronRecord([
        'status' => 'running',
        'pid' => 999999,
        'hostname' => 'another-' . gethostname(),
    ]));

    expect(metric('cron.jobs')[0]['status'])->toBe('running');
});

it('reports no jobs and warns when the status cannot be read', function () {
    Log::spy();

    // Not a path: directory() fails with a TypeError
    config(['beacon.cron_dir' => ['not', 'a', 'path']]);

    expect(metric('cron'))->toBe(['jobs' => []]);

    Log::shouldHaveReceived('warning')
        ->withArgs(fn ($message) => $message === 'BeaconX: Failed to read cron job status')
        ->once();
});
