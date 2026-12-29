# BeaconX

[![Tests](https://github.com/Cypher1983/beaconx/actions/workflows/tests.yml/badge.svg)](https://github.com/Cypher1983/beaconx/actions/workflows/tests.yml)
[![PHP](https://img.shields.io/badge/php-%5E8.1-777BB4?logo=php&logoColor=white)](composer.json)
[![Laravel](https://img.shields.io/badge/laravel-10%20%7C%2011%20%7C%2012%20%7C%2013-FF2D20?logo=laravel&logoColor=white)](composer.json)
[![License](https://img.shields.io/github/license/Cypher1983/beaconx)](LICENSE)

**The Official Monitoring Signal for WatchTowerX.**

BeaconX is a comprehensive Laravel package designed to be installed on client applications. It gathers extensive system, application, and infrastructure health metrics and transmits them back to your central **WatchTowerX** hub for monitoring and alerting.

## Key Features

✅ **Comprehensive Monitoring** - Collects system, application, and database metrics  
✅ **Automatic Scheduling** - Set up once and forget with scheduled transmissions  
✅ **Multi-Database Support** - Works with MySQL, PostgreSQL, SQL Server, and MariaDB  
✅ **Elevated Privileges** - Optional monitoring user for advanced database metrics  
✅ **Cron Job Monitoring** - Wrap system cron jobs to report their last run, exit code and duration  
✅ **Docker Compatible** - Works seamlessly in containerized environments  
✅ **Multi-Tenant Ready** - Full compatibility with Laravel multi-tenancy packages  
✅ **Graceful Degradation** - Returns safe defaults if metrics unavailable  
✅ **Secure** - HTTPS transmission with token authentication  
✅ **Cross-Platform** - Supports Windows, Linux, and macOS  
✅ **Zero Configuration** - Works out of the box with sensible defaults

---

## Quick Start

Get BeaconX monitoring in 3 minutes:

```bash
# 1. Add the repository (BeaconX is not on Packagist), then require the package
composer config repositories.beaconx vcs https://github.com/Cypher1983/beaconx.git
composer require watchtowerx/beaconx

# 2. Publish configuration
php artisan vendor:publish --tag=beacon-config

# 3. Add to .env
echo "WATCHTOWER_HUB_URL=https://your-hub.com/v1/report" >> .env
echo "WATCHTOWER_API_TOKEN=your_token_here" >> .env

# 4. Schedule the command (in routes/console.php)
Schedule::command('beacon:transmit')->everyMinute()->runInBackground()->evenInMaintenanceMode();

# 5. Test it
php artisan beacon:transmit
```

That's it! BeaconX is now monitoring your application.

---

## Installation

### 1. Requirements

- PHP 8.1+ (PHP 7.3 or 7.4 with Laravel 8: BeaconX 7.x, see below)
- Laravel 10.x, 11.x, 12.x, or 13.x

### 2. Add Repository to Composer

Since BeaconX is hosted on GitHub and not available on Packagist, you need to add the repository to your `composer.json`:

```json
{
  "repositories": [
    {
      "type": "vcs",
      "url": "https://github.com/Cypher1983/beaconx.git"
    }
  ]
}
```

### 3. Install via Composer

Composer resolves the correct BeaconX version automatically based on your installed Laravel version, so a plain require works for most apps:

```bash
composer require watchtowerx/beaconx
```

If you need to pin a specific version (e.g. to stay on an older Laravel release), use the compatibility table below to pick a constraint:

| Laravel Version | BeaconX Version | Install Command |
|---|---|---|
| 13.x | ^9.0 | `composer require watchtowerx/beaconx:^9.0` |
| 12.x | ^9.0 | `composer require watchtowerx/beaconx:^9.0` |
| 11.x | ^9.0 | `composer require watchtowerx/beaconx:^9.0` |
| 10.x | ^9.0 | `composer require watchtowerx/beaconx:^9.0` |
| 9.x | not supported | |
| 8.x (PHP 7.3 or 7.4) | ^7.0 | `composer require watchtowerx/beaconx:^7.0` |

> BeaconX 9.x requires PHP 8.1+. Upgrading from 8.x? Read the [9.0.0 release notes](https://github.com/Cypher1983/beaconx/releases/tag/v9.0.0) first: it refuses `http://` hub URLs and verifies the hub's certificate by default.
>
> BeaconX 7.x is for Laravel 8 apps on PHP 7.3 or 7.4, and receives security fixes only (7.0.1 stops the API token from being forwarded on a redirect). It cannot be installed on PHP 8, and so not on Laravel 9 or later.

### 4. Publish Configuration

Publish the beacon.php config file to your application's config directory:

```bash
php artisan vendor:publish --tag=beacon-config
```

## Configuration

### Basic Setup

Add the following keys to your .env file. You can generate the API_TOKEN within your WatchTowerX dashboard.

```env
WATCHTOWER_HUB_URL=https://your-watchtower-hub.com/v1/report
WATCHTOWER_API_TOKEN=your_unique_site_token

# Optional: skip checking the hub's SSL certificate (default: true, verified)
# WATCHTOWER_VERIFY_SSL=false
```

BeaconX verifies the hub's SSL certificate, so the API token cannot be intercepted. Give your hub a trusted certificate; [Let's Encrypt](https://letsencrypt.org) issues them for free. Set `WATCHTOWER_VERIFY_SSL=false` only for a hub with a self-signed certificate on a network you trust.

### Optional Tuning

These settings have sensible defaults and rarely need changing:

| Variable | Default | Purpose |
|---|---|---|
| `WATCHTOWER_DB_TIMEOUT` | `5` | Seconds BeaconX waits to connect to the database and for each monitoring query. BeaconX opens its own copy of the connection with these timeouts (one extra connection per run, two if `DB_MONITOR_CONNECTION` is set), so your application's connections are unaffected. |
| `WATCHTOWER_LOG_THROTTLE` | `60` | Minutes before the same BeaconX warning or error is logged again, so a metric that fails every run (e.g. missing privileges) or a hub that is down does not flood your log. `0` logs every time. Uses your application cache (no throttling with the `array` driver). |
| `WATCHTOWER_HEAVY_METRICS_TTL` | `15` | Minutes to cache metrics that scan the whole schema: database size, largest tables, table fragmentation, tables without a primary key, unused indexes and SQL Server fragmented indexes. `0` disables caching. |
| `WATCHTOWER_CHECK_OS_UPDATES` | `false` | Count pending OS updates on dnf systems (RHEL, AlmaLinux, Rocky, CloudLinux 8+) with `dnf --cacheonly check-update`, which takes a few seconds: run at most every 6 hours (application cache), against the metadata the system's `dnf-makecache` timer keeps, so no network. Ubuntu needs no setting: its counts are read from a file. |
| `WATCHTOWER_CHECK_SSH` | `false` | Report the SSH server's login settings as `security.ssh` (see [Security Monitoring](#security-monitoring)), read from `/etc/ssh/sshd_config` and the files it includes. Off by default: it reports the server's own configuration. |
| `WATCHTOWER_RETRIES` | `2` | Times `beacon:transmit` tries again when the hub cannot be reached or answers with a server error (5xx) or 429, waiting 1 second, then 2, and so on. Other responses, such as 401 or 422, are not retried. `0` sends once. Each attempt has a 10-second timeout, so a hub that never answers holds the command for about 33 seconds with the default. |
| `WATCHTOWER_ALLOW_INSECURE_HUB` | `false` | BeaconX refuses to transmit to a hub URL that does not start with `https://`, because the API token would travel in cleartext. Set to `true` only for a hub reached over a trusted network. |
| `WATCHTOWER_DISK_PATH` | the application directory | A path on the disk reported as `system.disk`. By default BeaconX measures the disk your application lives on, which in a container is its mounted volume rather than the container's own filesystem. Point it elsewhere to watch another disk, e.g. where uploads are stored. |
| `WATCHTOWER_CRON_DIR` | `storage/beaconx/cron` | Where `beaconx-cron` writes the status of the cron jobs it wraps, and where BeaconX reads them (see [Monitoring Cron Jobs](#monitoring-cron-jobs)). Set it in the cron job's environment too, since the wrapper does not read `.env`. |
| `WATCHTOWER_COMPOSER_LOCK` | the application's `composer.lock` | The lock file whose installed packages are reported as `composer` (see [Installed Packages](#installed-packages-composer)). |
| `WATCHTOWER_NPM_LOCK` | the application's `package-lock.json` | The lock file whose production npm packages are reported as `npm` (see [npm Packages](#npm-packages-npm)). |

### Elevated Database Credentials (Optional but Recommended)

BeaconX can monitor advanced database metrics like active locks and transaction counts. These metrics require elevated database privileges that may exceed your standard application database user's permissions.

When `DB_MONITOR_CONNECTION` is set, **all database metrics** run on that connection. The health check (`status`, `latency_ms`) always uses your application's default connection, so a problem with the monitoring user cannot make your database look down. Schema-scoped metrics (size, largest tables, etc.) still inspect your application's database.

#### Why Use Elevated Credentials?

- **Database Lock Monitoring**: Track active locks and wait events
- **Transaction Monitoring**: Monitor transaction counts and states
- **Performance Schema Access**: Query MySQL's `performance_schema` for detailed metrics
- **Privilege Isolation**: Keep elevated credentials separate from your main application user

#### Step-by-Step Setup Guide

##### **Step 1: Create Elevated Database User**

Create a new database user with monitoring privileges. Choose your database type:

**For MySQL/MariaDB:**

```sql
-- Connect to MySQL as root or admin user
mysql -u root -p

-- Create monitoring user
CREATE USER 'beacon_monitor'@'localhost' IDENTIFIED BY 'secure_password_here';

-- Grant monitoring privileges
GRANT USAGE ON *.* TO 'beacon_monitor'@'localhost';
GRANT PROCESS ON *.* TO 'beacon_monitor'@'localhost';
GRANT SELECT ON performance_schema.* TO 'beacon_monitor'@'localhost';
GRANT SELECT ON information_schema.* TO 'beacon_monitor'@'localhost';
GRANT REPLICATION CLIENT ON *.* TO 'beacon_monitor'@'localhost';  -- for SHOW BINARY LOGS
GRANT REPLICATION SLAVE ON *.* TO 'beacon_monitor'@'localhost';   -- for SHOW SLAVE/REPLICA STATUS

-- For older MySQL versions (5.7), also grant innodb_locks access:
GRANT SELECT ON information_schema.innodb_locks TO 'beacon_monitor'@'localhost';

-- Apply changes
FLUSH PRIVILEGES;

-- Verify user creation
SELECT user, host FROM mysql.user WHERE user = 'beacon_monitor';
```

**For PostgreSQL:**

```sql
-- Connect as postgres or superuser
psql -U postgres

-- Create monitoring user
CREATE USER beacon_monitor WITH PASSWORD 'secure_password_here';

-- Grant monitoring privileges
GRANT CONNECT ON DATABASE your_app_database TO beacon_monitor;
GRANT USAGE ON SCHEMA public TO beacon_monitor;
GRANT SELECT ON pg_locks TO beacon_monitor;
GRANT SELECT ON pg_stat_activity TO beacon_monitor;
GRANT SELECT ON pg_stat_bgwriter TO beacon_monitor;
GRANT SELECT ON pg_stat_database TO beacon_monitor;
GRANT SELECT ON pg_stat_user_tables TO beacon_monitor;
GRANT SELECT ON pg_stat_user_indexes TO beacon_monitor;
GRANT SELECT ON pg_statio_user_tables TO beacon_monitor;
GRANT SELECT ON pg_replication_slots TO beacon_monitor;
GRANT SELECT ON pg_stat_replication TO beacon_monitor;
GRANT SELECT ON pg_stat_progress_vacuum TO beacon_monitor;
GRANT pg_monitor TO beacon_monitor;  -- PostgreSQL 10+ convenience role (covers all the above)

-- Apply changes
\c your_app_database
GRANT USAGE ON SCHEMA public TO beacon_monitor;
```

**For SQL Server:**

```sql
-- Connect as sa or admin
USE master;

-- Create login
CREATE LOGIN beacon_monitor WITH PASSWORD = 'secure_password_here';

-- Create database user
USE your_app_database;
CREATE USER beacon_monitor FOR LOGIN beacon_monitor;

-- Grant monitoring permissions (covers all DMV access for BeaconX)
GRANT VIEW SERVER STATE TO beacon_monitor;
GRANT VIEW DATABASE STATE TO beacon_monitor;
```

##### **Step 2: Add Database Connection to config/database.php**

In your `config/database.php`, add a new connection for the monitoring user:

```php
'connections' => [
    'mysql' => [
        'driver' => 'mysql',
        'host' => env('DB_HOST', '127.0.0.1'),
        'port' => env('DB_PORT', 3306),
        'database' => env('DB_DATABASE', 'laravel'),
        'username' => env('DB_USERNAME', 'root'),
        'password' => env('DB_PASSWORD', ''),
        'charset' => 'utf8mb4',
        'collation' => 'utf8mb4_unicode_ci',
        'prefix' => '',
    ],

    // Add new elevated connection
    'mysql_monitor' => [
        'driver' => 'mysql',
        'host' => env('DB_HOST', '127.0.0.1'),
        'port' => env('DB_PORT', 3306),
        'database' => env('DB_DATABASE', 'laravel'),
        'username' => env('DB_MONITOR_USERNAME', 'beacon_monitor'),
        'password' => env('DB_MONITOR_PASSWORD', ''),
        'charset' => 'utf8mb4',
        'collation' => 'utf8mb4_unicode_ci',
        'prefix' => '',
    ],

    // ... other connections
],
```

##### **Step 3: Add Environment Variables**

Add the monitor user credentials to your `.env` file:

```env
# Standard database connection
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=your_app_database
DB_USERNAME=app_user
DB_PASSWORD=app_password

# Elevated monitor user credentials
DB_MONITOR_USERNAME=beacon_monitor
DB_MONITOR_PASSWORD=secure_password_here
```

##### **Step 4: Configure BeaconX**

Update your `config/beacon.php` (or publish it if you haven't already):

```bash
php artisan vendor:publish --tag=beacon-config
```

Then edit `config/beacon.php`:

```php
<?php

return [
    'hub_url' => env('WATCHTOWER_HUB_URL'),
    'token'   => env('WATCHTOWER_API_TOKEN'),

    // Add this line to use elevated credentials for database monitoring
    'system_db_connection' => env('DB_MONITOR_CONNECTION', 'mysql_monitor'),
];
```

##### **Step 5: Update Environment Configuration**

Add to your `.env` file:

```env
# Specify which connection to use for elevated monitoring
DB_MONITOR_CONNECTION=mysql_monitor
```

##### **Step 6: Test the Configuration**

Run the beacon command to verify everything works:

```bash
php artisan beacon:transmit
```

You should see output like:

```
📡 Signal received by WatchTowerX.
```

Check the database metrics in the response to confirm lock monitoring is working.

#### Verification Checklist

- [ ] Monitoring user created in database
- [ ] User has appropriate privileges granted
- [ ] New connection added to `config/database.php`
- [ ] Environment variables set in `.env`
- [ ] `config/beacon.php` updated with system_db_connection
- [ ] `beacon:transmit` command runs successfully
- [ ] Database lock count appears in metrics (not null)

#### Troubleshooting Elevated Credentials

**Problem: Lock count returns null or 0**

- Verify the monitoring user has SELECT privileges on performance_schema/information_schema
- Check database logs for permission denied errors
- Ensure connection name matches exactly in config

**Problem: "Permission denied" error**

```bash
# Check user permissions (MySQL)
SHOW GRANTS FOR 'beacon_monitor'@'localhost';

# Check user login ability
mysql -u beacon_monitor -p your_app_database -e "SELECT 1"
```

**Problem: Connection refused**

- Verify host/port in database connection config
- Ensure monitoring user can connect from application's IP address
- Check firewall rules if using remote database

## Docker Compatibility

BeaconX is fully compatible with Docker containers and works seamlessly in containerized Laravel applications.

### ✅ **Fully Supported Metrics**

- Application identity and runtime versions
- Database health and connection monitoring
- Cache performance statistics
- File permissions and log sizes
- SSL certificate expiry checks
- Session monitoring

### ⚠️ **Limited System Metrics in Minimal Containers**

Some system-level metrics require additional utilities that may not be present in minimal Docker images:

- **RAM Usage**: Reads `/proc/meminfo` (always present on Linux, including containers)
- **CPU Usage**: Reads `/proc/stat` (always present on Linux, including containers); the load-average fallback for other systems needs `nproc`
- **Network I/O**: Requires `/proc/net/dev` access
- **Disk I/O**: Requires `iostat` command
- **System Uptime**: Reads `/proc/uptime` (always present on Linux, including containers)
- **CPU Cores and Total Memory**: Read `/proc/cpuinfo` and `/proc/meminfo` (always present on Linux; in a container they describe the host)

When these utilities are unavailable, BeaconX gracefully returns safe default values (typically `0`) without breaking functionality.

### 🔧 **Recommended Docker Setup**

For full system monitoring capabilities, ensure your Docker image includes the necessary utilities:

```dockerfile
FROM php:8.1-fpm

# Install system monitoring utilities, and the CA certificates used to verify the hub
RUN apt-get update && apt-get install -y \
    sysstat \
    ca-certificates \
    && rm -rf /var/lib/apt/lists/*
```

Or for Alpine-based images:

```dockerfile
RUN apk add --no-cache sysstat ca-certificates
```

The official `php` images already include `ca-certificates`; images built from a bare base need it, or transmission fails with a certificate error even when the hub's certificate is valid.

### 📊 **Docker Metrics Status**

| Metric Category          | Docker Status | Notes                           |
| ------------------------ | ------------- | ------------------------------- |
| **Application Identity** | ✅ Full       | Uses Laravel configuration      |
| **Runtime Versions**     | ✅ Full       | PHP and Laravel versions        |
| **OS Name and Version**  | ✅ Full       | `/etc/os-release`, `php_uname()` |
| **Database Health**      | ✅ Full       | Laravel DB connections          |
| **Cache Stats**          | ✅ Full       | Laravel cache facade            |
| **File Permissions**     | ✅ Full       | Standard PHP file functions     |
| **SSL Certificate**      | ✅ Full       | PHP stream functions            |
| **Log Sizes**            | ✅ Full       | File system access              |
| **Sessions**             | ✅ Full       | Laravel session handling        |
| **Disk Usage**           | ✅ Full       | PHP `disk_free_space()`         |
| **RAM Usage**            | ✅ Full       | `/proc/meminfo`                 |
| **CPU Usage**            | ✅ Full       | `/proc/stat`                    |
| **Network I/O**          | ⚠️ Limited    | Requires `/proc/net/dev` access |
| **Disk I/O**             | ⚠️ Limited    | Requires `iostat` command       |
| **System Uptime**        | ✅ Full       | `/proc/uptime`                  |
| **Host Size**            | ✅ Full       | `/proc/cpuinfo`, `/proc/meminfo`, `disk_total_space()` |

## Laravel Multi-Tenancy Compatibility

BeaconX is fully compatible with Laravel multi-tenancy applications and automatically adapts to tenant-specific contexts.

### ✅ **Fully Supported Features**

- **Database Monitoring**: Automatically monitors the current tenant's database connections and job queues
- **Cache Monitoring**: Respects tenant-specific cache stores and configurations
- **Session Monitoring**: Handles tenant-specific session drivers (database, Redis, file-based)
- **Configuration**: Uses Laravel's standard config system, respecting tenant-specific settings

### ⚠️ **Tenant-Specific Considerations**

Some metrics may vary based on your multi-tenancy implementation:

- **File Permissions**: May check tenant-specific storage paths if your multi-tenancy package isolates file systems
- **Log Files**: Monitors tenant-specific log directories when available
- **SSL Monitoring**: Uses tenant-specific URLs from `config('app.url')`
- **Application Identity**: Displays tenant-specific app names when configured

### 🔧 **Multi-Tenancy Setup Recommendations**

#### **1. Tenant-Specific Configuration**

Make beacon settings tenant-aware:

```php
// In your tenant configuration
'beacon' => [
    'hub_url' => env('TENANT_WATCHTOWER_HUB_URL'),
    'token'   => env('TENANT_WATCHTOWER_API_TOKEN'),
]
```

#### **2. Command Execution**

Ensure the beacon command runs in the correct tenant context:

```php
// Schedule per tenant or globally based on your needs
Schedule::command('beacon:transmit')
    ->everyMinute()
    ->runInBackground()
    ->evenInMaintenanceMode();
```

#### **3. Monitoring Strategy**

Choose your monitoring approach:

- **Per-Tenant**: Run commands in each tenant context for isolated monitoring
- **Global**: Monitor shared infrastructure metrics
- **Hybrid**: Combine tenant-specific data with system-wide metrics

### 📊 **Multi-Tenancy Compatibility Matrix**

| Feature              | Multi-Tenant Status | Notes                                |
| -------------------- | ------------------- | ------------------------------------ |
| **Database Health**  | ✅ Full Support     | Uses tenant's DB connection          |
| **Cache Stats**      | ✅ Full Support     | Respects tenant cache config         |
| **Job Queues**       | ✅ Full Support     | Monitors tenant-specific queues      |
| **File Permissions** | ⚠️ Depends          | May check tenant-specific paths      |
| **Log Files**        | ⚠️ Depends          | May monitor tenant-specific logs     |
| **Sessions**         | ⚠️ Depends          | Depends on session isolation         |
| **System Metrics**   | ✅ Full Support     | System-level (shared across tenants) |
| **SSL Monitoring**   | ⚠️ Depends          | Uses tenant-specific URLs            |
| **App Identity**     | ⚠️ Depends          | May show tenant-specific names       |

## Usage

### Manual Transmission

You can test the signal manually using the following Artisan command:

```bash
php artisan beacon:transmit
```

To see exactly what would be sent without contacting the hub, use `--dry-run`. It prints the payload as JSON and does not need the hub URL or token:

```bash
php artisan beacon:transmit --dry-run
```

### Automatic Scheduling

To keep WatchTowerX updated, configure the beacon transmission in your scheduler. Choose your approach:

#### **Option 1: Using routes/console.php (Laravel 11+)**

```php
<?php

use Illuminate\Support\Facades\Schedule;

// Schedule beacon transmission every minute
Schedule::command('beacon:transmit')
    ->everyMinute()
    ->runInBackground()
    ->evenInMaintenanceMode();
```

#### **Option 2: Using Console Kernel (Laravel 10+)**

Edit `app/Console/Kernel.php`:

```php
protected function schedule(Schedule $schedule)
{
    // Transmit metrics every minute
    $schedule->command('beacon:transmit')
        ->everyMinute()
        ->runInBackground()
        ->evenInMaintenanceMode();
}
```

`evenInMaintenanceMode()` keeps the beacon running while the application is down for maintenance (`php artisan down`, e.g. during a deploy). Laravel skips every other scheduled task then, so without it the hub sees a silence, and `security.maintenance_mode` is never reported as `true`.

#### **Option 3: For Distributed Systems**

On several servers, give each server its own system (and token) in WatchTowerX and run the beacon on all of them, with the schedule above: every server then reports its own CPU, RAM, disk and cron jobs.

Use `onOneServer()` only when several servers share one token and you only want the application metrics (database, queue, cache). It needs a cache store every server shares (Redis, Memcached, database or DynamoDB); with the `file` or `array` store each server takes its own lock and all of them run. The server metrics and `cron.jobs` then come from whichever server ran the beacon that minute, so don't rely on them, and keep `WATCHTOWER_CRON_DIR` on shared storage if you wrap cron jobs, or a job listed in `cron_jobs` is reported overdue by the servers that do not run it:

```php
Schedule::command('beacon:transmit')
    ->everyMinute()
    ->onOneServer()
    ->runInBackground()
    ->evenInMaintenanceMode();
```

#### **Option 4: Custom Frequency**

Adjust transmission frequency based on your monitoring needs:

```php
// Every 5 minutes
Schedule::command('beacon:transmit')->everyFiveMinutes();

// Every hour
Schedule::command('beacon:transmit')->hourly();

// Every 30 seconds (not recommended for production)
Schedule::command('beacon:transmit')->everyThirtySeconds();
```

### Ensure Scheduler is Running

The Laravel scheduler itself must be running. Add the following to your system's crontab:

```bash
* * * * * cd /path/to/application && php artisan schedule:run >> /dev/null 2>&1
```

Or on Windows using Task Scheduler, run every minute:

```cmd
php artisan schedule:run
```

### Testing the Schedule

Verify your scheduler is working:

```bash
# Dry run (see what would execute)
php artisan schedule:list

# Run pending tasks
php artisan schedule:work
```

## Advanced Features

### Request Logging for Performance Metrics

To enable average response time tracking, create a middleware and database table:

```php
// Create migration for request logs
php artisan make:migration create_request_logs_table

// In the migration:
Schema::create('request_logs', function (Blueprint $table) {
    $table->id();
    $table->string('method');
    $table->string('url');
    $table->float('response_time');
    $table->timestamps();
});

// Create middleware
php artisan make:middleware LogRequestTime

// In LogRequestTime middleware:
public function handle($request, Closure $next)
{
    $start = microtime(true);
    $response = $next($request);
    $end = microtime(true);

    DB::table('request_logs')->insert([
        'method' => $request->method(),
        'url' => $request->fullUrl(),
        'response_time' => ($end - $start) * 1000, // milliseconds
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return $response;
}
```

### Cache Monitoring

For enhanced cache statistics, use Redis as your cache driver. BeaconX will automatically detect and report detailed cache metrics including hit rates and cache size.

### Monitoring Cron Jobs

Laravel's scheduler runs `beacon:transmit`, but cron jobs outside Laravel (backups, scripts, other applications) are invisible to it. Wrap them with `beaconx-cron` and BeaconX reports each one's latest run as `cron`:

```cron
# before
0 2 * * * /usr/local/bin/backup.sh --full
# after
0 2 * * * /var/www/app/vendor/bin/beaconx-cron backup -- /usr/local/bin/backup.sh --full
```

The first argument is the job's name (letters, digits, `.`, `-` and `_`), and everything after `--` is the command, run as before:

- The job's output and exit code pass through unchanged, so cron mail and `&&` chains keep working
- No shell is involved: use `sh -c '...'` as the command for pipes or redirects
- Laravel is not booted, so the job starts as fast as it did unwrapped
- The command line is never recorded, since arguments can hold passwords: only the name is reported
- If the status cannot be written, the wrapper warns on stderr and runs the job anyway

Each job's status is a JSON file in `storage/beaconx/cron`. To keep them elsewhere, set `WATCHTOWER_CRON_DIR` in your `.env` for BeaconX *and* in the crontab for the wrapper (or pass `--dir=PATH` before the name), since the wrapper does not read `.env`:

```cron
WATCHTOWER_CRON_DIR=/var/lib/beaconx/cron
0 2 * * * /var/www/app/vendor/bin/beaconx-cron backup -- /usr/local/bin/backup.sh
```

The user running the cron job must be able to write to that directory, and the user running the scheduler must be able to read it. If they differ, give both a shared group, e.g. `chgrp www-data storage/beaconx/cron && chmod 2775 storage/beaconx/cron`.

#### Catching Missed Runs

A job that stops running (removed from the crontab, cron stopped, a typo in the line) leaves no trace. To catch that, tell BeaconX each job's schedule in `config/beacon.php`, copied from the crontab:

```php
'cron_jobs' => [
    'backup' => '0 2 * * *',
    'reports' => ['schedule' => '*/15 * * * *', 'grace' => 10, 'timezone' => 'Africa/Johannesburg'],
],
```

The job is then reported as `overdue` when its schedule was due and it has not started since. `grace` is how many minutes late it may start (default 5), and `timezone` the timezone your crontab runs in (default `app.timezone`; system cron uses the server's timezone, often UTC). A job listed here is reported even before it first runs, as overdue, so run it once by hand after setting it up.

This needs the server to keep reporting: if the whole server goes down, nothing reports the missed run. Alert in WatchTowerX when a beacon stops reporting to cover that.

## Metrics Collected

BeaconX automatically gathers and transmits comprehensive health metrics across multiple categories:

### Report Metadata (`meta`)

- **Collected At:** When collection started, as ISO 8601 UTC (e.g. `2026-12-03T10:15:00Z`)
- **BeaconX Version:** Installed package version (e.g. `v8.4.0`), or `null` if Composer cannot report it. Also sent in the `User-Agent: BeaconX/<version>` header
- **Hostname:** The server's hostname (the container ID in Docker)
- **Environment:** The `APP_ENV` of the client application
- **Collection Time (ms):** How long BeaconX took to collect the metrics

### System Metrics

- **Disk Usage:** Percentage of space used on the disk holding the application (or `WATCHTOWER_DISK_PATH`)
- **RAM Usage:** Percentage of memory in use, from `/proc/meminfo` on Linux: memory not available to new processes, so the page cache counts as free, as in `free`; PowerShell `Get-CimInstance` on Windows (`wmic` where PowerShell is blocked). In a container this is the host's memory
- **CPU Usage:** Percentage of CPU time spent busy, measured over half a second from `/proc/stat` on Linux (time waiting for disk I/O counts as idle, as in `top`); PowerShell `Get-CimInstance` on Windows (`wmic` where PowerShell is blocked), averaged over every processor; load average per core elsewhere. In a container this is the host's CPU
- **Load Average:** The 1, 5 and 15 minute load averages (`load_avg`) — processes running or waiting, including those waiting for disk I/O on Linux. `null` on Windows
- **Network I/O:** Bytes received (`rx`) and transmitted (`tx`) since boot, summed over every real interface, with a per-interface breakdown in `interfaces`. Loopback, container bridges (`docker*`, `veth*`, `br-*`), overlay networks and tunnels are left out, since their traffic is either local or already counted on a real interface. So are bonds, VLANs and host bridges (e.g. `bond0`, `eth0.100`, `br0`): their traffic is counted once, on the interfaces they sit on, as `/sys/class/net` records them. In a container this is the container's own interface
- **Disk I/O:** Read (`reads`) and write (`writes`) operations per second from `iostat`, summed over every whole disk (`sd*`, `vd*`, `xvd*`, `nvme*n*`, `mmcblk*`), with a per-disk breakdown in `devices`. Partitions, RAID (`md*`), LVM (`dm-*`) and loop devices are left out, since their I/O is already counted on the disks beneath them
- **System Uptime:** Seconds since system boot, from `/proc/uptime` on Linux (read directly, so it works where `shell_exec` is disabled); PowerShell `Get-CimInstance` on Windows (`wmic` where PowerShell is blocked). In a container this is the host's uptime
- **CPU Cores:** Logical CPUs (`cpu_cores`), counted in `/proc/cpuinfo` on Linux (as `nproc --all`, without a shell); `NUMBER_OF_PROCESSORS` on Windows. In a container this is the host's CPUs, not a CPU limit. `null` where they cannot be counted
- **Total Memory:** Memory in MB (`ram_total_mb`), `MemTotal` from `/proc/meminfo` on Linux; from the same PowerShell call as RAM usage on Windows. In a container this is the host's memory. `null` where it cannot be read
- **Disk Size:** Size in GiB, as `df -h` counts (`disk_total_gb`), of the disk reported as Disk Usage. `null` where it cannot be read
- **OS Updates:** Under `updates`: `reboot_required` (Debian and Ubuntu: `/var/run/reboot-required`, which package upgrades of the kernel, libc and the like create and a reboot clears), `pending` and `security` (Ubuntu: the counts update-notifier keeps in `/var/lib/update-notifier/updates-available`, the summary shown at login; updates offered only through ESM are not counted; dnf systems with `WATCHTOWER_CHECK_OS_UPDATES=true`: `dnf check-update`) and `checked_at` (when apt last refreshed the Ubuntu counts, or when dnf counted). Read directly, so no shell runs except the opt-in dnf count. `null` where it cannot tell

### Application Workload

- **Queue Driver:** The application's default queue connection (`QUEUE_CONNECTION`). The job counts below only reflect the `database` driver; with Redis, SQS or another driver they stay at 0
- **Failed Jobs:** Total number of failed background jobs, in the table and connection Laravel uses for them (`queue.failed.table`, `queue.failed.database`)
- **Pending Jobs:** Number of queued jobs waiting to be processed, in the jobs table and connection of the database queue (`queue.connections.database.table` and `.connection`, or those of the default queue connection when it uses the `database` driver)
- **Processed Today:** Jobs queued today that are still waiting in the `jobs` table (Laravel deletes jobs once processed, so completed jobs cannot be counted; database queue driver only)

### Database Health

BeaconX collects 37 database metrics across MySQL/MariaDB, PostgreSQL, and SQL Server. Metrics marked with a driver badge are only populated for that driver; all others work cross-driver or degrade gracefully to `null`.

Deadlocks, MySQL slow queries and the SQL Server per-second counters are reported for the interval since the previous report: the server only keeps running totals, so BeaconX keeps the previous reading in the application's cache. They are `null` on the first report after installing (and after the cache is cleared), and always `null` with the `array` cache driver, which forgets everything between runs.

#### Connectivity & Latency
- **Connection Status:** `healthy` / `unhealthy`. An unhealthy report adds an `error` message and keeps every other database key, with the metrics `null` (lists `[]`), so the payload has the same shape either way
- **Query Latency (ms):** Round-trip time for a `SELECT 1` probe
- **DB Size (MB):** Total database size in megabytes
- **Server Version:** The database server's version as it reports it (`server_version`, e.g. `8.0.40`, `10.6.28-MariaDB`, `16.4 (Debian 16.4-1.pgdg120+1)`, `16.0.4135.4` for SQL Server), from one query cached like the schema-wide metrics

#### Connections
- **Active Connections:** Current open connections
- **Max Connections:** Server-configured limit (MySQL, PostgreSQL)
- **Connections Used %:** Active as a percentage of max
- **Aborted Connections:** Cumulative failed connection attempts — signals pool misconfiguration `[MySQL]`
- **Thread Cache Hit Ratio (%):** Connections served from thread cache vs. newly created `[MySQL]`

#### Query Activity
- **Long-Running Queries:** Count of queries running longer than 10 seconds
- **Waiting / Blocked Queries:** Queries blocked waiting on a lock or resource

Both count client sessions only: the server's own background work (MySQL replication and event scheduler threads, PostgreSQL replication senders and autovacuum workers, SQL Server system tasks) runs for as long as the server does and is left out, so an idle server reports `0`.
- **Slow Queries:** Queries logged as slow since the previous report `[MySQL]` / statements in `pg_stat_statements` averaging over 1 second `[PostgreSQL]`
- **Full Table Scans:** Cumulative full scans + full joins — proxy for missing indexes `[MySQL]`
- **Temp Tables to Disk (%):** Percentage of temp tables that spilled to disk — signals `tmp_table_size` pressure `[MySQL]`

#### Transactions & Locks
- **Active Locks:** Number of current database locks
- **Deadlocks:** Deadlocks since the previous report
- **Row Lock Waits:** Cumulative times a query waited for a row lock `[MySQL]`
- **Row Lock Avg Wait (ms):** Average row lock wait time `[MySQL]`
- **Undo History Length:** InnoDB purge backlog — large values mean a long-running transaction is blocking cleanup `[MySQL]`
- **Oldest Open Transaction (s):** Age of the oldest uncommitted transaction — catches stuck transactions
- **Idle-in-Transaction Connections:** Connections with an open transaction but no active query — common application bug that holds locks silently `[PostgreSQL]`

#### Storage & Fragmentation
- **Table Fragmentation (MB):** Wasted space from DELETEs/UPDATEs across all tables `[MySQL]`
- **Tables Without Primary Key:** Count of tables missing a primary key — replication and ORM risk
- **Largest Tables:** Top 5 tables by size (name + MB)
- **Binary Log Disk Usage (MB):** Total disk space consumed by binary logs — unrotated logs silently fill disk `[MySQL]`

#### Buffer / Cache Efficiency
- **Buffer Pool Hit Ratio (%):** Percentage of InnoDB reads served from memory — should stay above 99% `[MySQL]`; equivalent buffer cache ratio for PostgreSQL heap blocks
- **Page Life Expectancy:** Seconds a page stays in the SQL Server buffer pool — below 300 signals memory pressure `[SQL Server]`
- **MSSQL Buffer Cache Hit Ratio (%):** Percentage of page requests served from memory `[SQL Server]`

#### Index Health
- **Unused Indexes:** Count of indexes with zero reads since last restart — maintenance signal
- **MSSQL Fragmented Indexes:** Top 5 indexes with >30% fragmentation and >100 pages (table, index name, fragmentation %) `[SQL Server]`

#### Replication
- **Replication Lag (s):** Seconds behind primary for replica instances
- **Replication Slot WAL Retention (MB):** WAL retained by replication slots — an inactive slot causes unbounded disk growth `[PostgreSQL]`

#### PostgreSQL-Specific
- **Dead Tuples:** Total dead tuples across all user tables — signals VACUUM falling behind
- **Autovacuum Max Staleness (s):** Seconds since the least-recently vacuumed table was processed
- **BGWriter Backend Writes:** Buffers written by backends directly — non-zero means checkpoint cannot keep up with I/O demand
- **Forced Checkpoint Ratio (%):** Percentage of checkpoints that were forced vs. scheduled — high values indicate WAL filling faster than the checkpoint interval

#### SQL Server-Specific
- **MSSQL Batch Requests/sec:** Average batch requests per second since the previous report — load baseline for alerting
- **MSSQL SQL Compilations/sec:** Average SQL compilations per second since the previous report — high values indicate plan cache pressure or unparameterized queries
- **MSSQL Tempdb Used (MB):** Tempdb space in use — exhaustion crashes the entire SQL Server instance

### Cache Performance

- **Cache Driver:** Type of cache driver in use
- **Cache Size:** Number of cached items
- **Hit/Miss Rates:** Cache performance statistics
- **Server Version:** The Redis (or Valkey) server version (`server_version`, e.g. `7.2.5`), from the same `INFO` call as the hit/miss counters; `null` for other cache drivers

### Application Performance

- **Average Response Time:** Mean response time for HTTP requests (requires request logging)

### Security Monitoring

- **SSL Certificate Expiry:** Seconds until the `APP_URL` SSL certificate expires (negative once expired; `null` for `http://` URLs or when the host cannot be reached)
- **File Permissions:** Read/write access for critical files (.env, storage, cache directories)
- **Debug Mode:** `true` when `APP_DEBUG` is on. Alert on this in production: debug pages expose stack traces and environment details
- **Maintenance Mode:** `true` while the application is down via `php artisan down` (`null` if it cannot be determined)
- **PHP Settings (`php_config`):** `expose_php`, `display_errors`, `allow_url_include` and `allow_url_fopen` as booleans, `open_basedir` as whether one is set, and `sapi`, the PHP the values were read from. `beacon:transmit` runs from the command line, whose `php.ini` can differ from the web server's (`display_errors` is often on for the CLI only), so read them with `sapi` in mind. `null` where a value cannot be read
- **Session Cookie (`session_config`):** How Laravel sets its session cookie, from `config/session.php`: `driver`, `secure` (`null` when `SESSION_SECURE_COOKIE` is not set, so the cookie also travels over plain http), `http_only`, `same_site` (lower case, `null` when unset), `encrypt`, `lifetime` (minutes) and `expire_on_close`. Never the cookie's name or any session contents
- **Exposed Files (`exposed_files`):** `env_mode`, the permissions of `.env` (e.g. `"0640"`), and `env_world_readable`, whether every user on the server can read it (`null` on Windows or without a `.env`); `public_files`, the names of risky entries directly in `public/` that anyone could download: any `.env*`, `.git` and other version control directories, `.htpasswd`, `phpinfo.php`/`info.php`/`adminer.php`, `composer.json`/`.lock`, `auth.json`, `error_log`, and backups, dumps, archives and logs (`.sql`, `.bak`, `.zip`, `.tar.gz`, `.log` and the like). Not recursive, at most 50 names. Only names and permissions are read, never contents
- **Listening Ports (`listening_ports`):** The TCP ports the server listens on for other hosts, as `address` (e.g. `0.0.0.0`, `::` or a specific address) and `port`, sorted by port, from `/proc/net/tcp` and `/proc/net/tcp6`; sockets bound to loopback (`127.0.0.1`, `::1`) are left out, at most 200. Lets the hub spot a database or cache port open to the outside. Read directly, so no root, shell or `netstat`/`ss` is needed, but the program behind a port is not known. In a container these are the container's own ports, not the host's. `null` on Windows or where `/proc` cannot be read
- **SSH Login (`ssh`, opt-in):** With `WATCHTOWER_CHECK_SSH=true`, the OpenSSH server's `permit_root_login` (`yes`, `no`, `prohibit-password`, ...), `password_authentication` and `port`, read from `/etc/ssh/sshd_config` as sshd reads it: the first value set wins, `Include` files (e.g. `sshd_config.d/*.conf`) are read in place, and settings inside `Match` blocks are ignored. Unset settings are reported with OpenSSH's defaults (`prohibit-password`, `true`, `22`). Read directly, so no root or shell is needed where the file is readable (it usually is). `null` when off, on Windows, or where the file cannot be read

### Operational Metrics

- **Log File Sizes:** Size of application log files
- **Active Sessions:** Sessions active in the last 30 minutes. For the `database` driver, counted in the table and connection Laravel uses (`session.table`, `session.connection`); for the `file` driver, recently modified session files; `0` for other drivers

### Cron Jobs (`cron`)

One entry in `jobs` per cron job wrapped with `beaconx-cron` or listed in `cron_jobs` (see [Monitoring Cron Jobs](#monitoring-cron-jobs)), sorted by name:

- **Name:** The name given to the wrapper
- **Status:** `running`, `success` (exit code 0), `failed`, or `interrupted` when the wrapper disappeared before recording the outcome (killed, or the server rebooted). Interrupted jobs are detected on Linux and macOS for jobs on the server sending the report; elsewhere they stay `running`
- **Started At / Finished At:** ISO 8601 UTC (`finished_at` is `null` while running)
- **Duration (ms):** How long the last finished run took
- **Exit Code:** The job's exit code: 128 + the signal number when killed by a signal, 127 when it could not be started
- **Last Success At:** When the job last exited with 0, kept through failed runs (`null` if it never has)
- **Hostname:** The server the job ran on
- **Schedule:** The job's schedule from `cron_jobs` (`null` if not configured)
- **Overdue:** `true` when the schedule was due more than the grace period ago and the job has not started since, or it has never run; `null` without a schedule

`runs` lists every finished run since the last report WatchTowerX accepted, oldest first (at most 500), so a job that fails between two reports is not missed. Each has `name`, `status` (`success` or `failed`), `started_at`, `finished_at`, `duration_ms` and `exit_code`. The wrapper keeps the last 200 runs of each job in `<name>.runs.jsonl` beside its status file; after a report is accepted, only later runs are sent.

### Runtime Environment

- **Identity:** The APP_NAME defined in your client application
- **PHP Version:** Current PHP version
- **Laravel Version:** Current Laravel framework version
- **Operating System:** PHP's OS family (`Windows`, `Linux`, `Darwin`, `BSD`, `Solaris` or `Unknown`). Explains why network I/O and disk I/O are 0 on Windows
- **OS Name and Version:** The distribution's name (`os_name`, e.g. `Ubuntu`, `AlmaLinux`) and version without its codename (`os_version`, e.g. `24.04.1 LTS`, `8.10`), read from `/etc/os-release` on Linux (no shell or `lsb_release` needed); `Windows` and its build (e.g. `build 26100 (Windows Server 2025)`) on Windows. In a container this is the container image's OS. `null` where it cannot be read
- **Kernel:** The kernel release from `php_uname('r')` (`kernel`, e.g. `6.8.0-49-generic`; `10.0` on Windows). `null` where `php_uname` is disabled

### Installed Packages (`composer`)

The application's installed Composer packages, so the hub can warn about packages with known security advisories:

- **Content Hash:** The `content-hash` of `composer.lock` (`content_hash`), sent with every report; it changes whenever the locked packages do
- **Packages:** The production packages from `composer.lock` (`packages`: `name` and `version`, sorted by name; `require-dev` packages are left out), at most 1000. Sent only when the content hash has changed since the hub last accepted the list, or once a day; otherwise `null`, so most reports stay small. `beacon:transmit` remembers an accepted list in your application cache (with the `array` driver it is sent every time)

Both are `null` when `composer.lock` is missing or cannot be read. Only package names and versions are sent, never the lock file's sources, URLs or other contents.

### npm Packages (`npm`)

The application's production npm packages, which end up in the JavaScript it serves, so the hub can warn about packages with known security advisories:

- **Content Hash:** A SHA-256 of `package-lock.json` (`content_hash`), sent with every report; it changes whenever the locked packages do
- **Packages:** The production packages from `package-lock.json` (`packages`: `name` and `version`, one entry per installed name and version, sorted), at most 2000. Dev dependencies (`"dev": true` or `"devOptional": true`) are left out, as are workspace links and git, file and URL dependencies. Lockfile versions 1, 2 and 3 are read. Sent only when the hash has changed since the hub last accepted the list, or once a day, like the Composer list

Both are `null` when `package-lock.json` is missing or cannot be read (yarn and pnpm lock files are not read). Only package names and versions are sent.

## Security

Data is transmitted over HTTPS, with the hub's certificate verified and redirects never followed, and authenticated via a secure X-Beacon-Token header. No sensitive environment variables (like .env contents) are ever transmitted. All metrics are designed to be safe for external monitoring without exposing confidential information.

## Error Handling

BeaconX includes comprehensive error handling for all metrics. If a metric cannot be collected (due to permissions, missing dependencies, or system limitations), it gracefully degrades by returning safe default values and logging warnings for debugging.

## Contributing

BeaconX provides comprehensive monitoring across 37 database metrics and covers system, cache, security, session, and runtime telemetry. If you wish to extend the metrics gathered or add new monitoring features, please submit a PR to the internal watchtowerx/beaconx repository. The package is designed to be extensible while maintaining performance and security standards.

### Running the Tests

The test suite uses [Pest](https://pestphp.com) with [Orchestra Testbench](https://packages.tools/testbench) and a SQLite database, so it needs no running application or database server:

```bash
composer install
composer test
```

`tests/Feature/PayloadShapeTest.php` pins the payload the WatchTowerX hub consumes. New keys may be added, but if that test fails because an existing key was renamed, removed or changed type, the change will break the hub. GitHub Actions runs the suite on PHP 8.1–8.5 against Laravel 10–13.

The MySQL, MariaDB, PostgreSQL and SQL Server metrics are covered by a separate `Integration` suite, which runs against a real database server and is skipped unless `DB_INTEGRATION_DRIVER` is set. It creates two small `beaconx_*` tables in the database you point it at, so use a disposable one:

```bash
DB_INTEGRATION_DRIVER=pgsql \
DB_INTEGRATION_USERNAME=postgres \
DB_INTEGRATION_PASSWORD=secret \
composer test:integration
```

| Variable | Default |
|---|---|
| `DB_INTEGRATION_DRIVER` | none: `mysql`, `mariadb`, `pgsql` or `sqlsrv` |
| `DB_INTEGRATION_HOST` | `127.0.0.1` |
| `DB_INTEGRATION_PORT` | the driver's standard port |
| `DB_INTEGRATION_DATABASE` | `beaconx` |
| `DB_INTEGRATION_USERNAME` / `DB_INTEGRATION_PASSWORD` | empty |

GitHub Actions runs it against MySQL 8.4, MariaDB 11, PostgreSQL 16 and 17, and SQL Server 2022.

## FAQ

### Installation & Setup

**Q: Where do I get the WATCHTOWER_API_TOKEN?**

A: Generate your unique site token in your WatchTowerX dashboard under Settings → API Tokens → Create New Beacon Token.

**Q: Do I need to create the elevated database user?**

A: No, it's optional. The package works without it and will return 0 for lock counts. Create an elevated user only if you need detailed lock monitoring.

**Q: Can I use BeaconX with HTTP instead of HTTPS?**

A: Only if you opt in. BeaconX refuses to transmit to an `http://` hub URL, because the API token would be sent in cleartext; set `WATCHTOWER_ALLOW_INSECURE_HUB=true` for a hub reached over a trusted network (e.g. a private network or `localhost`). The hub's SSL certificate is verified by default; set `WATCHTOWER_VERIFY_SSL=false` only for a self-signed certificate on a network you trust.

### Configuration

**Q: How often should I transmit metrics?**

A: Every minute is recommended for real-time monitoring. Adjust `->everyMinute()` in your console scheduler based on your needs. Every 5 minutes is acceptable for most applications.

**Q: Can I use a custom database connection name?**

A: Yes! Set `DB_MONITOR_CONNECTION` to your custom connection name in `.env` and configure it in `config/database.php`.

**Q: What if my database user doesn't have elevated privileges?**

A: BeaconX gracefully falls back to basic database health checks. Lock counts and other privileged metrics will return 0 or null, but the connection status and latency will still be monitored. Each failing metric logs a warning at most once per `WATCHTOWER_LOG_THROTTLE` minutes.

### Metrics & Monitoring

**Q: Why is my CPU usage always 0 on Windows?**

A: BeaconX reads CPU, RAM and uptime through PowerShell (`Get-CimInstance`), falling back to `wmic`, which is removed from Windows 11 24H2 and Server 2025. Check that the user running the scheduler can start `powershell.exe` (AppLocker or similar policies can block it) and run `shell_exec`.

**Q: Why are system metrics returning 0 in Docker?**

A: Some utilities like `npm` and `iostat` may not be installed. Install them in your Docker image - see the Docker Compatibility section for details.

**Q: How do I enable request logging for response time metrics?**

A: Create a middleware to log request times to a `request_logs` table. See the Advanced Features section for complete implementation.

**Q: What's the difference between active sessions and pending jobs?**

A: **Active sessions** = currently logged-in users. **Pending jobs** = background tasks queued in the jobs table waiting to be processed.

### Database Monitoring

**Q: Why does my lock count show null?**

A: This usually means:

1. The monitoring user doesn't have SELECT permission on performance_schema
2. The database connection isn't set up correctly
3. The database driver doesn't support lock monitoring (e.g., SQLite)

Check your database logs and verify user permissions.

**Q: Do I need to restart Laravel after adding elevated credentials?**

A: Yes, restart your Laravel application (or queue workers) to pick up new environment variables.

**Q: Will monitoring queries affect my database performance?**

A: No, these are read-only queries that execute in milliseconds. The performance_schema is designed for this purpose.

**Q: Why do most new database metrics return `null`?**

A: Many metrics are driver-specific — for example, `undo_history_length` only applies to MySQL, `dead_tuples` only to PostgreSQL, and `mssql_tempdb_used_mb` only to SQL Server. A `null` value means the metric is not applicable to your database driver, not that something is broken.

**Q: Why does `idle_in_transaction_connections` matter?**

A: A connection in the `idle in transaction` state has opened a transaction but sent no query. It holds any locks it acquired until it commits or times out. This is a common application bug (e.g., a connection returned to the pool mid-transaction) that causes seemingly random lock timeouts elsewhere. Alert on this metric if it stays non-zero for extended periods.

**Q: My `replication_slot_wal_retention_mb` is growing — what should I do?**

A: An inactive or stalled replication slot causes PostgreSQL to retain all WAL segments since the slot's restart LSN. This can fill your disk entirely. Identify unused slots with `SELECT * FROM pg_replication_slots WHERE active = false` and drop them with `SELECT pg_drop_replication_slot('slot_name')` if no longer needed.

**Q: What does a high `forced_checkpoint_ratio` mean?**

A: PostgreSQL triggers checkpoints either on schedule (`checkpoints_timed`) or because the WAL has filled (`checkpoints_req`). A high forced ratio means your WAL is filling faster than your checkpoint interval — increase `max_wal_size` or reduce `checkpoint_completion_target` to spread I/O.

**Q: Does `slow_queries` count since the server started?**

A: On MySQL and MariaDB, no: it is the number of queries logged as slow since the previous report. The server only keeps a running total, so BeaconX keeps the last reading in the application's cache; it is `null` on the first report and with the `array` cache driver. On PostgreSQL it is the number of statements in `pg_stat_statements` that average over 1 second.

### Troubleshooting

**Q: I see "Hub URL or Token not found in .env"**

A: Make sure both `WATCHTOWER_HUB_URL` and `WATCHTOWER_API_TOKEN` are set in your `.env` file, and run `php artisan config:cache` if using configuration caching.

**Q: I see "The hub URL must start with https://"**

A: `WATCHTOWER_HUB_URL` starts with `http://`, so the API token would be sent in cleartext. Use the hub's `https://` address, or set `WATCHTOWER_ALLOW_INSECURE_HUB=true` if the hub is only reachable over a trusted network. This is also logged as `BeaconX: Hub URL is not https`.

**Q: Connection to the WatchTowerX hub is failing**

A: The scheduler discards the command's output, so BeaconX also logs each failed transmission to your application log (e.g. `storage/logs/laravel.log`): `BeaconX: Hub rejected the signal (HTTP 401)` with the hub's response, `BeaconX: Failed to transmit signal` with the error, or `BeaconX: Hub URL or token not configured`. Each is logged at most once per `WATCHTOWER_LOG_THROTTLE` minutes. Run `php artisan beacon:transmit` by hand to see the result immediately. Then check:

1. Hub URL is correct and reachable
2. API token is valid
3. Your firewall allows outgoing HTTPS connections
4. The hub server is running and responding

**Q: The hub rejected the signal with HTTP 301, 302, 307 or 308**

A: BeaconX never follows redirects, so the API token is never sent to a host other than the one you configured. A 3xx means `WATCHTOWER_HUB_URL` is not the hub's final address (e.g. `http://` instead of `https://`, a missing or extra trailing slash, or an old domain). Set it to the URL the redirect points to.

**Q: Some metrics show 0 but I expect them to be non-zero**

A: This typically happens when:

1. Required system utilities aren't installed (see Docker Compatibility)
2. The application doesn't have sufficient permissions
3. The feature hasn't been set up yet (e.g., request logging, sessions)

Run the beacon command with verbose logging to debug:

```bash
php artisan beacon:transmit --verbose
```

**Q: Certificate SSL errors when transmitting**

A: BeaconX verifies the hub's certificate unless `WATCHTOWER_VERIFY_SSL=false`. The error is logged as `BeaconX: Failed to transmit signal`. Check:

1. **The hub has a trusted certificate.** A self-signed certificate fails verification; get a free one from [Let's Encrypt](https://letsencrypt.org), or set `WATCHTOWER_VERIFY_SSL=false` if the hub is only reachable over a network you trust
2. **The certificate has not expired.** Let's Encrypt certificates last 90 days; if the hub's automatic renewal stopped, transmissions start failing
3. **PHP can find the CA certificates** ("unable to get local issuer certificate" with a valid certificate). On Windows, PHP often has none configured: download [`cacert.pem`](https://curl.se/docs/caextract.html) and set `curl.cainfo` and `openssl.cafile` to it in `php.ini`. In Docker, install the `ca-certificates` package
4. **The certificate chain is complete** (the hub serves its intermediate certificates)
5. **System time is correct** (SSL validation depends on this)

### Performance & Optimization

**Q: Will running beacon:transmit every minute impact my app?**

A: No, the metrics collection and transmission take typically 100-500ms and run asynchronously. The command is non-blocking.

**Q: Can a slow or unreachable database make beacon:transmit hang?**

A: No. BeaconX connects through its own copy of the connection with a connect timeout and a per-query timeout (`WATCHTOWER_DB_TIMEOUT`, default 5s; on MySQL/MariaDB the query timeout applies to `SELECT` statements only). A query that exceeds it reports `null`. An unreachable database host can take up to twice the timeout to fail, because Laravel retries a timed-out connection once; after that, the remaining metrics on that connection fail immediately instead of each waiting again. Schema-wide metrics are cached for `WATCHTOWER_HEAVY_METRICS_TTL` minutes so they do not run every minute.

**Q: Should I run beacon:transmit on one server or all servers in a cluster?**

A: On **all servers**, each with its own token, so each server's CPU, RAM, disk and cron jobs are reported. Run it on **one server only** (`->onOneServer()`, with a cache store every server shares) only when the servers share one token and you need just the application metrics: the server metrics and cron jobs would otherwise switch between servers from one report to the next. See [Option 3: For Distributed Systems](#option-3-for-distributed-systems).

**Q: How does the hub tell apart servers or environments that share an APP_NAME?**

A: Every report carries `meta.hostname` and `meta.environment` alongside `identity` (the `APP_NAME`). Use `identity` + `environment` to separate production from staging, and `hostname` to separate the servers of one load-balanced application. In Docker the hostname is the container ID, which changes when the container is recreated; set a stable hostname (for example `hostname:` in `docker-compose.yml`) if you need continuity across deploys.

**Q: Can I customize which metrics are collected?**

A: Currently, all metrics are collected. Future versions will support selective metric collection. For now, all data collected is transmitted.

## Support

For issues or questions about BeaconX:

1. Check the FAQ above
2. Review the inline code documentation
3. Check the WatchTowerX hub logs
4. Open an issue on the internal repository

## License

BeaconX is open-source software licensed under the MIT license.
