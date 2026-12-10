<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\Exceptions\HttpException;

final class AutomaticBackupSettings
{
    public const TIMEZONE = 'Asia/Manila';

    public const TARGET_SYSTEM = 'system_storage';
    public const TARGET_SECONDARY = 'secondary_disk';
    public const TARGET_GOOGLE_DRIVE = 'google_drive';

    /**
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return [
            'enabled' => false,
            'frequency' => 'daily',
            'weekly_days' => [],
            'time' => '02:00',
            'timezone' => self::TIMEZONE,
            'destination_path' => '',
            'system_storage_enabled' => true,
            'secondary_disk_enabled' => null,
            'google_drive_enabled' => false,
            'retention_count' => 14,
            'target_status' => [],
            'last_success_at' => null,
            'last_failure_at' => null,
            'last_failure_message' => null,
            'last_run_key' => null,
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function normalizeAndValidate(array $input): array
    {
        $base = self::defaults();
        $enabled = filter_var($input['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($enabled === null) {
            $enabled = (bool) ($input['enabled'] ?? false);
        }

        $frequency = strtolower(trim((string) ($input['frequency'] ?? $base['frequency'])));
        if (!in_array($frequency, ['daily', 'weekly'], true)) {
            throw new HttpException(422, 'Automatic Backup frequency must be daily or weekly.');
        }

        $time = trim((string) ($input['time'] ?? $base['time']));
        // Browsers may submit HH:MM:SS from <input type="time">.
        if (preg_match('/^([01]\d|2[0-3]):([0-5]\d)(?::[0-5]\d)?$/', $time, $timeMatch) !== 1) {
            throw new HttpException(422, 'Automatic Backup time must be HH:MM in 24-hour format.');
        }
        $time = $timeMatch[1] . ':' . $timeMatch[2];

        $destination = trim((string) ($input['destination_path'] ?? ''));
        $systemStorage = self::bool($input['system_storage_enabled'] ?? $base['system_storage_enabled']);
        $secondaryDisk = self::secondaryDiskEnabled($input);
        $googleDrive = self::bool($input['google_drive_enabled'] ?? false);
        if ($secondaryDisk && $destination === '') {
            throw new HttpException(422, 'Choose the secondary hard disk before turning it on.');
        }
        if ($enabled && !$systemStorage && !$secondaryDisk && !$googleDrive) {
            throw new HttpException(422, 'Turn on at least one backup location before enabling Automatic Backup.');
        }

        $retention = (int) ($input['retention_count'] ?? $base['retention_count']);
        if ($retention < 1 || $retention > 365) {
            throw new HttpException(422, 'Retention must be between 1 and 365 backups.');
        }

        $weeklyDays = [];
        if (isset($input['weekly_days']) && is_array($input['weekly_days'])) {
            foreach ($input['weekly_days'] as $day) {
                $n = (int) $day;
                if ($n < 1 || $n > 7) {
                    throw new HttpException(422, 'Weekly days must be integers from 1 (Monday) to 7 (Sunday).');
                }
                $weeklyDays[] = $n;
            }
            $weeklyDays = array_values(array_unique($weeklyDays));
            sort($weeklyDays);
        }

        if ($frequency === 'weekly' && $weeklyDays === []) {
            throw new HttpException(422, 'Select at least one weekday for a weekly Automatic Backup.');
        }

        return [
            'enabled' => $enabled,
            'frequency' => $frequency,
            'weekly_days' => $frequency === 'weekly' ? $weeklyDays : [],
            'time' => $time,
            'timezone' => self::TIMEZONE,
            'destination_path' => $destination,
            'system_storage_enabled' => $systemStorage,
            'secondary_disk_enabled' => $secondaryDisk,
            'google_drive_enabled' => $googleDrive,
            'retention_count' => $retention,
            'target_status' => is_array($input['target_status'] ?? null) ? $input['target_status'] : [],
            'last_success_at' => $input['last_success_at'] ?? $base['last_success_at'],
            'last_failure_at' => $input['last_failure_at'] ?? $base['last_failure_at'],
            'last_failure_message' => $input['last_failure_message'] ?? $base['last_failure_message'],
            'last_run_key' => $input['last_run_key'] ?? $base['last_run_key'],
        ];
    }

    /**
     * Older saved settings only had destination_path; a saved path meant the disk was in use.
     *
     * @param array<string, mixed> $settings
     */
    public static function secondaryDiskEnabled(array $settings): bool
    {
        $value = $settings['secondary_disk_enabled'] ?? null;
        if ($value === null) {
            return trim((string) ($settings['destination_path'] ?? '')) !== '';
        }
        return self::bool($value);
    }

    private static function bool(mixed $value): bool
    {
        $parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        return $parsed ?? (bool) $value;
    }
}
