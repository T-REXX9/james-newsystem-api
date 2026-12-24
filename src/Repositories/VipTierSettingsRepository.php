<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Database;
use App\Support\AuditTrailWriter;
use PDO;

final class VipTierSettingsRepository
{
    private const PAGE = 'VIP Tier Settings';
    private const ACTION_CONFIG_UPDATE = 'VIP Discount Settings Changed';
    private const DEFAULT_ONE_TIME_DISCOUNT_THRESHOLD = 10000;
    private const DEFAULT_UNLIMITED_DISCOUNT_THRESHOLD = 30000;
    private const DEFAULT_DISCOUNT_PERCENTAGE = 10;

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @return array{
     *   one_time_discount_threshold: int,
     *   unlimited_discount_threshold: int,
     *   discount_percentage: int
     * }
     */
    public function getConfig(int $mainId): array
    {
        return $this->normalizeConfig([
            'one_time_discount_threshold' => $this->readNumberSetting(
                $this->settingKey($mainId, 'one_time_discount_threshold'),
                self::DEFAULT_ONE_TIME_DISCOUNT_THRESHOLD
            ),
            'unlimited_discount_threshold' => $this->readNumberSetting(
                $this->settingKey($mainId, 'unlimited_discount_threshold'),
                self::DEFAULT_UNLIMITED_DISCOUNT_THRESHOLD
            ),
            'discount_percentage' => $this->readNumberSetting(
                $this->settingKey($mainId, 'discount_percentage'),
                self::DEFAULT_DISCOUNT_PERCENTAGE
            ),
        ]);
    }

    /**
     * @param array<string, mixed> $config
     * @return array{
     *   one_time_discount_threshold: int,
     *   unlimited_discount_threshold: int,
     *   discount_percentage: int
     * }
     */
    public function setConfig(int $mainId, int $userId, array $config): array
    {
        $normalized = $this->normalizeConfig($config);

        $previous = $this->getConfig($mainId);

        // The settings table is MyISAM and cannot join a transaction, so the audit
        // entry is saved first: a setting can never change without its record.
        $refno = 'VIP Discount';
        $this->insertAuditTrail($mainId, $userId, self::ACTION_CONFIG_UPDATE, $refno, self::describe($previous), self::describe($normalized));
        try {
            foreach ($normalized as $key => $value) {
                $this->writeNumberSetting($this->settingKey($mainId, $key), $value);
            }
        } catch (\Throwable $e) {
            $this->insertAuditTrail($mainId, $userId, self::ACTION_CONFIG_UPDATE . ' Failed', $refno, self::describe($normalized), self::describe($this->getConfig($mainId)));
            throw $e;
        }

        return $normalized;
    }

    /**
     * @param array<string, mixed> $config
     * @return array{
     *   one_time_discount_threshold: int,
     *   unlimited_discount_threshold: int,
     *   discount_percentage: int
     * }
     */
    private function normalizeConfig(array $config): array
    {
        $oneTime = $this->normalizeMoney($config['one_time_discount_threshold'] ?? self::DEFAULT_ONE_TIME_DISCOUNT_THRESHOLD);
        $unlimited = max($oneTime, $this->normalizeMoney($config['unlimited_discount_threshold'] ?? self::DEFAULT_UNLIMITED_DISCOUNT_THRESHOLD));
        $percentage = min(100, $this->normalizeMoney($config['discount_percentage'] ?? self::DEFAULT_DISCOUNT_PERCENTAGE));

        return [
            'one_time_discount_threshold' => $oneTime,
            'unlimited_discount_threshold' => $unlimited,
            'discount_percentage' => $percentage,
        ];
    }

    private function normalizeMoney(mixed $value): int
    {
        $amount = (int) round((float) $value);
        return max(0, $amount);
    }

    private function settingKey(int $mainId, string $key): string
    {
        return sprintf('vip_tier.main_%d.%s', $mainId, $key);
    }

    private function readNumberSetting(string $type, int $default): int
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT lmax_no
             FROM tblnumber_generator
             WHERE ltransaction_type = :type
             ORDER BY lid DESC
             LIMIT 1'
        );
        $stmt->execute(['type' => $type]);
        $value = $stmt->fetchColumn();
        if ($value === false || $value === null) {
            return $default;
        }

        return (int) $value;
    }

    private function writeNumberSetting(string $type, int $value): void
    {
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO tblnumber_generator (ltransaction_type, lmax_no)
             VALUES (:type, :value)'
        );
        $stmt->execute([
            'type' => $type,
            'value' => $value,
        ]);
    }

    /** @param array<string, int> $config */
    private static function describe(array $config): string
    {
        return sprintf(
            '%d%%, Silver from PHP %s, Gold from PHP %s',
            $config['discount_percentage'],
            number_format($config['one_time_discount_threshold']),
            number_format($config['unlimited_discount_threshold'])
        );
    }

    private function insertAuditTrail(int $mainId, int $userId, string $action, string $refno, string $old, string $new): void
    {
        (new AuditTrailWriter($this->db->pdo()))->writeStrict(
            $mainId, $userId, self::PAGE, $action, $refno, 'VIP discount settings. Reason: no reason given', $old, $new
        );
    }
}
