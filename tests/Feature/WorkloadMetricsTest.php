<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

function createQueueTables(): void
{
    Schema::create('jobs', function (Blueprint $table) {
        $table->id();
        $table->string('queue');
        $table->longText('payload');
        $table->unsignedTinyInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });

    Schema::create('failed_jobs', function (Blueprint $table) {
        $table->id();
        $table->string('uuid')->unique();
        $table->text('connection');
        $table->text('queue');
        $table->longText('payload');
        $table->longText('exception');
        $table->timestamp('failed_at')->useCurrent();
    });
}

function queueJob(int $createdAt): void
{
    DB::table('jobs')->insert([
        'queue' => 'default', 'payload' => '{}', 'attempts' => 0,
        'available_at' => $createdAt, 'created_at' => $createdAt,
    ]);
}

it('reports zero jobs when the queue tables do not exist', function () {
    expect(metric('workload'))->toBe([
        'queue_driver' => 'sync',
        'failed_jobs' => 0,
        'pending_jobs' => 0,
        'processed_today' => 0,
    ]);
});

it('counts pending, failed and today\'s jobs', function () {
    createQueueTables();
    queueJob(today()->getTimestamp() + 60);
    queueJob(now()->getTimestamp());
    queueJob(today()->subDay()->getTimestamp());
    DB::table('failed_jobs')->insert([
        'uuid' => 'a', 'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => 'boom',
    ]);

    $workload = metric('workload');

    expect($workload['pending_jobs'])->toBe(3)
        ->and($workload['processed_today'])->toBe(2)
        ->and($workload['failed_jobs'])->toBe(1);
});

it('reports the configured queue driver', function () {
    config(['queue.default' => 'redis']);

    expect(metric('workload')['queue_driver'])->toBe('redis');
});

it('counts jobs in the configured tables and connections', function (string $default) {
    config([
        'database.connections.central' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        'queue.default' => $default,
        'queue.connections.database' => ['driver' => 'database', 'connection' => 'central', 'table' => 'queued_jobs', 'queue' => 'default'],
        'queue.failed.database' => 'central',
        'queue.failed.table' => 'dead_jobs',
    ]);
    Schema::connection('central')->create('queued_jobs', function (Blueprint $table) {
        $table->id();
        $table->unsignedInteger('created_at');
    });
    Schema::connection('central')->create('dead_jobs', function (Blueprint $table) {
        $table->id();
    });
    DB::connection('central')->table('queued_jobs')->insert([
        ['created_at' => now()->getTimestamp()],
        ['created_at' => today()->subDay()->getTimestamp()],
    ]);
    DB::connection('central')->table('dead_jobs')->insert([['id' => 1], ['id' => 2], ['id' => 3]]);

    // Tables with the default names on the default connection are not the ones in use
    createQueueTables();
    queueJob(now()->getTimestamp());

    $workload = metric('workload');

    expect($workload['pending_jobs'])->toBe(2)
        ->and($workload['processed_today'])->toBe(1)
        ->and($workload['failed_jobs'])->toBe(3);
})->with([
    'database queue' => 'database',
    'another default queue' => 'redis',
]);
