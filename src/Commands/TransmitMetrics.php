<?php

namespace WatchTowerX\BeaconX\Commands;

use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use WatchTowerX\BeaconX\Beacon;
use WatchTowerX\BeaconX\Metrics\ComposerMetrics;
use WatchTowerX\BeaconX\Metrics\CronMetrics;
use WatchTowerX\BeaconX\Metrics\NpmMetrics;
use WatchTowerX\BeaconX\Support\ThrottledLog;

class TransmitMetrics extends Command
{
    protected $signature = 'beacon:transmit {--dry-run : Print the payload as JSON instead of sending it}';
    protected $description = 'Transmit health signal to WatchTowerX Hub';

    public function handle(Beacon $beacon): int
    {
        if ($this->option('dry-run')) {
            $this->line(json_encode(
                $beacon->emit(),
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
            ));
            return self::SUCCESS;
        }

        $url = config('beacon.hub_url');
        $token = config('beacon.token');

        if (!$url || !$token) {
            $this->error('BeaconX: Hub URL or Token not found in .env');
            ThrottledLog::log('warning', 'BeaconX: Hub URL or token not configured');
            return self::FAILURE;
        }

        // Never send the token in cleartext unless explicitly allowed
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if ($scheme !== 'https' && !config('beacon.allow_insecure_hub')) {
            $this->error('BeaconX: The hub URL must start with https:// (or set WATCHTOWER_ALLOW_INSECURE_HUB=true)');
            ThrottledLog::log('warning', 'BeaconX: Hub URL is not https', ['scheme' => $scheme]);
            return self::FAILURE;
        }

        try {
            $request = Http::withHeaders(['X-Beacon-Token' => $token])
                ->withUserAgent('BeaconX/' . (Beacon::version() ?? 'unknown'))
                ->timeout(10)
                // Never follow a redirect: Guzzle would forward the custom token
                // header to whichever host it names, even over plain HTTP
                ->withoutRedirecting()
                // Try again (after 1s, 2s, ...) when the hub is unreachable or
                // overloaded; other errors would only fail the same way again
                ->retry(
                    max(0, (int) config('beacon.retries', 2)) + 1,
                    fn (int $attempt) => $attempt * 1000,
                    // $e is null for a response that is not an error, e.g. a 3xx
                    fn (?\Throwable $e) => $e instanceof ConnectionException
                        || ($e instanceof RequestException && ($e->response->serverError() || $e->response->status() === 429)),
                    false
                );

            // Skip certificate verification unless enabled (hubs with self-signed certs)
            if (!config('beacon.verify_ssl')) {
                $request = $request->withoutVerifying();
            }

            $payload = $beacon->emit();
            $response = $request->post($url, $payload);

            if ($response->successful()) {
                // The hub has these package lists: send only their hashes until they change
                if (is_array($payload['composer']['packages'] ?? null) && is_string($payload['composer']['content_hash'] ?? null)) {
                    ComposerMetrics::markSent($payload['composer']['content_hash']);
                }
                if (is_array($payload['npm']['packages'] ?? null) && is_string($payload['npm']['content_hash'] ?? null)) {
                    NpmMetrics::markSent($payload['npm']['content_hash']);
                }
                // The hub has these cron runs: send only later ones next time
                if (is_array($payload['cron']['runs'] ?? null) && ($newestRun = CronMetrics::newestFinishedAt($payload['cron']['runs'])) !== null) {
                    CronMetrics::markSent($newestRun);
                }

                $this->info('📡 Signal received by WatchTowerX.');
                return self::SUCCESS;
            }

            $statusCode = $response->status();
            $body = $response->body();
            $this->error("❌ Signal lost. Status: {$statusCode}");
            if (!empty($body)) {
                $this->error("Response: " . substr($body, 0, 500));
            }
            // The scheduler discards console output: the log is where this shows
            ThrottledLog::log('error', "BeaconX: Hub rejected the signal (HTTP {$statusCode})", [
                'response' => substr($body, 0, 500),
            ]);
            return self::FAILURE;
        } catch (\Throwable $e) {
            $this->error('❌ Failed to transmit signal: ' . $e->getMessage());
            ThrottledLog::log('error', 'BeaconX: Failed to transmit signal', ['error' => $e->getMessage()]);
            return self::FAILURE;
        }
    }
}