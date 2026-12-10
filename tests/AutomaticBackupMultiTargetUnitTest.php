<?php

declare(strict_types=1);

require __DIR__ . '/../src/Support/Exceptions/HttpException.php';
require __DIR__ . '/../src/Services/AutomaticBackupSettings.php';
require __DIR__ . '/../src/Services/AutomaticBackupOrganizer.php';
require __DIR__ . '/../src/Services/AutomaticBackupSettingsStore.php';
require __DIR__ . '/../src/Services/AutomaticBackupRunner.php';
require __DIR__ . '/../src/Services/AutomaticBackupSchedulerState.php';
require __DIR__ . '/../src/Services/BackupDestinationLister.php';

use App\Services\AutomaticBackupRunner;
use App\Services\AutomaticBackupSchedulerState;
use App\Services\AutomaticBackupSettingsStore;
use App\Services\BackupDestinationLister;

$passed = 0;
$failed = 0;
$run = static function (string $name, callable $test) use (&$passed, &$failed): void {
    try {
        $test();
        $passed++;
        echo "  PASS {$name}\n";
    } catch (Throwable $error) {
        $failed++;
        echo "  FAIL {$name}: {$error->getMessage()}\n";
    }
};

$tmp = static fn (string $prefix): string => sys_get_temp_dir() . '/' . $prefix . '-' . bin2hex(random_bytes(4));
$rmrf = static function (string $path): void {
    if (!is_dir($path)) {
        @unlink($path);
        return;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $file) {
        $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
    }
    @rmdir($path);
};
$makeDump = static function () use ($tmp): array {
    $path = $tmp('dump') . '.sql.gz';
    file_put_contents($path, 'DUMPDATA');
    return ['path' => $path, 'filename' => basename($path), 'bytes' => 8];
};
$baseSettings = [
    'enabled' => true,
    'frequency' => 'daily',
    'weekly_days' => [],
    'time' => '02:00',
    'destination_path' => '',
    'retention_count' => 3,
];

echo "AutomaticBackupMultiTargetUnitTest\n";

$run('one dump is copied to system storage, secondary disk, and Google Drive', static function () use ($tmp, $rmrf, $makeDump, $baseSettings): void {
    $system = $tmp('sys');
    $secondary = $tmp('hdd');
    mkdir($system, 0700, true);
    mkdir($secondary, 0700, true);
    $store = new AutomaticBackupSettingsStore($tmp('settings') . '.json');
    $store->save(array_merge($baseSettings, [
        'destination_path' => $secondary,
        'secondary_disk_enabled' => true,
        'google_drive_enabled' => true,
    ]));

    $dumps = 0;
    $uploaded = [];
    $runner = new AutomaticBackupRunner(
        $store,
        'demo_db',
        static function () use (&$dumps, $makeDump): array {
            $dumps++;
            return $makeDump();
        },
        static function (): void {
            throw new RuntimeException('no notification expected');
        },
        static fn (): DateTimeImmutable => new DateTimeImmutable('2026-12-10 18:00:00', new DateTimeZone('UTC')),
        $system,
        static function (string $path, string $name, int $keep) use (&$uploaded): string {
            $uploaded[] = [file_get_contents($path), $name, $keep];
            return 'James System Backups/' . $name;
        }
    );

    $result = $runner->runDue(true);
    if ($result['status'] !== 'success') {
        throw new RuntimeException('expected success: ' . json_encode($result));
    }
    if ($dumps !== 1) {
        throw new RuntimeException('expected exactly one dump, got ' . $dumps);
    }
    $file = '/backups/2026/12/demo_db_full_20261211_0200.sql.gz';
    foreach ([$system, $secondary] as $root) {
        if (!is_file($root . $file) || file_get_contents($root . $file) !== 'DUMPDATA') {
            throw new RuntimeException("missing copy under {$root}");
        }
    }
    if ($uploaded !== [['DUMPDATA', 'demo_db_full_20261211_0200.sql.gz', 3]]) {
        throw new RuntimeException('unexpected Drive upload: ' . json_encode($uploaded));
    }
    $saved = $store->load();
    foreach (['system_storage', 'secondary_disk', 'google_drive'] as $target) {
        if (empty($saved['target_status'][$target]['last_success_at'])) {
            throw new RuntimeException("expected success recorded for {$target}");
        }
    }
    $rmrf($system);
    $rmrf($secondary);
});

$run('unplugged secondary disk still backs up to system storage and reports partial', static function () use ($tmp, $rmrf, $makeDump, $baseSettings): void {
    $system = $tmp('sys');
    mkdir($system, 0700, true);
    $store = new AutomaticBackupSettingsStore($tmp('settings') . '.json');
    $store->save(array_merge($baseSettings, ['destination_path' => '/media/missing-' . bin2hex(random_bytes(3))]));

    $notes = [];
    $runner = new AutomaticBackupRunner(
        $store,
        'demo_db',
        $makeDump,
        static function (string $title, string $message) use (&$notes): void {
            $notes[] = $title . ': ' . $message;
        },
        static fn (): DateTimeImmutable => new DateTimeImmutable('2026-12-10 18:00:00', new DateTimeZone('UTC')),
        $system
    );

    $result = $runner->runDue(false);
    if ($result['status'] !== 'partial') {
        throw new RuntimeException('expected partial: ' . json_encode($result));
    }
    if (count($notes) !== 1 || !str_contains($notes[0], 'Secondary hard disk')) {
        throw new RuntimeException('expected one Master notification naming the disk: ' . json_encode($notes));
    }
    $saved = $store->load();
    if (empty($saved['last_success_at']) || empty($saved['target_status']['secondary_disk']['last_failure_message'])) {
        throw new RuntimeException('expected success plus secondary failure recorded');
    }
    $rmrf($system);
});

$run('Google Drive failure does not block local copies', static function () use ($tmp, $rmrf, $makeDump, $baseSettings): void {
    $system = $tmp('sys');
    mkdir($system, 0700, true);
    $store = new AutomaticBackupSettingsStore($tmp('settings') . '.json');
    $store->save(array_merge($baseSettings, ['google_drive_enabled' => true]));

    $runner = new AutomaticBackupRunner(
        $store,
        'demo_db',
        $makeDump,
        static function (): void {},
        static fn (): DateTimeImmutable => new DateTimeImmutable('2026-12-10 18:00:00', new DateTimeZone('UTC')),
        $system,
        static function (): string {
            throw new RuntimeException('Google Drive sign-in expired or was revoked');
        }
    );

    $result = $runner->runDue(true);
    if ($result['status'] !== 'partial' || !str_contains((string) $result['message'], 'Google Drive')) {
        throw new RuntimeException('expected partial with Drive message: ' . json_encode($result));
    }
    if (!is_file($system . '/backups/2026/12/demo_db_full_20261211_0200.sql.gz')) {
        throw new RuntimeException('expected system storage copy');
    }
    $rmrf($system);
});

$run('scheduled run catches up later the same day, once', static function () use ($tmp, $rmrf, $makeDump, $baseSettings): void {
    $system = $tmp('sys');
    mkdir($system, 0700, true);
    $store = new AutomaticBackupSettingsStore($tmp('settings') . '.json');
    $store->save($baseSettings);

    $clock = '2026-12-10 17:30:00'; // 01:30 Manila: before 02:00
    $dumps = 0;
    $runner = new AutomaticBackupRunner(
        $store,
        'demo_db',
        static function () use (&$dumps, $makeDump): array {
            $dumps++;
            return $makeDump();
        },
        static function (): void {},
        static function () use (&$clock): DateTimeImmutable {
            return new DateTimeImmutable($clock, new DateTimeZone('UTC'));
        },
        $system
    );

    if ($runner->runDue()['status'] !== 'skipped') {
        throw new RuntimeException('must not run before the scheduled time');
    }
    $clock = '2026-12-11 01:15:00'; // 09:15 Manila: server was off at 02:00
    if ($runner->runDue()['status'] !== 'success') {
        throw new RuntimeException('expected catch-up run');
    }
    $clock = '2026-12-11 01:16:00';
    if ($runner->runDue()['status'] !== 'skipped' || $dumps !== 1) {
        throw new RuntimeException('must run only once per day');
    }
    $rmrf($system);
});

$run('all locations unavailable on a schedule reports once and does not dump', static function () use ($tmp, $baseSettings): void {
    $store = new AutomaticBackupSettingsStore($tmp('settings') . '.json');
    $store->save(array_merge($baseSettings, [
        'system_storage_enabled' => false,
        'destination_path' => '/media/missing-' . bin2hex(random_bytes(3)),
    ]));
    $notes = 0;
    $runner = new AutomaticBackupRunner(
        $store,
        'demo_db',
        static function (): array {
            throw new RuntimeException('dump must not run');
        },
        static function () use (&$notes): void {
            $notes++;
        },
        static fn (): DateTimeImmutable => new DateTimeImmutable('2026-12-10 18:00:00', new DateTimeZone('UTC'))
    );
    if ($runner->runDue()['status'] !== 'failed' || $runner->runDue()['status'] !== 'skipped' || $notes !== 1) {
        throw new RuntimeException('expected one failure then a skipped slot');
    }
});

$run('picker lists nested /media/<user>/<disk> mounts and flags read-only ones', static function () use ($tmp, $rmrf): void {
    $root = $tmp('media');
    $writable = $root . '/melson/BACKUP HDD';
    $readOnly = $root . '/melson/LOCKED';
    mkdir($writable, 0700, true);
    mkdir($readOnly, 0500, true);
    $mounts = $tmp('mounts');
    file_put_contents($mounts, implode("\n", [
        '/dev/sda1 / ext4 rw 0 0',
        '/dev/sdb1 ' . str_replace(' ', '\\040', $writable) . ' ext4 rw 0 0',
        '/dev/sdc1 ' . $readOnly . ' vfat rw 0 0',
    ]) . "\n");

    $items = (new BackupDestinationLister([$root], $mounts))->listDestinations();
    $byLabel = [];
    foreach ($items as $item) {
        $byLabel[$item['label']] = $item;
    }
    if (($byLabel['BACKUP HDD']['writable'] ?? null) !== true) {
        throw new RuntimeException('expected writable nested disk: ' . json_encode($items));
    }
    $isRoot = function_exists('posix_geteuid') && posix_geteuid() === 0;
    if (!$isRoot && ($byLabel['LOCKED']['writable'] ?? null) !== false) {
        throw new RuntimeException('expected read-only disk flagged: ' . json_encode($items));
    }
    if (isset($byLabel['melson']) && $byLabel['melson']['writable'] === false) {
        throw new RuntimeException('plain non-writable folders should not be listed');
    }
    chmod($readOnly, 0700);
    $rmrf($root);
    @unlink($mounts);
});

$run('scheduler state records heartbeat and hands a queued run to cron once', static function () use ($tmp): void {
    $state = new AutomaticBackupSchedulerState($tmp('scheduler') . '.json');
    if ($state->publicStatus()['installed'] !== false) {
        throw new RuntimeException('no heartbeat yet means not installed');
    }
    $state->update(['last_seen_at' => date('c'), 'run_requested_at' => date('c')]);
    if ($state->publicStatus()['installed'] !== true) {
        throw new RuntimeException('fresh heartbeat means installed');
    }
    if (!$state->takeRunRequest() || $state->takeRunRequest()) {
        throw new RuntimeException('queued run must be taken exactly once');
    }
});

echo "Passed: {$passed}, Failed: {$failed}\n";
exit($failed > 0 ? 1 : 0);
