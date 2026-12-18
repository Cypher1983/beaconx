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
            'schedule' => null,
            'overdue' => null,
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
            'schedule' => null,
            'overdue' => null,
        ],
    ]);
});

it('reports no jobs without a status directory', function () {
    expect(metric('cron'))->toBe(['jobs' => [], 'runs' => []]);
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
        'schedule' => null,
        'overdue' => null,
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

it('reports a job that ran on schedule as not overdue', function () {
    config(['beacon.cron_jobs' => ['backup' => '* * * * *']]);
    $this->status->write('backup', cronRecord(['started_at' => gmdate('Y-m-d\TH:i:s\Z')]));

    expect(metric('cron.jobs')[0])->toMatchArray([
        'schedule' => '* * * * *',
        'overdue' => false,
    ]);
});

it('reports a job that missed its schedule as overdue', function () {
    config(['beacon.cron_jobs' => ['backup' => ['schedule' => '* * * * *', 'grace' => 1]]]);
    $this->status->write('backup', cronRecord(['started_at' => gmdate('Y-m-d\TH:i:s\Z', time() - 600)]));

    expect(metric('cron.jobs')[0]['overdue'])->toBeTrue();
});

it('reports a configured job that has never run as overdue', function () {
    config(['beacon.cron_jobs' => ['reports' => '0 * * * *']]);
    $this->status->write('backup', cronRecord());

    expect(metric('cron.jobs'))->toHaveCount(2)
        ->and(metric('cron.jobs')[1])->toBe([
            'name' => 'reports',
            'status' => null,
            'started_at' => null,
            'finished_at' => null,
            'duration_ms' => null,
            'exit_code' => null,
            'last_success_at' => null,
            'hostname' => null,
            'schedule' => '0 * * * *',
            'overdue' => true,
        ]);
});

it('reports overdue as null and warns for a schedule it cannot read', function () {
    Log::spy();
    config(['beacon.cron_jobs' => ['backup' => 'every night']]);
    $this->status->write('backup', cronRecord());

    expect(metric('cron.jobs')[0])->toMatchArray(['schedule' => 'every night', 'overdue' => null]);

    Log::shouldHaveReceived('warning')
        ->withArgs(fn ($message, $context) => $message === 'BeaconX: Failed to check cron schedule'
            && str_contains($context['error'], 'backup'))
        ->once();
});

it('ignores and warns about cron_jobs entries it cannot use', function () {
    Log::spy();
    config(['beacon.cron_jobs' => ['../backup' => '* * * * *', 'reports' => ['grace' => 5]]]);

    expect(metric('cron.jobs'))->toBe([]);

    // Once: the same message is throttled
    Log::shouldHaveReceived('warning')
        ->withArgs(fn ($message) => $message === 'BeaconX: Ignoring invalid cron_jobs entry')
        ->once();
});

it('reports no jobs and warns when the status cannot be read', function () {
    Log::spy();

    // Not a path: directory() fails with a TypeError
    config(['beacon.cron_dir' => ['not', 'a', 'path']]);

    expect(metric('cron'))->toBe(['jobs' => [], 'runs' => []]);

    Log::shouldHaveReceived('warning')
        ->withArgs(fn ($message) => $message === 'BeaconX: Failed to read cron job status')
        ->once();
});
