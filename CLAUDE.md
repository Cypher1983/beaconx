# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project Overview

BeaconX is a Laravel package (not an application) that collects comprehensive system, application, and infrastructure health metrics and transmits them to a central WatchTowerX hub for monitoring and alerting.

**Key characteristics:**
- Composer package, not a standalone application
- PSR-4 autoloaded from `src/` namespace `WatchTowerX\BeaconX\`
- Installed as a dependency in client Laravel applications
- One small collector class per payload category in `src/Metrics/`, assembled by `src/Beacon.php`
- Pest test suite in `tests/` (Orchestra Testbench, SQLite), run by GitHub Actions
- MIT licensed

## Architecture at a Glance

### Service Provider Pattern
The package integrates with Laravel via `BeaconServiceProvider`:
- Publishes `config/beacon.php` to client apps via `vendor:publish --tag=beacon-config`
- Registers the `beacon:transmit` Artisan command for metric transmission
- Merges default beacon config from `config/beacon.php` with client application config

### Beacon and the Collectors
`src/Beacon.php` assembles the payload and has two public methods:
- **`emit(): array`** - Runs every collector and returns the payload
- **`Beacon::version(): ?string`** (static) - Installed package version from `Composer\InstalledVersions`, or null
- Top-level keys: identity, meta, system, workload, database, cache, performance, security, logs, sessions, cron, runtime, composer, npm
- `identity` is the plain `APP_NAME` string; report metadata (`collected_at` ISO 8601 UTC at collection start, `beaconx_version`, `hostname`, `environment`, `collection_ms`) lives in `meta`. `identity`, `meta` and `runtime` are built in `Beacon` itself; `runtime.os_name`, `os_version` and `kernel` come from `Metrics\System\OsRelease::read()` (`/etc/os-release`, parsed by `OsRelease::parse()`, which tests call directly; `php_uname` on Windows and for the kernel)

Every other key comes from a collector whose public `collect(): array` returns exactly that key's value:

| Payload key | Collector |
|---|---|
| `system` | `Metrics\SystemMetrics` |
| `workload` | `Metrics\WorkloadMetrics` |
| `database` | `Metrics\DatabaseMetrics` (takes the shared `Database\MonitorConnections`) |
| `cache` | `Metrics\CacheMetrics` |
| `performance` | `Metrics\PerformanceMetrics` |
| `security` | `Metrics\SecurityMetrics` |
| `logs` | `Metrics\LogMetrics` |
| `sessions` | `Metrics\SessionMetrics` |
| `cron` | `Metrics\CronMetrics` |
| `composer` | `Metrics\ComposerMetrics` (`content_hash` always; `packages` from `Metrics\Composer\ComposerLock::parse()`, tested directly, only when the hash differs from the one `beacon:transmit` stored via `ComposerMetrics::markSent()` after a successful report, which expires after 24 hours) |
| `npm` | `Metrics\NpmMetrics` (the same scheme as `composer`: `content_hash`, a SHA-256 of `package-lock.json`, always; `packages` from `Metrics\Npm\NpmLock::parse()`, tested directly, production packages of lockfile v1–v3 without dev, devOptional, links or non-registry versions, only when the hash differs from the one `NpmMetrics::markSent()` stored, which expires after 24 hours) |

`DatabaseMetrics::collect()` runs the health check, then assembles the database keys from six `Metrics\Database\*` groups that extend `MetricGroup` (shared `MonitorConnections` + warnings): `ConnectionActivityMetrics`, `TransactionLockMetrics`, `StorageMetrics`, `BufferIndexMetrics`, `ReplicationPostgresMetrics`, `SqlServerCounterMetrics`.

Each metric method is wrapped in try/catch and returns a safe default (0, null, empty array) on failure. Collectors use the `Concerns\LogsThrottledWarnings` trait for `warn()`.

### Command-Driven Transmission
`src/Commands/TransmitMetrics.php` is the Artisan command:
- Command: `php artisan beacon:transmit`
- Retrieves metrics via `Beacon::emit()`
- POSTs to hub URL with X-Beacon-Token header authentication
- Runs synchronously; no queueing (intentional design)
- Intended for Laravel scheduler: `Schedule::command('beacon:transmit')->everyMinute()->runInBackground()->evenInMaintenanceMode()`. The README recommends `evenInMaintenanceMode()` (Laravel skips other tasks while the app is down) and `onOneServer()` only when several servers share one hub token and only application metrics matter

### Cron Wrapper
`bin/beaconx-cron` (Composer binary, `vendor/bin/beaconx-cron`) wraps system cron jobs outside Laravel's scheduler: `beaconx-cron [--dir=PATH] <name> -- <command> [args...]`.
- Runs without Laravel (Composer autoloader only), so `src/Cron/` must use plain PHP: no facades, helpers or config
- `Cron\CronWrapper` runs the command through `proc_open()` with an argument array (no shell), with the wrapper's stdio; the job's exit code is the wrapper's (128 + signal if killed, 127 if it cannot start, 64 for a wrong invocation)
- `Cron\StatusFile` keeps `<dir>/<name>.json` (atomic temp file + rename): a `running` record at start, then `success`/`failed` with `exit_code`, `duration_ms`, `finished_at`; `last_success_at` survives failed runs. Names are limited to `[A-Za-z0-9._-]` (no leading dot)
- Directory: `--dir`, else `WATCHTOWER_CRON_DIR`, else `<app>/storage/beaconx/cron`
- `Cron\RunLog` appends each finished run (`name`, `status`, `started_at`, `finished_at`, `duration_ms`, `exit_code`) to `<dir>/<name>.runs.jsonl` under `flock`, keeping the newest `MAX_RUNS` (200)
- Never records the command line (arguments can hold secrets), and never stops the job if the status file cannot be written (warning to stderr)
- `Metrics\CronMetrics` reads them from `beacon.cron_dir` (default `storage_path('beaconx/cron')`) into `cron.jobs`, sorted by name, fields of the wrong type as null; a `running` record whose wrapper pid is gone on this host (`/proc`, else `posix_kill`; not on Windows) is reported as `interrupted`
- `cron.runs`: the runs in every job's log that finished after the newest one the hub accepted (cache key `beaconx:cron:runs-sent:<md5 of cron dir>`, kept 30 days), oldest first, the newest `CronMetrics::MAX_RUNS` (500). `beacon:transmit` calls `CronMetrics::markSent()` with the newest `finished_at` after a successful report; WatchTowerX records each run once, so a resend is harmless
- `beacon.cron_jobs` (name => expression, or `['schedule', 'grace', 'timezone']`) adds `schedule` and `overdue` to each job (null without a schedule). `Cron\Overdue::check()` (tested directly with fixed times) compares `started_at` with the schedule's latest due time, minus `grace` (default 5 minutes), in `timezone` (default `app.timezone`), via `dragonmantank/cron-expression`. A configured job without a status file is reported, as overdue

### Configuration
`config/beacon.php` provides these settings:
- `hub_url` - WatchTowerX hub endpoint (from `WATCHTOWER_HUB_URL` env var)
- `token` - API token (from `WATCHTOWER_API_TOKEN` env var)
- `verify_ssl` - Verify the hub's TLS certificate (from `WATCHTOWER_VERIFY_SSL` env var, default `true`; `false` for self-signed hubs)
- `allow_insecure_hub` - Transmit to a hub URL that is not `https://` (from `WATCHTOWER_ALLOW_INSECURE_HUB` env var, default `false`)
- `system_db_connection` - Optional alternate DB connection for elevated monitoring user (from `DB_MONITOR_CONNECTION` env var)
- `query_timeout` - Connect and per-query timeout in seconds for BeaconX's own DB connections (from `WATCHTOWER_DB_TIMEOUT`, default 5)
- `log_throttle_minutes` - Minutes before the same warning or transmit error is logged again (from `WATCHTOWER_LOG_THROTTLE`, default 60; 0 disables)
- `heavy_metrics_ttl` - Minutes to cache schema-wide metrics (from `WATCHTOWER_HEAVY_METRICS_TTL`, default 15; 0 disables)
- `check_os_updates` - Count pending OS updates with `dnf --cacheonly check-update` on dnf systems, cached 6 h (from `WATCHTOWER_CHECK_OS_UPDATES`, default false)
- `check_ssh` - Report the SSH server's login settings as `security.ssh` (from `WATCHTOWER_CHECK_SSH`, default false)
- `retries` - Times `beacon:transmit` retries an unreachable hub, 5xx or 429 (from `WATCHTOWER_RETRIES`, default 2; 0 disables)
- `cron_dir` - Directory of `beaconx-cron` status files (from `WATCHTOWER_CRON_DIR`, default `storage/beaconx/cron`)
- `cron_jobs` - Expected schedule of each wrapped cron job, for `overdue` (array in the config file, no env var; default empty)
- `disk_path` - Path on the disk reported as `system.disk` (from `WATCHTOWER_DISK_PATH`, default the application directory, `base_path()`)
- `composer_lock` - The `composer.lock` reported as `composer` (from `WATCHTOWER_COMPOSER_LOCK`, default `base_path('composer.lock')`)
- `npm_lock` - The `package-lock.json` reported as `npm` (from `WATCHTOWER_NPM_LOCK`, default `base_path('package-lock.json')`)

## Metric Collection Strategy

Metrics span 10 categories. Key implementation details:

### System Metrics
Cross-platform collection with graceful fallbacks:
- **Disk/RAM/CPU**: Windows reads RAM, CPU and uptime in one PowerShell `Get-CimInstance` call per report (`Metrics\System\WindowsCim`, run once at the start of `SystemMetrics::collect()`; tests call `parse()` directly), falling back to `wmic` per value where it gives nothing; Linux reads `/proc/meminfo` for RAM (parsed by `Metrics\System\MemInfo`, which tests call directly; `MemTotal - MemAvailable`, so no procps or `shell_exec` needed), and two `/proc/stat` snapshots 500 ms apart for CPU (parsed by `Metrics\System\ProcStat`, which tests call directly), falling back to load average per core where `/proc/stat` is missing
- **Disk usage**: the disk holding `beacon.disk_path` (default `base_path()`, not `/`, so containers report their mounted volume), via `Metrics\System\DiskUsage`, which tests call directly
- **Host size**: `cpu_cores` (Linux: `/proc/cpuinfo`, parsed by `Metrics\System\CpuInfo`, which tests call directly; Windows: `NUMBER_OF_PROCESSORS`), `ram_total_mb` (`MemInfo::totalMb()`; Windows: `ram_total_mb` from the same CIM call) and `disk_total_gb` (`DiskUsage::totalGb()`, GiB, the disk of `system.disk`); `null` where unreadable
- **OS updates**: `updates` from `Metrics\System\OsUpdates` (tests call `readUnder()` with a temp root and `parseUpdatesAvailable()` directly): `reboot_required` from `/var/run/reboot-required` where `/var/lib/dpkg` exists, else null; `pending`/`security`/`checked_at` from update-notifier's `updates-available` (18.04, 20.04 and 22.04+ wordings; ESM offers not counted; other locales give null). Where that gives nothing and `beacon.check_os_updates` is on, `Metrics\System\DnfUpdates` runs `dnf -q --cacheonly check-update` (and `--security`) under `timeout 60`, cached 6 h including failures, and not at all without a working cache; tests call `parseCheckUpdate()` directly
- **Load average**: `load_avg` (`1m`, `5m`, `15m`) from `sys_getloadavg()`; null values on Windows
- **Network/Disk I/O**: Linux only (uses `/proc/net/dev` and `iostat`); returns 0 on Windows. Network `rx`/`tx` are bytes since boot summed over real interfaces, with a per-interface `interfaces` list; `Metrics\System\ProcNetDev` (tested directly) parses the file and leaves out loopback and virtual interfaces, plus interfaces stacked on a real one (bond, VLAN, bridge), found through the `lower_*` links `ProcNetDev::lowerDevices()` reads from `/sys/class/net`. Disk I/O `reads`/`writes` are per second, summed over whole disks, with a per-disk `devices` list; `Metrics\System\Iostat` (tested directly) parses `iostat -dx`, finds `r/s` and `w/s` by header name and leaves out partitions, RAID, LVM and loop devices
- **Uptime**: Linux reads `/proc/uptime` directly (parsed by `Metrics\System\ProcUptime`, which tests call directly; no `shell_exec`); Windows uses CIM (`(Get-Date) - LastBootUpTime` in PowerShell, so no timezone conversion), or `wmic os get LastBootUpTime` with its UTC offset applied

### Application Workload
- Queries the jobs and failed jobs tables Laravel's queue is configured to use (`queue.connections.<default or database>.table`/`.connection`, `queue.failed.table`/`.database`), with `hasTable()` checks on those connections
- Counts pending and processed jobs
- Reports `queue_driver` (`config('queue.default')`), since the counts only mean something for the database driver

### Database Health
- Connection test + latency timing (3-second hard timeout)
- **Lock count**: Key feature requiring database driver knowledge
  - MySQL 8.0+: `performance_schema.data_locks`
  - MySQL 5.7: `information_schema.innodb_locks` (automatic fallback)
  - PostgreSQL: `pg_locks`
  - SQL Server: `sys.dm_tran_locks` (with permission error handling)
  - Optional elevated credentials: Queries on separate `system_db_connection`
- **Server version**: `server_version` from `ConnectionActivityMetrics::getDbServerVersion()` (`VERSION()`, PostgreSQL `server_version`, SQL Server `SERVERPROPERTY('ProductVersion')`, SQLite `sqlite_version()`), cached with `remember()`; in every driver's non-null integration list
- **Long-running and waiting queries** count client sessions only, never server background work: MySQL leaves out server threads (`system user`, `event_scheduler`, binlog dump), PostgreSQL filters `backend_type = 'client backend'`, SQL Server joins `sys.dm_exec_sessions` on `is_user_process = 1`. Integration tests assert an idle server reports `0`

### Cache Stats
- Driver detection from `config('cache.default')`
- Redis-aware: Uses `RedisStore` instanceof check to get hits/misses, and `server_version` from the same `INFO` (`CacheMetrics::redisVersion()`, tested directly; `null` for other drivers)
- Degrades gracefully for file/array drivers

### Optional Features
- **Request logging**: Queries `request_logs` table (last hour average) - requires client to implement logging middleware
- **SSL expiry**: Uses `stream_socket_client()` to extract peer certificate
- **Session counting**: Adapts to driver: database (last 30 min), file (recent files), Redis (returns 0)

## Key Implementation Details

### Error Handling Pattern
All metric collection follows this pattern:
```php
private function getMetric()
{
    try {
        // Metric collection logic
        return $value;
    } catch (\Throwable $e) {
        $this->warn('BeaconX: Failed to get metric', $e);
        return 0; // or null, or []
    }
}
```

`warn()` (trait `Concerns\LogsThrottledWarnings`) logs each distinct message at most once per `beacon.log_throttle_minutes`, through `Support\ThrottledLog::log($level, $message, $context)` (via `Cache::add`), falling back to unthrottled logging if the cache fails. Never call `Log::warning` directly from a metric. Keep messages fixed and put details in the context: the message is what is throttled. `TransmitMetrics` calls `ThrottledLog` directly, because the trait's `warn()` would replace Artisan's `Command::warn()`.

### Timeout Protection
Database metrics never use the app's connections directly. `Database\MonitorConnections` registers (once per run, per source connection) a `beaconx_<source>` copy of the connection with:
- Connect timeout: `PDO::ATTR_TIMEOUT` (MySQL/PostgreSQL), `login_timeout` (SQL Server). Laravel's connector retries a timed-out connect once, so an unreachable host costs up to 2× `query_timeout`
- Statement timeout: `max_execution_time` / MariaDB `max_statement_time`, PostgreSQL `statement_timeout`, SQL Server `PDO::SQLSRV_ATTR_QUERY_TIMEOUT`
- A failed connection is memoised, so later metrics fail fast instead of each waiting for the timeout. `Beacon` creates one `MonitorConnections` and shares it with every database metric, which is what makes the memo work

The health check additionally reports `unhealthy` if `SELECT 1` takes more than 3 seconds.

### Heavy Metric Caching
Schema-wide metrics are wrapped at the call site in `DatabaseMetrics::collect()`:
```php
$dbSize = $this->remember('size_mb', fn () => $this->storage->getDbSizeMb());
```
`remember()` (in `DatabaseMetrics`) caches for `beacon.heavy_metrics_ttl` minutes, keyed by metric + connection + database (tenant-safe). `null` and `[]` are never cached.

### Counters Reported per Interval
Server counters that only grow since start-up are reported for the interval since the previous report, because the hub reads them that way (e.g. its `deadlocks` tooltip says "since the last check"). Every `Metrics\Database\*` group has `$this->counters` (`Database\CounterSamples`), which keeps the previous reading in the cache (same tenant-safe keying):
```php
return $this->counters->sinceLast('deadlocks', $total);                   // growth since the previous report
return $this->counters->perSecond('mssql_batch_requests', $cntrValue);    // average per second since then
```
Both return `null` on the first reading or without a working cache; `sinceLast()` reports the whole value after a server restart, `perSecond()` reports `null`. Used by `deadlocks`, MySQL `slow_queries`, `mssql_batch_requests_per_sec` and `mssql_sql_compilations_per_sec`. Integration tests read the database metrics once before asserting these are non-null.

### No Model Classes
Deliberately avoids Eloquent models:
- Direct DB facade calls: `DB::table()`, `DB::select()`, `DB::connection()`
- Minimal dependencies, faster execution
- No query scoping or relationship loading

### Graceful Permission Handling
SQL Server lock queries catch permission errors:
```php
if (str_contains($errorMsg, 'permission was denied') || str_contains($errorMsg, 'Login failed')) {
    return null; // Silent graceful failure
}
```

## Commands for Development

### Testing the Package
```bash
# Run the test suite
composer test

# Print the collected payload as JSON (inside this package, via Testbench)
vendor/bin/testbench beacon:transmit --dry-run

# In a client app: preview the payload, or transmit to the hub (requires .env config)
php artisan beacon:transmit --dry-run
php artisan beacon:transmit
```

### Test Suite
- `tests/Feature/*Test.php`, one file per area; `tests/TestCase.php` boots Testbench with a file-backed SQLite database (BeaconX opens its own copy of the connection, which would see an empty database with `:memory:`)
- Tests reach individual metrics through the `metric('payload.path')` helper in `tests/Pest.php`, which maps each payload category to its collector. It is the only place tests name collector classes, so restructuring them only changes that map
- Only `PayloadShapeTest` calls the full `emit()`: system metrics are slow on Windows (PowerShell/`wmic`). Command tests mock `Beacon`
- `PayloadShapeTest` pins the payload the hub consumes: update it when adding keys, never to rename, remove or retype one
- `tests/Integration/*Test.php` (`composer test:integration`) runs against a real server described by `DB_INTEGRATION_*` env vars (see `tests/IntegrationTestCase.php`); skipped when `DB_INTEGRATION_DRIVER` is unset, and each file skips the drivers it doesn't cover. Helpers in `tests/Pest.php`: `seedIntegrationTables()`, `collectDatabaseWithWarnings()`. A new driver-specific metric belongs in that driver's non-null list
- CI: `.github/workflows/tests.yml`, job `tests` (PHP 8.1–8.5 against Laravel 10–13) and job `database` (Integration suite against MySQL 8.4, MariaDB 11, PostgreSQL 16/17, SQL Server 2022 service containers)

### Publishing Configuration (for client apps using this package)
```bash
php artisan vendor:publish --tag=beacon-config
```

### No Build or Lint Step
This package has no build step (pure PHP, no compilation) and no linter configuration.

## File Modifications Guide

### Adding a New Metric

1. **Add a private method to the collector for its category** (see the table under "Beacon and the Collectors"; for a database metric, the matching `Metrics\Database\*` group, as a public method):
   ```php
   private function getNewMetric(): ?int
   {
       try {
           // Collection logic
           return $value;
       } catch (\Throwable $e) {
           $this->warn('BeaconX: Failed to get new metric', $e);
           return null; // Safe default
       }
   }
   ```

2. **Return it from the collector's `collect()`** (for a database metric, call it from `DatabaseMetrics::collect()`, wrapped in `remember()` if it scans the whole schema):
   ```php
   public function collect(): array
   {
       return [
           // ... existing keys
           'new_metric' => $this->getNewMetric(),
       ];
   }
   ```

   A new payload category means a new collector in `src/Metrics/` with a `collect()` method, added to `Beacon::emit()` and to the `metric()` map in `tests/Pest.php`. Only ever add keys (see Payload Compatibility).

3. **Update README.md** in "Metrics Collected" section

4. **Add tests** in `tests/Feature/` (through `metric('category.key')`), extend `PayloadShapeTest`, and run `composer test`

### Adding Configuration Options

1. **Add to `config/beacon.php`**:
   ```php
   'new_option' => env('NEW_OPTION_ENV_VAR'),
   ```

2. **Document in README.md** Configuration section

3. **Update transmission logic** in `src/Commands/TransmitMetrics.php` if it affects transmission

## Database Connection Strategy

### Helpers
In `DatabaseMetrics` and every `Metrics\Database\*` group:
```php
$this->connections->appDb();           // timeout copy of config('database.default'): health check only
$this->connections->monitorDb();       // timeout copy of beacon.system_db_connection ?: default: all DB metrics
$this->connections->monitorDriver();   // driver of the monitor connection: use for driver branching in metrics
$this->connections->appDatabaseName(); // the app's database name: use for schema filters (table_schema = ?)
```

Application-table queries (`jobs`, `failed_jobs`, `sessions`, `request_logs`) stay on the application's own connections, never the monitor connection, because a monitoring user may not have access to application tables. Sessions and queue jobs use the tables and connections Laravel itself is configured to use (`session.*`, `queue.connections.*`, `queue.failed.*`); `request_logs` uses the `DB` facade's default connection.

### Elevated Monitoring Connection
When `beacon.system_db_connection` is set, every database metric runs on it (not just lock count).

Client must:
1. Create monitoring user with SELECT permissions on `performance_schema` or equivalent
2. Add connection to `config/database.php`
3. Set `DB_MONITOR_CONNECTION` env var
4. Set `DB_MONITOR_USERNAME` and `DB_MONITOR_PASSWORD` env vars

## Multi-Tenancy & Docker Considerations

### Multi-Tenancy
- All database queries respect Laravel''s connection resolution, so tenant-specific connections work automatically
- Cache and session metrics adapt to tenant config
- No special tenant handling needed in code

### Docker
- Works in minimal images; gracefully returns 0 for unavailable system utilities
- Recommends the `sysstat` package (for `iostat`) for full system metrics
- All system calls wrapped in try-catch, so missing utilities don''t break transmission

## Cross-Platform Windows/Linux Handling

Platform detection (in `Metrics\SystemMetrics`):
```php
if (PHP_OS_FAMILY === 'Windows') {
    // Windows-specific logic (CIM through PowerShell, wmic fallback)
} else {
    // Linux/Mac logic (shell commands)
}
```

**Windows limitations:**
- Network I/O: Returns 0 (no /proc/net/dev)
- Disk I/O: Returns 0 (iostat not available)
- These are intentional graceful failures, not bugs. Disk, RAM, CPU and uptime work on Windows via CIM (PowerShell), or `wmic` where PowerShell is blocked

## HTTP Transmission Details

From `src/Commands/TransmitMetrics.php`:
- POST request to `config(''beacon.hub_url'')`
- Header: `X-Beacon-Token: {config(''beacon.token'')}`
- Header: `User-Agent: BeaconX/{Beacon::version() ?? 'unknown'}`
- Body: JSON from `$beacon->emit()`
- Refuses a hub URL whose scheme is not `https` (case-insensitive) unless `beacon.allow_insecure_hub` is true, before `emit()` runs: `error` on the console, `warning` (`Hub URL is not https`, scheme in context) in the log
- Verifies the hub's certificate; skipped via `->withoutVerifying()` only when `beacon.verify_ssl` is false
- 10-second timeout
- Never follows redirects (`->withoutRedirecting()`): Guzzle strips only `Authorization` and `Cookie` on a cross-host redirect, so it would forward `X-Beacon-Token`, even to `http://`. A 3xx is a non-2xx response, so it fails and is not retried
- Retries `beacon.retries` times (1s, 2s, ... apart) on `ConnectionException`, 5xx and 429; never on other 4xx. `emit()` runs once, before the first attempt. Tests use `Sleep::fake()`
- Logs each failure to the application log through `ThrottledLog` (the scheduler discards console output): `error` for a non-2xx response (`Hub rejected the signal (HTTP <status>)`, response in context) or a `\Throwable` (`Failed to transmit signal`), `warning` for missing config or a non-https hub URL
- Returns `Command::FAILURE` on missing config, a non-https hub URL, non-2xx response or any `\Throwable`; `Command::SUCCESS` otherwise
- `--dry-run` prints the payload as JSON and sends nothing (no hub URL or token needed)

### Payload Compatibility
The hub consumes this payload, so changes must be additive: add new keys, never rename, remove or change the type of an existing one (e.g. `identity` stays a string). New report-level fields go in `meta`. A metric's error fallback must return the same keys as its success path.

## README Documentation Highlights

The README.md includes critical sections for users:
- Quick Start (3-minute setup)
- Elevated Database Credentials step-by-step guide (for lock monitoring)
- Docker Compatibility matrix (which metrics work in containers)
- Multi-Tenancy Compatibility matrix
- Comprehensive FAQ with troubleshooting
- Full Metrics Collected reference with descriptions

When modifying core functionality, ensure README FAQ and troubleshooting remain accurate.

## Security Considerations

### Data Transmission
- HTTPS only (`http://` hub URLs refused unless `WATCHTOWER_ALLOW_INSECURE_HUB=true`); hub certificate verified unless `WATCHTOWER_VERIFY_SSL=false` (self-signed hubs); redirects never followed
- Token-based auth via X-Beacon-Token header
- No sensitive environment variables transmitted

### File Permissions Check
Only checks existence and read/write flags for:
- `.env`
- `storage/`
- `bootstrap/cache/`

Does NOT transmit file contents.

### Configuration Flags
`security.debug_mode` (`APP_DEBUG`) and `security.maintenance_mode` (`app()->isDownForMaintenance()`) are sent as booleans only.

`security.php_config` sends php.ini switches (`expose_php`, `display_errors`, `allow_url_include`, `allow_url_fopen`) as booleans through `SecurityMetrics::iniSwitch()` (tested directly), whether `open_basedir` is set, and `sapi`: the beacon runs from the CLI, whose php.ini can differ from the web server's, so the hub must weigh `display_errors` with it. `security.session_config` sends Laravel's session cookie settings (`driver`, `secure` (null when unset), `http_only`, `same_site`, `encrypt`, `lifetime`, `expire_on_close`), never the cookie name or contents. Both fall back to the same keys with null values.

`security.exposed_files` comes from `Metrics\Security\ExposedFiles` (tested directly): `env_mode` (`.env` permissions as `"0640"`, null on Windows or without `.env`), `env_world_readable`, and `public_files`, the risky names directly in `public_path()` (`.env*`, `RISKY_NAMES`, `RISKY_SUFFIXES`; one `scandir`, not recursive, at most `MAX_FILES`). It never reads a file's contents.

`security.listening_ports` comes from `Metrics\System\ProcNetTcp` (tests call `listening()`, `address()` and `readUnder()` with a temp root directly): LISTEN (`0A`) sockets of `/proc/net/tcp` and `tcp6`, the kernel's little-endian hex addresses decoded with `inet_ntop`, loopback left out, unique `{address, port}` sorted by port, at most `MAX_PORTS`. Null on Windows or without `/proc`.

`security.ssh` (only with `beacon.check_ssh`) comes from `Metrics\System\SshdConfig` (tests call `parse()` and `readUnder()` with a temp root directly): `permit_root_login`, `password_authentication` and `port` from `/etc/ssh/sshd_config` as sshd reads it (keywords in any case, first value wins, `Include` globs read in place, sorted, relative to `/etc/ssh`, at most `MAX_INCLUDE_DEPTH` deep; nothing after a `Match` line, which in an included file ends with that file), OpenSSH's defaults for unset settings. Null when off, on Windows or without a readable `sshd_config`.

### Permission Isolation
Supports separate monitoring user with minimal elevated privileges. Gracefully handles permission errors without breaking transmission.

## Performance Profile

- **Typical execution**: 100-500ms per `beacon:transmit` command
- **Database timeout**: `beacon.query_timeout` (default 5s) connect and per-query limit; health check unhealthy if `SELECT 1` exceeds 3s
- **Extra connections**: one per run (two if `system_db_connection` is set)
- **HTTP timeout**: 10 seconds
- **Runs non-blocking**: Intended for Laravel scheduler, not critical path
- **No N+1 queries**: Uses direct table counts, no relationship loading

## Package Dependency Requirements

From `composer.json`:
```json
"require": {
    "php": "^8.1",
    "illuminate/support": "^10.0|^11.0|^12.0|^13.0",
    "illuminate/cache": "^10.0|^11.0|^12.0|^13.0",
    "illuminate/console": "^10.0|^11.0|^12.0|^13.0",
    "illuminate/database": "^10.0|^11.0|^12.0|^13.0",
    "illuminate/http": "^10.0|^11.0|^12.0|^13.0",
    "dragonmantank/cron-expression": "^3.3.2",
    "guzzlehttp/guzzle": "^7.2|^8.0"
}
```

- Supports Laravel 10, 11, 12, and 13
- `dragonmantank/cron-expression` (already installed through `illuminate/console`) is declared because `Cron\Overdue` uses it directly
- Guzzle is declared because Laravel 10 only suggests it, and the HTTP client needs it to transmit; allow both 7 and 8 (Laravel 13 installs Guzzle 8)
- `ext-openssl` is suggested (SSL expiry check); dev-only: `orchestra/testbench`, `pestphp/pest`
- No external monitoring libraries; uses native PHP for system metrics

## Graceful Degradation Philosophy

Core principle throughout codebase:
- Missing utilities (e.g., `iostat` command) → returns 0
- Unsupported databases (e.g., SQLite for locks) → returns null
- Missing tables (e.g., `request_logs`) → returns 0
- Permission errors (especially SQL Server) → returns null silently
- Exceptions → logged as warnings, transmission continues with safe defaults

Never throws exceptions upward; always returns valid metrics structure.
