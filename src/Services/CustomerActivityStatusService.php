<?php

declare(strict_types=1);

namespace App\Services;

use App\Database;
use App\Repositories\CustomerDatabaseRepository;
use DateTimeImmutable;

/**
 * Keeps tblpatient.lstatus Active (1) / Inactive (0) in step with purchases,
 * so nobody has to flip it by hand (owner request, 2026-12-11).
 *
 * - Active: last Invoice / Order Slip (ledger debit) within the last 3 months.
 * - Inactive: no purchase for 3 months or more. A customer who never bought
 *   gets the same 3-month grace counted from when the record was created.
 * - Prospects without sales (case 182 rule), Prospective (3) and
 *   Blacklisted (4) records are never touched.
 *
 * "Purchase" matches the Inactive/Active Customers report
 * (InactiveActiveCustomersReportRepository).
 */
final class CustomerActivityStatusService
{
    public const INACTIVE_AFTER_MONTHS = 3;

    public function __construct(private readonly Database $db)
    {
    }

    /** First day a purchase still counts as recent: today minus 3 months. */
    public static function cutoffDate(?DateTimeImmutable $today = null): string
    {
        $today ??= new DateTimeImmutable('today');
        return $today->modify('-' . self::INACTIVE_AFTER_MONTHS . ' months')->format('Y-m-d');
    }

    /**
     * @return array{activated: int, deactivated: int, cutoff_date: string}
     */
    public function sync(?DateTimeImmutable $today = null): array
    {
        $today ??= new DateTimeImmutable('today');
        $cutoff = self::cutoffDate($today);
        $tomorrow = $today->modify('+1 day')->format('Y-m-d');
        $customerOnly = CustomerDatabaseRepository::isCustomerSql('p');

        // Recent buyer, or never-bought record still inside its grace period.
        // PDO native prepares reject repeated names, so each use gets a suffix.
        $shouldBeActive = static fn (string $suffix): string =>
            "(lp.last_purchase >= :cutoff_purchase_{$suffix}"
            . " OR (lp.last_purchase IS NULL AND p.ldatetime >= :cutoff_created_{$suffix}))";
        $setActive = $shouldBeActive('set');
        $whereActive = $shouldBeActive('where');

        $sql = <<<SQL
UPDATE tblpatient p
LEFT JOIN (
    SELECT l.lmainid, l.lcustomerid, MAX(l.ldatetime) AS last_purchase
    FROM tblledger l
    WHERE l.ldatetime < :tomorrow
      AND LOWER(TRIM(COALESCE(l.ltype, ''))) = 'debit'
      AND LOWER(TRIM(COALESCE(l.lref_name, ''))) IN ('invoice', 'order slip', 'order_slip')
    GROUP BY l.lmainid, l.lcustomerid
) lp
    ON lp.lmainid = p.lmain_id
   AND lp.lcustomerid = p.lsessionid
SET p.lstatus = CASE WHEN {$setActive} THEN 1 ELSE 0 END
WHERE COALESCE(p.ldeleted, 0) = 0
  AND TRIM(COALESCE(p.lsessionid, '')) <> ''
  AND COALESCE(p.lstatus, 1) = :from_status
  AND {$customerOnly}
  AND (CASE WHEN {$whereActive} THEN 1 ELSE 0 END) <> :from_status_check
SQL;

        // One pass per starting status keeps the changed-row counts separate.
        $run = function (int $from) use ($sql, $cutoff, $tomorrow): int {
            $stmt = $this->db->pdo()->prepare($sql);
            $stmt->execute([
                'tomorrow' => $tomorrow,
                'cutoff_purchase_set' => $cutoff,
                'cutoff_created_set' => $cutoff,
                'cutoff_purchase_where' => $cutoff,
                'cutoff_created_where' => $cutoff,
                'from_status' => $from,
                'from_status_check' => $from,
            ]);
            return $stmt->rowCount();
        };

        return [
            'activated' => $run(0),
            'deactivated' => $run(1),
            'cutoff_date' => $cutoff,
        ];
    }
}
