<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use WatchTowerX\BeaconX\Beacon;

beforeEach(function () {
    config(['beacon.hub_url' => 'https://hub.test/api/beacon', 'beacon.token' => 'secret-token']);

    // A fixed payload keeps these tests independent of the (slow) collectors
    $this->mock(Beacon::class)
        ->shouldReceive('emit')
        ->andReturn(['identity' => 'BeaconX Tests', 'meta' => ['collected_at' => '2026-01-01T00:00:00Z']]);
});

it('fails when the hub URL or token is missing', function (string $key) {
    Http::fake();
    config(["beacon.{$key}" => null]);

    $this->artisan('beacon:transmit')
        ->expectsOutputToContain('Hub URL or Token not found')
        ->assertFailed();

    Http::assertNothingSent();
})->with(['hub_url', 'token']);

it('posts the payload with the token and user agent', function () {
    Http::fake(['*' => Http::response('ok', 200)]);

    $this->artisan('beacon:transmit')->assertSuccessful();

    Http::assertSent(function (Request $request) {
        return $request->method() === 'POST'
            && $request->url() === 'https://hub.test/api/beacon'
            && $request->header('X-Beacon-Token') === ['secret-token']
            && $request->header('User-Agent') === ['BeaconX/' . (Beacon::version() ?? 'unknown')]
            && $request->data() === ['identity' => 'BeaconX Tests', 'meta' => ['collected_at' => '2026-01-01T00:00:00Z']];
    });
});

it('fails on a non-2xx response and shows the body', function () {
    Http::fake(['*' => Http::response('invalid token', 401)]);

    $this->artisan('beacon:transmit')
        ->expectsOutputToContain('Status: 401')
        ->expectsOutputToContain('invalid token')
        ->assertFailed();
});

it('prints the payload without sending it on --dry-run', function () {
    Http::fake();
    config(['beacon.hub_url' => null, 'beacon.token' => null]);

    expect(Artisan::call('beacon:transmit', ['--dry-run' => true]))->toBe(0)
        ->and(json_decode(Artisan::output(), true))
        ->toBe(['identity' => 'BeaconX Tests', 'meta' => ['collected_at' => '2026-01-01T00:00:00Z']]);

    Http::assertNothingSent();
});

it('fails when the request throws', function () {
    Http::fake(fn () => throw new RuntimeException('connection refused'));

    $this->artisan('beacon:transmit')
        ->expectsOutputToContain('connection refused')
        ->assertFailed();
});
