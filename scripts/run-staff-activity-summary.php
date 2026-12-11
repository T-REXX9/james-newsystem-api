<?php

declare(strict_types=1);

/**
 * Cron entrypoint: 8 PM Staff Activity summary notifications, then retention cleanup
 * (page visits, active slots and read-request log older than 12 months).
 *
 * Production installs this daily via /etc/cron.d/james-staff-activity-summary (setup.sh):
 *   0 20 * * * www-data flock -n /tmp/james-staff-activity-summary.lock php /path/to/api/scripts/run-staff-activity-summary.php
 */

require dirname(__DIR__) . '/src/Support/Env.php';
require dirname(__DIR__) . '/src/Config.php';
require dirname(__DIR__) . '/src/Database.php';
require dirname(__DIR__) . '/src/Support/Exceptions/HttpException.php';
require dirname(__DIR__) . '/src/Support/LegacyPermissionMapper.php';
require dirname(__DIR__) . '/src/Support/ActionPermissionPolicy.php';
require dirname(__DIR__) . '/src/Support/ReadActivityRecorder.php';
require dirname(__DIR__) . '/src/Http/AuthorizationHeader.php';
require dirname(__DIR__) . '/src/Security/TokenService.php';
require dirname(__DIR__) . '/src/Repositories/AuthRepository.php';
require dirname(__DIR__) . '/src/Repositories/NotificationsRepository.php';
require dirname(__DIR__) . '/src/Repositories/PageActivityRepository.php';
require dirname(__DIR__) . '/src/Repositories/RolePermissionRepository.php';
require dirname(__DIR__) . '/src/Repositories/StaffActivityRepository.php';
require dirname(__DIR__) . '/src/Controllers/StaffActivityController.php';
require dirname(__DIR__) . '/src/Services/StaffActivityBuilder.php';
require dirname(__DIR__) . '/src/Services/StaffActivitySummaryNotifier.php';

use App\Config;
use App\Database;
use App\Repositories\PageActivityRepository;
use App\Security\TokenService;
use App\Services\StaffActivitySummaryNotifier;
use App\Support\Env;
use App\Support\ReadActivityRecorder;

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
    $db = new Database($config);
    $notifier = new StaffActivitySummaryNotifier($db);
    // "Today" from the database clock, the same clock every activity row uses.
    $today = (string) $db->pdo()->query('SELECT CURDATE()')->fetchColumn();
    $sent = 0;
    $failed = 0;
    foreach ($notifier->mainIds() as $mainId) {
        // One company's failure must not skip the others or the cleanup below.
        try {
            $sent += $notifier->run($mainId, $today)['sent'];
        } catch (Throwable $error) {
            $failed++;
            fwrite(STDERR, sprintf("[%s] staff activity summary failed for company %d: %s\n", date('Y-m-d H:i:s'), $mainId, $error->getMessage()));
        }
    }
    $purged = (new PageActivityRepository($db))->purgeOlderThanMonths(12)
        + (new ReadActivityRecorder($db->pdo(), new TokenService($config->authSecret, $config->authTokenTtlSeconds)))->purgeOlderThanMonths(12);
    echo sprintf("[%s] staff activity summary: %d notifications sent, %d companies failed, %d old rows purged\n", date('Y-m-d H:i:s'), $sent, $failed, $purged);
} catch (Throwable $error) {
    fwrite(STDERR, sprintf("[%s] staff activity summary failed: %s\n", date('Y-m-d H:i:s'), $error->getMessage()));
    exit(1);
}
