<?php

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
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

it('refuses to send the token to a hub that is not https', function () {
    Log::spy();
    Http::fake();
    config(['beacon.hub_url' => 'http://hub.test/api/beacon']);

    $this->artisan('beacon:transmit')
        ->expectsOutputToContain('must start with https://')
        ->assertFailed();

    Http::assertNothingSent();
    Log::shouldHaveReceived('warning')->once()->with('BeaconX: Hub URL is not https', ['scheme' => 'http']);
});

it('sends to a hub that is not https when explicitly allowed', function () {
    Http::fake(['*' => Http::response('ok', 200)]);
    config(['beacon.hub_url' => 'http://hub.test/api/beacon', 'beacon.allow_insecure_hub' => true]);

    $this->artisan('beacon:transmit')->assertSuccessful();

    Http::assertSent(fn (Request $request) => $request->url() === 'http://hub.test/api/beacon');
});

it('accepts an https scheme in any case', function () {
    Http::fake(['*' => Http::response('ok', 200)]);
    config(['beacon.hub_url' => 'HTTPS://hub.test/api/beacon']);

    $this->artisan('beacon:transmit')->assertSuccessful();
});

it('verifies the hub certificate by default', function () {
    $options = null;
    Http::fake(function (Request $request, array $requestOptions) use (&$options) {
        $options = $requestOptions;

        return Http::response('ok', 200);
    });

    $this->artisan('beacon:transmit')->assertSuccessful();

    expect($options['verify'] ?? true)->not->toBeFalse();
});

it('skips certificate verification when turned off', function () {
    $options = null;
    Http::fake(function (Request $request, array $requestOptions) use (&$options) {
        $options = $requestOptions;

        return Http::response('ok', 200);
    });
    config(['beacon.verify_ssl' => false]);

    $this->artisan('beacon:transmit')->assertSuccessful();

    expect($options['verify'])->toBeFalse();
});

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

it('does not follow redirects, so the token is not forwarded', function () {
    $options = null;
    Http::fake(function (Request $request, array $requestOptions) use (&$options) {
        $options = $requestOptions;

        return Http::response('ok', 200);
    });

    $this->artisan('beacon:transmit')->assertSuccessful();

    expect($options['allow_redirects'])->toBeFalse();
});

it('fails on a redirect without retrying it', function () {
    Sleep::fake();
    Log::spy();
    Http::fake(['*' => Http::response('', 307, ['Location' => 'http://other-host.test/collect'])]);

    $this->artisan('beacon:transmit')
        ->expectsOutputToContain('Status: 307')
        ->assertFailed();

    Http::assertSentCount(1);
    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'other-host.test'));
    Log::shouldHaveReceived('error')->once()
        ->with('BeaconX: Hub rejected the signal (HTTP 307)', ['response' => '']);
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

it('retries when the hub answers with a server error', function () {
    Sleep::fake();
    Http::fake(['*' => Http::sequence()->push('overloaded', 503)->push('ok', 200)]);

    $this->artisan('beacon:transmit')->assertSuccessful();

    Http::assertSentCount(2);
});

it('retries when the hub cannot be reached', function () {
    Sleep::fake();
    $attempts = 0;
    Http::fake(function () use (&$attempts) {
        if (++$attempts === 1) {
            throw new ConnectionException('connection refused');
        }

        return Http::response('ok', 200);
    });

    $this->artisan('beacon:transmit')->assertSuccessful();

    expect($attempts)->toBe(2);
});

it('gives up after the configured retries', function () {
    Sleep::fake();
    config(['beacon.retries' => 1]);
    Http::fake(['*' => Http::response('overloaded', 503)]);

    $this->artisan('beacon:transmit')
        ->expectsOutputToContain('Status: 503')
        ->assertFailed();

    Http::assertSentCount(2);
});

it('does not retry a response that would fail the same way again', function () {
    Sleep::fake();
    Http::fake(['*' => Http::response('invalid data', 422)]);

    $this->artisan('beacon:transmit')->assertFailed();

    Http::assertSentCount(1);
});

it('sends once when retries are disabled', function () {
    Sleep::fake();
    config(['beacon.retries' => 0]);
    Http::fake(['*' => Http::response('overloaded', 503)]);

    $this->artisan('beacon:transmit')->assertFailed();

    Http::assertSentCount(1);
});

it('logs a rejected signal with the status and response', function () {
    Log::spy();
    Http::fake(['*' => Http::response('invalid token', 401)]);

    $this->artisan('beacon:transmit')->assertFailed();

    Log::shouldHaveReceived('error')->once()
        ->with('BeaconX: Hub rejected the signal (HTTP 401)', ['response' => 'invalid token']);
});

it('logs a request that throws', function () {
    Log::spy();
    Http::fake(fn () => throw new RuntimeException('connection refused'));

    $this->artisan('beacon:transmit')->assertFailed();

    Log::shouldHaveReceived('error')->once()
        ->with('BeaconX: Failed to transmit signal', ['error' => 'connection refused']);
});

it('logs a missing hub URL or token', function () {
    Log::spy();
    config(['beacon.token' => null]);

    $this->artisan('beacon:transmit')->assertFailed();

    Log::shouldHaveReceived('warning')->once()->with('BeaconX: Hub URL or token not configured', []);
});

it('logs a repeated failure once per throttle window', function () {
    Log::spy();
    Http::fake(['*' => Http::response('invalid token', 401)]);

    $this->artisan('beacon:transmit')->assertFailed();
    $this->artisan('beacon:transmit')->assertFailed();
    $this->artisan('beacon:transmit')->assertFailed();

    Log::shouldHaveReceived('error')->once();
});

it('logs nothing when the signal is received', function () {
    Log::spy();
    Http::fake(['*' => Http::response('ok', 200)]);

    $this->artisan('beacon:transmit')->assertSuccessful();

    Log::shouldNotHaveReceived('error');
    Log::shouldNotHaveReceived('warning');
});

it('remembers that the hub accepted the package list', function () {
    Http::fake(['*' => Http::response('ok', 200)]);
    config(['beacon.composer_lock' => '/beaconx-test/composer.lock', 'cache.default' => 'array']);
    $this->mock(Beacon::class)->shouldReceive('emit')->andReturn([
        'identity' => 'BeaconX Tests',
        'composer' => ['content_hash' => str_repeat('c', 32), 'packages' => [['name' => 'vendor/a', 'version' => '1.0.0']]],
    ]);

    $this->artisan('beacon:transmit')->assertSuccessful();

    expect(Cache::get('beaconx:composer:sent:' . md5('/beaconx-test/composer.lock')))->toBe(str_repeat('c', 32));
});

it('remembers that the hub accepted the npm package list', function () {
    Http::fake(['*' => Http::response('ok', 200)]);
    config(['beacon.npm_lock' => '/beaconx-test/package-lock.json', 'cache.default' => 'array']);
    $this->mock(Beacon::class)->shouldReceive('emit')->andReturn([
        'identity' => 'BeaconX Tests',
        'npm' => ['content_hash' => str_repeat('d', 64), 'packages' => [['name' => 'axios', 'version' => '1.7.9']]],
    ]);

    $this->artisan('beacon:transmit')->assertSuccessful();

    expect(Cache::get('beaconx:npm:sent:' . md5('/beaconx-test/package-lock.json')))->toBe(str_repeat('d', 64));
});

it('does not remember an npm hash sent without its list', function () {
    Http::fake(['*' => Http::response('ok', 200)]);
    config(['beacon.npm_lock' => '/beaconx-test/package-lock.json', 'cache.default' => 'array']);
    $this->mock(Beacon::class)->shouldReceive('emit')->andReturn([
        'identity' => 'BeaconX Tests',
        'npm' => ['content_hash' => str_repeat('d', 64), 'packages' => null],
    ]);

    $this->artisan('beacon:transmit')->assertSuccessful();

    expect(Cache::get('beaconx:npm:sent:' . md5('/beaconx-test/package-lock.json')))->toBeNull();
});

it('keeps sending the package list while the hub rejects the report', function () {
    Http::fake(['*' => Http::response('nope', 422)]);
    config(['beacon.composer_lock' => '/beaconx-test/composer.lock', 'cache.default' => 'array']);
    $this->mock(Beacon::class)->shouldReceive('emit')->andReturn([
        'identity' => 'BeaconX Tests',
        'composer' => ['content_hash' => str_repeat('c', 32), 'packages' => [['name' => 'vendor/a', 'version' => '1.0.0']]],
    ]);

    $this->artisan('beacon:transmit')->assertFailed();

    expect(Cache::get('beaconx:composer:sent:' . md5('/beaconx-test/composer.lock')))->toBeNull();
});

it('remembers the newest cron run the hub accepted', function () {
    Http::fake(['*' => Http::response('ok', 200)]);
    config(['beacon.cron_dir' => '/beaconx-test/cron', 'cache.default' => 'array']);
    $this->mock(Beacon::class)->shouldReceive('emit')->andReturn([
        'identity' => 'BeaconX Tests',
        'cron' => ['jobs' => [], 'runs' => [
            ['name' => 'backup', 'finished_at' => '2026-12-09T02:03:12Z'],
            ['name' => 'sync', 'finished_at' => '2026-12-09T02:05:00Z'],
        ]],
    ]);

    $this->artisan('beacon:transmit')->assertSuccessful();

    expect(Cache::get('beaconx:cron:runs-sent:' . md5('/beaconx-test/cron')))->toBe('2026-12-09T02:05:00Z');
});

it('does not remember cron runs the hub rejected', function () {
    Http::fake(['*' => Http::response('no', 500)]);
    config(['beacon.cron_dir' => '/beaconx-test/cron', 'cache.default' => 'array', 'beacon.retries' => 0]);
    $this->mock(Beacon::class)->shouldReceive('emit')->andReturn([
        'identity' => 'BeaconX Tests',
        'cron' => ['jobs' => [], 'runs' => [['name' => 'backup', 'finished_at' => '2026-12-09T02:03:12Z']]],
    ]);

    $this->artisan('beacon:transmit')->assertFailed();

    expect(Cache::get('beaconx:cron:runs-sent:' . md5('/beaconx-test/cron')))->toBeNull();
});
