<?php

namespace WatchTowerX\BeaconX\Metrics;

use WatchTowerX\BeaconX\Concerns\LogsThrottledWarnings;
use WatchTowerX\BeaconX\Metrics\Security\ExposedFiles;
use WatchTowerX\BeaconX\Metrics\System\ProcNetTcp;
use WatchTowerX\BeaconX\Metrics\System\SshdConfig;

/**
 * SSL certificate expiry, critical file permissions, debug and maintenance mode,
 * the PHP and session settings that weaken an application, files that give its
 * secrets away, the TCP ports the host listens on, and its SSH login settings.
 */
class SecurityMetrics
{
    use LogsThrottledWarnings;

    /** The php.ini switches reported as booleans, under their own names. */
    private const PHP_SWITCHES = ['expose_php', 'display_errors', 'allow_url_include', 'allow_url_fopen'];

    public function collect(): array
    {
        return [
            'ssl_expiry' => $this->getSSLCertificateExpiry(),
            'file_permissions' => $this->checkFilePermissions(),
            // Debug mode in production exposes stack traces and environment details
            'debug_mode' => (bool) config('app.debug'),
            'maintenance_mode' => $this->isInMaintenanceMode(),
            'php_config' => $this->getPhpConfig(),
            'session_config' => $this->getSessionConfig(),
            'exposed_files' => $this->getExposedFiles(),
            'listening_ports' => $this->getListeningPorts(),
            'ssh' => $this->getSshConfig(),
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

    /**
     * PHP settings that weaken an application, as this process sees them.
     * beacon:transmit runs from the CLI, whose php.ini can differ from the web
     * server's (display_errors above all), so `sapi` says which one was read.
     * Every value is null where it cannot be read.
     *
     * @return array{sapi: ?string, expose_php: ?bool, display_errors: ?bool, allow_url_include: ?bool, allow_url_fopen: ?bool, open_basedir: ?bool}
     */
    private function getPhpConfig(): array
    {
        $config = ['sapi' => null] + array_fill_keys(self::PHP_SWITCHES, null) + ['open_basedir' => null];

        try {
            $config['sapi'] = PHP_SAPI;

            foreach (self::PHP_SWITCHES as $setting) {
                $config[$setting] = self::iniSwitch(ini_get($setting));
            }

            $basedir = ini_get('open_basedir');
            $config['open_basedir'] = $basedir === false ? null : trim($basedir) !== '';
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to read PHP settings', $e);
        }

        return $config;
    }

    /**
     * How Laravel sets the session cookie (config/session.php), which applies
     * whatever SAPI reads it. `secure` is null when SESSION_SECURE_COOKIE is
     * not set, so the cookie is sent over plain http too. Every value is null
     * where it cannot be read.
     *
     * @return array{driver: ?string, secure: ?bool, http_only: ?bool, same_site: ?string, encrypt: ?bool, lifetime: ?int, expire_on_close: ?bool}
     */
    private function getSessionConfig(): array
    {
        try {
            $secure = config('session.secure');
            $sameSite = config('session.same_site');

            return [
                'driver' => is_string(config('session.driver')) ? config('session.driver') : null,
                'secure' => $secure === null ? null : (bool) $secure,
                'http_only' => (bool) config('session.http_only', true),
                'same_site' => is_string($sameSite) && $sameSite !== '' ? strtolower($sameSite) : null,
                'encrypt' => (bool) config('session.encrypt', false),
                'lifetime' => is_numeric(config('session.lifetime')) ? (int) config('session.lifetime') : null,
                'expire_on_close' => (bool) config('session.expire_on_close', false),
            ];
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to read session settings', $e);

            return array_fill_keys(['driver', 'secure', 'http_only', 'same_site', 'encrypt', 'lifetime', 'expire_on_close'], null);
        }
    }

    /**
     * Whether other users on the server can read `.env` (its mode, e.g.
     * "0644", and the world-readable bit; null on Windows or for a missing
     * `.env`), and the risky files directly in `public/`. Never reads a file.
     *
     * @return array{env_mode: ?string, env_world_readable: ?bool, public_files: ?list<string>}
     */
    private function getExposedFiles(): array
    {
        try {
            $mode = ExposedFiles::mode(base_path('.env'));

            return [
                'env_mode' => $mode,
                'env_world_readable' => ExposedFiles::worldReadable($mode),
                'public_files' => ExposedFiles::publicFiles(public_path()),
            ];
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to check exposed files', $e);

            return ['env_mode' => null, 'env_world_readable' => null, 'public_files' => null];
        }
    }

    /**
     * The TCP ports this host (or container) listens on for other hosts, from
     * /proc/net/tcp and tcp6, as {address, port}; loopback left out. Null on
     * Windows or where /proc cannot be read.
     *
     * @return list<array{address: string, port: int}>|null
     */
    private function getListeningPorts(): ?array
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return null;
        }

        try {
            return ProcNetTcp::readUnder();
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to read listening ports', $e);
            return null;
        }
    }

    /**
     * The OpenSSH server's login settings, only when beacon.check_ssh is on.
     * Null when off, on Windows, or where sshd_config cannot be read.
     *
     * @return array{permit_root_login: string, password_authentication: bool, port: int}|null
     */
    private function getSshConfig(): ?array
    {
        if (!config('beacon.check_ssh') || PHP_OS_FAMILY === 'Windows') {
            return null;
        }

        try {
            return SshdConfig::readUnder();
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to read sshd_config', $e);
            return null;
        }
    }

    /**
     * A php.ini switch as a boolean: "1", "On", "yes" and display_errors'
     * "stdout"/"stderr" are on; "", "0", "Off" are off; false (no such
     * setting) is null.
     */
    public static function iniSwitch(string|false $value): ?bool
    {
        if ($value === false) {
            return null;
        }

        $value = strtolower(trim($value));

        if (in_array($value, ['stdout', 'stderr'], true)) {
            return true;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? false;
    }
}
