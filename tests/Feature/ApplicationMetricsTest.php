<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use WatchTowerX\BeaconX\Metrics\CacheMetrics;

it('reports cache stats for a non-Redis driver', function () {
    expect(metric('cache'))->toBe(['driver' => 'array', 'size' => 0, 'hits' => 0, 'misses' => 0, 'server_version' => null]);
});

it('reads the Redis version from INFO, as phpredis and predis return it', function (mixed $info, ?string $version) {
    expect(CacheMetrics::redisVersion($info))->toBe($version);
})->with([
    'phpredis (flat)' => [['redis_version' => '7.2.5', 'keyspace_hits' => 3], '7.2.5'],
    'predis (by section)' => [['Server' => ['redis_version' => '6.0.16'], 'Stats' => []], '6.0.16'],
    'no version' => [['keyspace_hits' => 3], null],
    'blank' => [['redis_version' => ' '], null],
    'not an array' => [false, null],
]);

it('averages response times from the last hour of request logs', function () {
    expect(metric('performance.avg_response_time'))->toEqual(0);

    Schema::create('request_logs', function (Blueprint $table) {
        $table->id();
        $table->float('response_time');
        $table->timestamp('created_at');
    });
    DB::table('request_logs')->insert([
        ['response_time' => 100, 'created_at' => now()->subMinutes(5)],
        ['response_time' => 250.5, 'created_at' => now()->subMinutes(30)],
        ['response_time' => 9999, 'created_at' => now()->subHours(2)],
    ]);

    expect(metric('performance.avg_response_time'))->toBe(175.25);
});

it('counts database sessions active in the last 30 minutes', function () {
    config(['session.driver' => 'database']);
    expect(metric('sessions.active'))->toBe(0);

    Schema::create('sessions', function (Blueprint $table) {
        $table->string('id')->primary();
        $table->integer('last_activity');
    });
    DB::table('sessions')->insert([
        ['id' => 'a', 'last_activity' => now()->subMinutes(5)->timestamp],
        ['id' => 'b', 'last_activity' => now()->subMinutes(29)->timestamp],
        ['id' => 'c', 'last_activity' => now()->subHour()->timestamp],
    ]);

    expect(metric('sessions.active'))->toBe(2);
});

it('counts database sessions in the configured table and connection', function () {
    config([
        'database.connections.central' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        'session.driver' => 'database',
        'session.connection' => 'central',
        'session.table' => 'user_sessions',
    ]);
    Schema::connection('central')->create('user_sessions', function (Blueprint $table) {
        $table->string('id')->primary();
        $table->integer('last_activity');
    });
    DB::connection('central')->table('user_sessions')->insert([
        ['id' => 'a', 'last_activity' => now()->subMinutes(5)->timestamp],
        ['id' => 'b', 'last_activity' => now()->subHour()->timestamp],
    ]);

    // A sessions table on the default connection is not the one in use
    Schema::create('sessions', function (Blueprint $table) {
        $table->string('id')->primary();
        $table->integer('last_activity');
    });
    DB::table('sessions')->insert(['id' => 'x', 'last_activity' => now()->timestamp]);
    DB::table('sessions')->insert(['id' => 'y', 'last_activity' => now()->timestamp]);

    expect(metric('sessions.active'))->toBe(1);
});

it('counts recently modified file sessions and skips dotfiles', function () {
    $dir = sys_get_temp_dir() . '/beaconx-sessions-' . uniqid();
    mkdir($dir);
    touch("{$dir}/recent");
    touch("{$dir}/stale", time() - 3600);
    touch("{$dir}/.gitignore");
    config(['session.driver' => 'file', 'session.files' => $dir]);

    try {
        expect(metric('sessions.active'))->toBe(1);
    } finally {
        File::deleteDirectory($dir);
    }
});

it('reports zero sessions for drivers it cannot count', function (string $driver) {
    config(['session.driver' => $driver]);

    expect(metric('sessions.active'))->toBe(0);
})->with(['redis', 'array', 'cookie']);

it('reports the size of each log file', function () {
    $log = storage_path('logs/beaconx-test.log');
    File::ensureDirectoryExists(dirname($log));
    file_put_contents($log, str_repeat('x', 1234));

    try {
        expect(metric('logs'))->toHaveKey('beaconx-test.log', 1234);
    } finally {
        @unlink($log);
    }
});
