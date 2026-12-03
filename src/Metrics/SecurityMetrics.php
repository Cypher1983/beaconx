<?php

namespace WatchTowerX\BeaconX\Metrics;

use WatchTowerX\BeaconX\Concerns\LogsThrottledWarnings;

/**
 * SSL certificate expiry, critical file permissions, debug and maintenance mode.
 */
class SecurityMetrics
{
    use LogsThrottledWarnings;

    public function collect(): array
    {
        return [
            'ssl_expiry' => $this->getSSLCertificateExpiry(),
            'file_permissions' => $this->checkFilePermissions(),
            // Debug mode in production exposes stack traces and environment details
            'debug_mode' => (bool) config('app.debug'),
            'maintenance_mode' => $this->isInMaintenanceMode(),
        ];
    }

    private function getSSLCertificateExpiry(): ?int
    {
        try {
            $parts = parse_url((string) config('app.url'));
            $url = $parts['host'] ?? null;
            if (!$url) return null;

            // Plain HTTP sites have no certificate to check
            if (strtolower($parts['scheme'] ?? 'https') === 'http') return null;
            $port = $parts['port'] ?? 443;

            // Capture the certificate without verifying it, so an expired or
            // self-signed certificate is still read and reported.
            $context = stream_context_create([
                "ssl" => [
                    "capture_peer_cert" => true,
                    "verify_peer" => false,
                    "verify_peer_name" => false,
                    "allow_self_signed" => true,
                    "SNI_enabled" => true,
                    "peer_name" => $url,
                ]
            ]);

            $fp = @stream_socket_client("ssl://{$url}:{$port}", $errno, $errstr, 10, STREAM_CLIENT_CONNECT, $context);
            if (!$fp) return null;

            $params = stream_context_get_params($fp);
            $cert = $params['options']['ssl']['peer_certificate'] ?? null;
            if (!$cert) return null;

            $certInfo = openssl_x509_parse($cert);
            if (!$certInfo || !isset($certInfo['validTo_time_t'])) return null;

            return $certInfo['validTo_time_t'] - time();
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to check SSL certificate', $e);
            return null;
        }
    }

    private function checkFilePermissions(): array
    {
        try {
            $criticalFiles = [
                '.env' => base_path('.env'),
                'storage' => storage_path(),
                'bootstrap/cache' => base_path('bootstrap/cache'),
            ];

            $results = [];
            foreach ($criticalFiles as $name => $path) {
                if (file_exists($path)) {
                    $results[$name] = [
                        'exists' => true,
                        'writable' => is_writable($path),
                        'readable' => is_readable($path),
                    ];
                } else {
                    $results[$name] = ['exists' => false];
                }
            }
            return $results;
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to check file permissions', $e);
            return [];
        }
    }

    /**
     * Whether the application is down via `php artisan down`; null if unknown.
     */
    private function isInMaintenanceMode(): ?bool
    {
        try {
            return app()->isDownForMaintenance();
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to check maintenance mode', $e);
            return null;
        }
    }
}
