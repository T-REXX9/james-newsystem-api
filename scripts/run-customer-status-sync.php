<?php

declare(strict_types=1);

/**
 * Cron entrypoint: auto-set Customer Status Active / Inactive from purchases
 * (inactive = no Invoice / Order Slip for 3 months or more).
 *
 * Production installs this hourly via /etc/cron.d/james-customer-status-sync (setup.sh):
 *   7 * * * * www-data flock -n /tmp/james-customer-status-sync.lock php /path/to/api/scripts/run-customer-status-sync.php
 */

require dirname(__DIR__) . '/src/Support/Env.php';
require dirname(__DIR__) . '/src/Config.php';
require dirname(__DIR__) . '/src/Database.php';
require dirname(__DIR__) . '/src/Repositories/CustomerDatabaseRepository.php';
require dirname(__DIR__) . '/src/Services/CustomerActivityStatusService.php';

use App\Config;
use App\Database;
use App\Services\CustomerActivityStatusService;
use App\Support\Env;

Env::load(dirname(__DIR__) . '/.env');
date_default_timezone_set((string) Env::get('APP_TIMEZONE', 'Asia/Manila'));

$config = new Config(
    (string) Env::get('APP_ENV', 'production'),
    filter_var(Env::get('APP_DEBUG', false), FILTER_VALIDATE_BOOL),
    (string) Env::get('APP_ALLOWED_ORIGIN', '*'),
    (string) Env::get('AUTH_SECRET', (string) Env::get('APP_KEY', 'change-me-in-env')),
    (int) Env::get('AUTH_TOKEN_TTL_SECONDS', 315360000),
    (string) Env::get('DB_HOST', '127.0.0.1'),
    (int) Env::get('DB_PORT', 3306),
    (string) Env::get('DB_NAME', ''),
    (string) Env::get('DB_USER', ''),
    (string) Env::get('DB_PASS', '')
);

try {
    $result = (new CustomerActivityStatusService(new Database($config)))->sync();
    if ($result['activated'] > 0 || $result['deactivated'] > 0 || in_array('--verbose', $argv ?? [], true)) {
        echo sprintf(
            "[%s] customer status sync: %d set Active, %d set Inactive (cutoff %s)\n",
            date('Y-m-d H:i:s'),
            $result['activated'],
            $result['deactivated'],
            $result['cutoff_date']
        );
    }
} catch (Throwable $error) {
    fwrite(STDERR, sprintf("[%s] customer status sync failed: %s\n", date('Y-m-d H:i:s'), $error->getMessage()));
    exit(1);
}
