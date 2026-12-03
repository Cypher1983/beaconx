<?php

namespace WatchTowerX\BeaconX\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use WatchTowerX\BeaconX\Beacon;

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
            return self::FAILURE;
        }

        try {
            $request = Http::withHeaders(['X-Beacon-Token' => $token])
                ->withUserAgent('BeaconX/' . (Beacon::version() ?? 'unknown'))
                ->timeout(10);

            // Skip certificate verification unless enabled (hubs with self-signed certs)
            if (!config('beacon.verify_ssl')) {
                $request = $request->withoutVerifying();
            }

            $response = $request->post($url, $beacon->emit());

            if ($response->successful()) {
                $this->info('📡 Signal received by WatchTowerX.');
                return self::SUCCESS;
            }

            $statusCode = $response->status();
            $body = $response->body();
            $this->error("❌ Signal lost. Status: {$statusCode}");
            if (!empty($body)) {
                $this->error("Response: " . substr($body, 0, 500));
            }
            return self::FAILURE;
        } catch (\Throwable $e) {
            $this->error('❌ Failed to transmit signal: ' . $e->getMessage());
            return self::FAILURE;
        }
    }
}