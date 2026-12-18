<?php

declare(strict_types=1);

namespace App\Support;

use App\Database;
use PDO;

/**
 * Case 192: which incident reports each user has not read yet.
 *
 * A report is unread for a user until they open that customer's Incident
 * Reports tab (or "Mark all read"). Reports a user filed themselves never
 * count as unread for them. Callers must limit contact ids to the customers
 * the viewer is allowed to see.
 */
final class IncidentReportReadStateStore
{
    private const MIGRATION_FILE = __DIR__ . '/../../migrations/093_incident_report_read_states.sql';

    /** Case 192 (owner, 2026-12-17): pending reports count from December 2026 onwards only. */
    private const PENDING_SINCE = '2026-12-01';

    /** Filed-at windows, Monday-start week, all relative to the DB server date. */
    private const PERIOD_CONDITIONS = [
        'today' => 'ir.created_at >= CURDATE()',
        'week' => 'ir.created_at >= CURDATE() - INTERVAL WEEKDAY(CURDATE()) DAY',
        'month' => "ir.created_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01')",
        'all' => '1 = 1',
    ];

    private static bool $tableReady = false;

    public function __construct(private readonly Database $db)
    {
    }

    public static function normalizePeriod(string $period): string
    {
        $period = strtolower(trim($period));
        return array_key_exists($period, self::PERIOD_CONDITIONS) ? $period : 'all';
    }

    /**
     * Unread incident reports per customer for this viewer.
     *
     * @return array<string, array{total: int, today: int, week: int, month: int, latest_at: string}>
     */
    public function unreadByContact(int $mainId, int $viewerUserId): array
    {
        $this->ensureTable();
        $stmt = $this->db->pdo()->prepare(
            'SELECT
                ir.contact_id,
                COUNT(*) AS total,
                SUM(' . self::PERIOD_CONDITIONS['today'] . ') AS today,
                SUM(' . self::PERIOD_CONDITIONS['week'] . ') AS week,
                SUM(' . self::PERIOD_CONDITIONS['month'] . ') AS month,
                MAX(ir.created_at) AS latest_at
             FROM incident_reports ir
             LEFT JOIN incident_report_read_states rs
               ON rs.incident_report_id = ir.id AND rs.user_id = :viewer_read
             WHERE ir.main_id = :main_id
               AND rs.incident_report_id IS NULL
               AND COALESCE(ir.created_by_user_id, 0) <> :viewer_author
             GROUP BY ir.contact_id'
        );
        $stmt->execute([
            'viewer_read' => $viewerUserId,
            'main_id' => $mainId,
            'viewer_author' => $viewerUserId,
        ]);

        return $this->countsByContact($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<string, array{total: int, today: int, week: int, month: int, latest_at: string}>
     */
    private function countsByContact(array $rows): array
    {
        $result = [];
        foreach ($rows as $row) {
            $contactId = trim((string) ($row['contact_id'] ?? ''));
            if ($contactId === '') {
                continue;
            }
            $result[$contactId] = [
                'total' => (int) ($row['total'] ?? 0),
                'today' => (int) ($row['today'] ?? 0),
                'week' => (int) ($row['week'] ?? 0),
                'month' => (int) ($row['month'] ?? 0),
                'latest_at' => (string) ($row['latest_at'] ?? ''),
            ];
        }

        return $result;
    }

    /**
     * Case 190/192 follow-up: "Pending Incident Reports" per customer. A report
     * stays here until it is approved or rejected, no matter who opened it.
     * Reports filed before PENDING_SINCE are left out.
     *
     * @return array<string, array{total: int, today: int, week: int, month: int, latest_at: string}>
     */
    public function pendingByContact(int $mainId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT
                ir.contact_id,
                COUNT(*) AS total,
                SUM(' . self::PERIOD_CONDITIONS['today'] . ') AS today,
                SUM(' . self::PERIOD_CONDITIONS['week'] . ') AS week,
                SUM(' . self::PERIOD_CONDITIONS['month'] . ") AS month,
                MAX(ir.created_at) AS latest_at
             FROM incident_reports ir
             WHERE ir.main_id = :main_id
               AND LOWER(COALESCE(NULLIF(ir.approval_status, ''), 'pending')) = 'pending'
               AND ir.created_at >= :since_created
               AND (ir.report_date IS NULL OR ir.report_date >= :since_report)
             GROUP BY ir.contact_id"
        );
        $stmt->execute([
            'main_id' => $mainId,
            'since_created' => self::PENDING_SINCE . ' 00:00:00',
            'since_report' => self::PENDING_SINCE,
        ]);

        return $this->countsByContact($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }

    /**
     * Mark the viewer's unread reports of these customers as read, optionally
     * only those filed in the given period. Returns the number of reports marked.
     *
     * @param list<string> $contactIds
     */
    public function markContactsRead(int $mainId, array $contactIds, int $viewerUserId, string $period = 'all'): int
    {
        $ids = array_values(array_unique(array_filter(array_map(
            static fn ($contactId): string => trim((string) $contactId),
            $contactIds
        ))));
        if ($ids === []) {
            return 0;
        }
        $this->ensureTable();
        $periodCondition = self::PERIOD_CONDITIONS[self::normalizePeriod($period)];

        $pdo = $this->db->pdo();
        $marked = 0;
        $pdo->beginTransaction();
        try {
            foreach (array_chunk($ids, 500) as $chunk) {
                $placeholders = implode(',', array_fill(0, count($chunk), '?'));
                $stmt = $pdo->prepare(
                    "INSERT IGNORE INTO incident_report_read_states (incident_report_id, user_id, main_id, read_at)
                     SELECT ir.id, ?, ir.main_id, NOW()
                     FROM incident_reports ir
                     WHERE ir.main_id = ?
                       AND ir.contact_id IN ($placeholders)
                       AND $periodCondition"
                );
                $stmt->execute(array_merge([$viewerUserId, $mainId], $chunk));
                $marked += $stmt->rowCount();
            }
            $pdo->commit();
        } catch (\Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }

        return $marked;
    }

    public function ensureTable(): void
    {
        if (self::$tableReady) {
            return;
        }
        $pdo = $this->db->pdo();
        $stmt = $pdo->query(
            "SELECT COUNT(*) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'incident_report_read_states'"
        );
        if ((int) ($stmt !== false ? $stmt->fetchColumn() : 0) === 0) {
            $sql = is_readable(self::MIGRATION_FILE) ? (string) file_get_contents(self::MIGRATION_FILE) : '';
            $sql = (string) preg_replace('/^\s*--.*$/m', '', $sql);
            foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
                try {
                    $pdo->exec($statement);
                } catch (\Throwable $e) {
                    // Another request may have created it first.
                }
            }
        }
        self::$tableReady = true;
    }
}
