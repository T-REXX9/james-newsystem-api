<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

final class AutomaticBackupRunner
{
    private const TARGET_LABELS = [
        AutomaticBackupSettings::TARGET_SYSTEM => 'System storage',
        AutomaticBackupSettings::TARGET_SECONDARY => 'Secondary hard disk',
        AutomaticBackupSettings::TARGET_GOOGLE_DRIVE => 'Google Drive',
    ];

    /**
     * @param callable(): array{path: string, filename: string, bytes: int} $createDump
     * @param callable(string, string): void $notifyMaster
     * @param callable(): DateTimeImmutable $now
     * @param string $systemStorageRoot Server-disk folder for the "System storage" target; '' disables that target.
     * @param (\Closure(string, string, int): string)|null $uploadToGoogleDrive
     *        Receives (dump path, file name, retention count) and returns a short location label.
     */
    public function __construct(
        private readonly AutomaticBackupSettingsStore $store,
        private readonly string $databaseName,
        private readonly \Closure $createDump,
        private readonly \Closure $notifyMaster,
        private readonly \Closure $now,
        private readonly string $systemStorageRoot = '',
        private readonly ?\Closure $uploadToGoogleDrive = null
    ) {
    }

    public function systemStorageRoot(): string
    {
        return $this->systemStorageRoot;
    }

    /**
     * @return array{status: string, message?: string, path?: string, targets?: array<string, mixed>}
     */
    public function runDue(bool $force = false): array
    {
        $settings = $this->store->load();
        if (!$force && !($settings['enabled'] ?? false)) {
            return ['status' => 'skipped', 'message' => 'Automatic Backup is disabled'];
        }

        $now = ($this->now)()->setTimezone(new DateTimeZone(AutomaticBackupSettings::TIMEZONE));
        if (!$force && !$this->isDue($settings, $now)) {
            return ['status' => 'skipped', 'message' => 'Automatic Backup is not due'];
        }

        $runKey = $now->format('Y-m-d') . 'T' . (string) ($settings['time'] ?? '02:00');
        if (!$force && ($settings['last_run_key'] ?? null) === $runKey) {
            return ['status' => 'skipped', 'message' => 'Automatic Backup already ran for this slot'];
        }

        $targets = $this->enabledTargets($settings);
        if ($targets === []) {
            return $this->finish($settings, $runKey, $now, [], 'No backup location is turned on.', !$force);
        }

        /** @var array<string, array{ok: bool, message: string}> $results */
        $results = [];
        $ready = [];
        foreach ($targets as $target => $root) {
            if ($target === AutomaticBackupSettings::TARGET_GOOGLE_DRIVE) {
                $ready[$target] = $root;
                continue;
            }
            if ($root === '' || !is_dir($root) || !is_writable($root)) {
                $results[$target] = [
                    'ok' => false,
                    'message' => $target === AutomaticBackupSettings::TARGET_SECONDARY
                        ? 'Backup Destination is missing, unmounted, or not writable.'
                        : 'System storage folder is missing or not writable.',
                ];
                continue;
            }
            $ready[$target] = $root;
        }

        // Nothing can receive the dump. A manual run keeps the slot open so the
        // scheduled run can still happen; a scheduled run reports once per slot.
        if ($ready === []) {
            return $this->finish($settings, $runKey, $now, $results, null, !$force);
        }

        $tempPath = null;
        try {
            $dump = ($this->createDump)();
            $tempPath = (string) ($dump['path'] ?? '');
            if ($tempPath === '' || !is_file($tempPath)) {
                throw new RuntimeException('Database dump produced no file');
            }
        } catch (\Throwable $error) {
            $this->removeTemp($tempPath);
            foreach (array_keys($ready) as $target) {
                $results[$target] = ['ok' => false, 'message' => $error->getMessage()];
            }
            return $this->finish($settings, $runKey, $now, $results, null, true);
        }

        $retention = (int) ($settings['retention_count'] ?? 14);
        $firstPath = null;
        foreach ($ready as $target => $root) {
            try {
                if ($target === AutomaticBackupSettings::TARGET_GOOGLE_DRIVE) {
                    if ($this->uploadToGoogleDrive === null) {
                        throw new RuntimeException('Google Drive is not connected.');
                    }
                    $location = ($this->uploadToGoogleDrive)(
                        $tempPath,
                        basename(AutomaticBackupOrganizer::organizedDumpPath('', $this->databaseName, $now)),
                        $retention
                    );
                    $results[$target] = ['ok' => true, 'message' => $location];
                    continue;
                }

                $path = $this->copyToLocalTarget($tempPath, $root, $now, $retention);
                $firstPath ??= $path;
                $results[$target] = ['ok' => true, 'message' => $path];
            } catch (\Throwable $error) {
                $results[$target] = ['ok' => false, 'message' => $error->getMessage()];
            }
        }
        $this->removeTemp($tempPath);

        $result = $this->finish($settings, $runKey, $now, $results, null, true);
        if ($firstPath !== null) {
            $result['path'] = $firstPath;
        }
        return $result;
    }

    /**
     * @param array<string, mixed> $settings
     * @return array<string, string> target => local root ('' for Google Drive)
     */
    private function enabledTargets(array $settings): array
    {
        $targets = [];
        if ($this->systemStorageRoot !== '' && (bool) ($settings['system_storage_enabled'] ?? true)) {
            if (!is_dir($this->systemStorageRoot)) {
                @mkdir($this->systemStorageRoot, 0700, true);
            }
            $targets[AutomaticBackupSettings::TARGET_SYSTEM] = $this->systemStorageRoot;
        }
        if (AutomaticBackupSettings::secondaryDiskEnabled($settings)) {
            $targets[AutomaticBackupSettings::TARGET_SECONDARY] = trim((string) ($settings['destination_path'] ?? ''));
        }
        if ((bool) ($settings['google_drive_enabled'] ?? false)) {
            $targets[AutomaticBackupSettings::TARGET_GOOGLE_DRIVE] = '';
        }
        return $targets;
    }

    private function copyToLocalTarget(string $tempPath, string $root, DateTimeImmutable $now, int $retention): string
    {
        $target = AutomaticBackupOrganizer::organizedDumpPath($root, $this->databaseName, $now);
        $targetDir = dirname($target);
        if (!is_dir($targetDir) && !@mkdir($targetDir, 0700, true) && !is_dir($targetDir)) {
            throw new RuntimeException('Unable to create organized backup directory');
        }

        $partial = $target . '.part';
        if (!@copy($tempPath, $partial) || !@rename($partial, $target)) {
            @unlink($partial);
            throw new RuntimeException('Unable to write dump to Backup Destination');
        }
        if (filesize($target) !== filesize($tempPath)) {
            @unlink($target);
            throw new RuntimeException('Backup copy is incomplete (disk full?)');
        }

        AutomaticBackupOrganizer::applyRetention($root, $this->databaseName, $retention);
        return $target;
    }

    /**
     * @param array<string, mixed> $settings
     * @param array<string, array{ok: bool, message: string}> $results
     * @return array{status: string, message?: string, targets: array<string, mixed>}
     */
    private function finish(
        array $settings,
        string $runKey,
        DateTimeImmutable $now,
        array $results,
        ?string $globalFailure,
        bool $consumeRunSlot
    ): array {
        $stamp = $now->format('c');
        $targetStatus = is_array($settings['target_status'] ?? null) ? $settings['target_status'] : [];
        $failures = [];
        $successes = 0;
        foreach ($results as $target => $result) {
            $previous = is_array($targetStatus[$target] ?? null) ? $targetStatus[$target] : [];
            if ($result['ok']) {
                $successes++;
                $targetStatus[$target] = [
                    'last_success_at' => $stamp,
                    'last_failure_at' => null,
                    'last_failure_message' => null,
                    'last_location' => $result['message'],
                ];
            } else {
                $failures[] = (self::TARGET_LABELS[$target] ?? $target) . ': ' . $result['message'];
                $targetStatus[$target] = array_merge($previous, [
                    'last_failure_at' => $stamp,
                    'last_failure_message' => $result['message'],
                ]);
            }
        }
        if ($globalFailure !== null) {
            $failures[] = $globalFailure;
        }

        $settings['target_status'] = $targetStatus;
        if ($successes > 0) {
            $settings['last_success_at'] = $stamp;
        }
        if ($failures === []) {
            $settings['last_failure_at'] = null;
            $settings['last_failure_message'] = null;
        } else {
            $settings['last_failure_at'] = $stamp;
            $settings['last_failure_message'] = implode(' | ', $failures);
        }
        if ($consumeRunSlot) {
            $settings['last_run_key'] = $runKey;
        }
        $this->store->save($settings);

        if ($failures !== []) {
            ($this->notifyMaster)(
                $successes > 0 ? 'Automatic Backup partly failed' : 'Automatic Backup failed',
                implode(' | ', $failures)
            );
        }

        $status = $failures === [] ? 'success' : ($successes > 0 ? 'partial' : 'failed');
        $response = ['status' => $status, 'targets' => $targetStatus];
        if ($failures !== []) {
            $response['message'] = implode(' | ', $failures);
        }
        return $response;
    }

    private function removeTemp(?string $tempPath): void
    {
        if (is_string($tempPath) && $tempPath !== '' && is_file($tempPath)) {
            @unlink($tempPath);
        }
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function isDue(array $settings, DateTimeImmutable $now): bool
    {
        // Catch up later the same day if the server was off or busy at the exact minute;
        // last_run_key keeps it to one run per day.
        $time = (string) ($settings['time'] ?? '02:00');
        if ($now->format('H:i') < $time) {
            return false;
        }

        $frequency = (string) ($settings['frequency'] ?? 'daily');
        if ($frequency === 'daily') {
            return true;
        }

        $isoDay = (int) $now->format('N'); // 1=Mon ... 7=Sun
        $days = is_array($settings['weekly_days'] ?? null) ? $settings['weekly_days'] : [];
        foreach ($days as $day) {
            if ((int) $day === $isoDay) {
                return true;
            }
        }

        return false;
    }
}
