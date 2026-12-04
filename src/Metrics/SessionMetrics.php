<?php

namespace WatchTowerX\BeaconX\Metrics;

use Illuminate\Support\Facades\DB;
use WatchTowerX\BeaconX\Concerns\LogsThrottledWarnings;

/**
 * Sessions active in the last 30 minutes, for the database and file drivers.
 */
class SessionMetrics
{
    use LogsThrottledWarnings;

    public function collect(): array
    {
        return [
            'active' => $this->getActiveSessions(),
        ];
    }

    private function getActiveSessions(): int
    {
        try {
            $driver = config('session.driver');

            if ($driver === 'database') {
                // The table and connection Laravel's session handler uses
                $connection = DB::connection(config('session.connection'));
                $table = config('session.table') ?: 'sessions';
                if (!$connection->getSchemaBuilder()->hasTable($table)) return 0;

                return $connection->table($table)
                    ->where('last_activity', '>=', now()->subMinutes(30)->timestamp)
                    ->count();
            } elseif ($driver === 'redis') {
                return 0;
            } elseif ($driver === 'file') {
                $sessionPath = config('session.files') ?: session_save_path() ?: sys_get_temp_dir() . '/sessions';
                if (!is_dir($sessionPath)) return 0;

                // Laravel names session files by the bare session ID (no prefix);
                // glob('*') skips dotfiles such as .gitignore.
                $files = glob($sessionPath . '/*') ?: [];
                $active = 0;
                foreach ($files as $file) {
                    if (is_file($file) && filemtime($file) >= time() - 1800) {
                        $active++;
                    }
                }
                return $active;
            }

            return 0;
        } catch (\Throwable $e) {
            $this->warn('BeaconX: Failed to get active sessions', $e);
            return 0;
        }
    }
}
