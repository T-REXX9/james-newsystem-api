<?php

declare(strict_types=1);

namespace App\Support;

use App\Database;
use PDO;
use RuntimeException;

/**
 * Case 189: the incident report a sales return (credit memo) is processed for.
 * Read separately (not joined) so the legacy latin1 tblcredit_memo never mixes
 * collations with the utf8mb4 incident tables (prod runs MySQL 8.0).
 */
final class SalesReturnIncidentLinkStore
{
    private const MIGRATION_FILE = __DIR__ . '/../../migrations/092_sales_return_incident_links.sql';

    private static bool $tableReady = false;

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Incident reports of a customer that can still be used for a sales return:
     * not rejected and not linked to another sales return.
     *
     * @return array<int, array<string, mixed>>
     */
    public function pendingForCustomer(int $mainId, string $customerId, string $currentRefno = ''): array
    {
        $customerId = trim($customerId);
        if ($mainId <= 0 || $customerId === '') {
            return [];
        }

        return $this->pending($mainId, $customerId, $currentRefno, 100);
    }

    /**
     * Case 189 (owner follow-up): every customer's incident reports that are
     * still waiting for a sales return, so staff can pick one up front.
     *
     * @return array<int, array<string, mixed>>
     */
    public function pendingForAllCustomers(int $mainId, int $limit = 300): array
    {
        if ($mainId <= 0) {
            return [];
        }

        return $this->pending($mainId, null, '', max(1, min(500, $limit)));
    }

    /** @return array<int, array<string, mixed>> */
    private function pending(int $mainId, ?string $customerId, string $currentRefno, int $limit): array
    {
        $this->ensureTable();
        $customerSql = $customerId !== null ? 'AND ir.contact_id = :contact_id' : '';
        $stmt = $this->db->pdo()->prepare(<<<SQL
SELECT
    ir.id,
    COALESCE(ir.ir_number, '') AS ir_number,
    ir.contact_id,
    ir.report_date,
    ir.issue_type,
    ir.description,
    ir.approval_status,
    ir.related_transactions,
    COALESCE(ir.reported_by, '') AS reported_by,
    COALESCE(ira.disposition, '') AS return_disposition,
    COALESCE(ira.status, '') AS return_action_status,
    COALESCE(iri.part_no, '') AS part_no,
    COALESCE(iri.item_code, '') AS item_code,
    COALESCE(iri.description, '') AS item_description
FROM incident_reports ir
LEFT JOIN incident_report_items iri
  ON iri.main_id = ir.main_id AND iri.incident_report_id = ir.id
LEFT JOIN incident_return_actions ira
  ON ira.main_id = ir.main_id AND ira.incident_report_id = ir.id
LEFT JOIN sales_return_incident_links link
  ON link.main_id = ir.main_id AND link.incident_report_id = ir.id
WHERE ir.main_id = :main_id
  {$customerSql}
  AND ir.approval_status <> 'rejected'
  AND (ira.status IS NULL OR ira.status <> 'cancelled')
  AND (link.lid IS NULL OR link.credit_memo_refno = :current_refno)
ORDER BY ir.report_date DESC, ir.created_at DESC
LIMIT {$limit}
SQL);
        $params = ['main_id' => $mainId, 'current_refno' => $currentRefno];
        if ($customerId !== null) {
            $params['contact_id'] = $customerId;
        }
        $stmt->execute($params);

        $rows = [];
        $seen = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id = (string) $row['id'];
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $transactionNumbers = [];
            $orders = [];
            $decoded = json_decode((string) ($row['related_transactions'] ?? ''), true);
            if (is_array($decoded)) {
                foreach ($decoded as $transaction) {
                    if (!is_array($transaction)) {
                        continue;
                    }
                    foreach (['transaction_number', 'transaction_id'] as $key) {
                        $value = trim((string) ($transaction[$key] ?? ''));
                        if ($value !== '') {
                            $transactionNumbers[] = $value;
                        }
                    }
                    $orderNumber = trim((string) ($transaction['transaction_number'] ?? $transaction['transaction_id'] ?? ''));
                    if ($orderNumber !== '') {
                        $orders[] = [
                            'number' => $orderNumber,
                            'date' => substr(trim((string) ($transaction['transaction_date'] ?? '')), 0, 10),
                        ];
                    }
                }
            }
            $rows[] = [
                'id' => $id,
                'contact_id' => (string) ($row['contact_id'] ?? ''),
                'customer_name' => '',
                'reported_by' => (string) $row['reported_by'],
                'return_disposition' => (string) $row['return_disposition'],
                'ir_number' => (string) $row['ir_number'],
                'report_date' => (string) ($row['report_date'] ?? ''),
                'issue_type' => (string) ($row['issue_type'] ?? ''),
                'description' => (string) ($row['description'] ?? ''),
                'approval_status' => (string) ($row['approval_status'] ?? 'pending'),
                'part_no' => (string) $row['part_no'],
                'item_code' => (string) $row['item_code'],
                'item_description' => (string) $row['item_description'],
                'transaction_numbers' => array_values(array_unique($transactionNumbers)),
                'orders' => $orders,
            ];
        }

        return $this->attachCustomerNames($mainId, $rows);
    }

    /**
     * Company names come from the legacy latin1 tblpatient, read separately so
     * no utf8mb4/latin1 collation mix happens in one query (prod MySQL 8.0).
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function attachCustomerNames(int $mainId, array $rows): array
    {
        $ids = array_values(array_unique(array_filter(array_map(
            static fn (array $row): string => (string) $row['contact_id'],
            $rows
        ))));
        if ($ids === []) {
            return $rows;
        }
        $names = [];
        try {
            foreach (array_chunk($ids, 500) as $chunk) {
                $placeholders = implode(', ', array_fill(0, count($chunk), '?'));
                $stmt = $this->db->pdo()->prepare(
                    "SELECT lsessionid, lcompany FROM tblpatient
                     WHERE lmain_id = ? AND lsessionid IN ({$placeholders})"
                );
                $stmt->execute([$mainId, ...$chunk]);
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $patient) {
                    $names[(string) $patient['lsessionid']] = trim((string) ($patient['lcompany'] ?? ''));
                }
            }
        } catch (\Throwable $e) {
            return $rows;
        }
        foreach ($rows as &$row) {
            $row['customer_name'] = $names[$row['contact_id']] ?? '';
        }
        unset($row);

        return $rows;
    }

    /** @return array{incident_report_id:string, ir_number:string, approval_status:string, disposition:string, decision_note:string}|null */
    public function findForRefno(int $mainId, string $refno): ?array
    {
        if ($mainId <= 0 || trim($refno) === '') {
            return null;
        }
        try {
            $this->ensureTable();
            $stmt = $this->db->pdo()->prepare(<<<'SQL'
SELECT link.incident_report_id, COALESCE(ir.ir_number, '') AS ir_number,
       COALESCE(ir.approval_status, '') AS approval_status, COALESCE(ira.disposition, '') AS disposition,
       COALESCE(ir.decision_note, '') AS decision_note
FROM sales_return_incident_links link
LEFT JOIN incident_reports ir
  ON ir.main_id = link.main_id AND ir.id = link.incident_report_id
LEFT JOIN incident_return_actions ira
  ON ira.main_id = link.main_id AND ira.incident_report_id = link.incident_report_id
WHERE link.main_id = :main_id AND link.credit_memo_refno = :refno
LIMIT 1
SQL);
            $stmt->execute(['main_id' => $mainId, 'refno' => $refno]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            return null;
        }

        return $row === false ? null : [
            'incident_report_id' => (string) $row['incident_report_id'],
            'ir_number' => (string) $row['ir_number'],
            'approval_status' => (string) $row['approval_status'],
            'disposition' => (string) $row['disposition'],
            'decision_note' => (string) $row['decision_note'],
        ];
    }

    /**
     * Link (or re-link) a sales return to an incident report of its customer.
     * Call inside the caller's transaction when there is one.
     */
    public function link(PDO $pdo, int $mainId, string $refno, string $customerId, string $incidentReportId, int $userId): void
    {
        $incidentReportId = trim($incidentReportId);
        $this->assertCanLink($pdo, $mainId, $refno, $customerId, $incidentReportId);

        $stmt = $pdo->prepare(
            'INSERT INTO sales_return_incident_links (main_id, credit_memo_refno, incident_report_id, linked_by)
             VALUES (:main_id, :refno, :incident_report_id, :user_id)
             ON DUPLICATE KEY UPDATE incident_report_id = VALUES(incident_report_id), linked_by = VALUES(linked_by)'
        );
        $stmt->execute([
            'main_id' => $mainId,
            'refno' => $refno,
            'incident_report_id' => $incidentReportId,
            'user_id' => $userId,
        ]);
    }

    /**
     * Validate before any side effect that cannot roll back (the MyISAM credit
     * memo number generator), so a rejected request never skips a CM number.
     */
    public function assertCanLink(PDO $pdo, int $mainId, string $refno, string $customerId, string $incidentReportId): void
    {
        if (trim($incidentReportId) === '') {
            throw new RuntimeException('Select the incident report # for this sales return.');
        }
        $this->ensureTable();
        $this->assertUsable($pdo, $mainId, $refno, $customerId, trim($incidentReportId));
    }

    public function unlink(PDO $pdo, int $mainId, string $refno): void
    {
        $this->ensureTable();
        $stmt = $pdo->prepare('DELETE FROM sales_return_incident_links WHERE main_id = :main_id AND credit_memo_refno = :refno');
        $stmt->execute(['main_id' => $mainId, 'refno' => $refno]);
    }

    /** Posting requires a linked incident report that belongs to the sales return's customer. */
    public function assertLinkedForPosting(PDO $pdo, int $mainId, string $refno, string $customerId): void
    {
        $link = $this->findForRefno($mainId, $refno);
        if ($link === null) {
            throw new RuntimeException('Select the incident report # for this sales return before posting. All issues must be reported in an incident report first.');
        }
        $this->assertUsable($pdo, $mainId, $refno, $customerId, $link['incident_report_id']);
        // Case 189: the Master User approves the return on the incident report first.
        if ($link['approval_status'] !== 'approved') {
            $label = $link['ir_number'] !== '' ? 'Incident report ' . $link['ir_number'] : 'The incident report';
            throw new RuntimeException($label . ' must be approved before this sales return can be posted.');
        }
    }

    private function assertUsable(PDO $pdo, int $mainId, string $refno, string $customerId, string $incidentReportId): void
    {
        $stmt = $pdo->prepare(
            'SELECT contact_id, approval_status, COALESCE(ir_number, \'\') AS ir_number
             FROM incident_reports WHERE main_id = :main_id AND id = :id LIMIT 1'
        );
        $stmt->execute(['main_id' => $mainId, 'id' => $incidentReportId]);
        $report = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($report === false) {
            throw new RuntimeException('The selected incident report was not found.');
        }
        $label = $report['ir_number'] !== '' ? 'Incident report ' . $report['ir_number'] : 'The selected incident report';
        if (trim($customerId) === '' || (string) $report['contact_id'] !== trim($customerId)) {
            throw new RuntimeException($label . ' belongs to a different customer.');
        }
        if ((string) $report['approval_status'] === 'rejected') {
            throw new RuntimeException($label . ' was rejected and cannot be used for a sales return.');
        }

        $used = $pdo->prepare(
            'SELECT credit_memo_refno FROM sales_return_incident_links
             WHERE main_id = :main_id AND incident_report_id = :id AND credit_memo_refno <> :refno LIMIT 1'
        );
        $used->execute(['main_id' => $mainId, 'id' => $incidentReportId, 'refno' => $refno]);
        if ($used->fetchColumn() !== false) {
            throw new RuntimeException($label . ' is already used by another sales return.');
        }
    }

    /** Creates the table if missing. Call before a transaction: CREATE TABLE commits implicitly. */
    public function ensureTable(): void
    {
        if (self::$tableReady) {
            return;
        }
        $pdo = $this->db->pdo();
        $stmt = $pdo->query(
            "SELECT COUNT(*) FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sales_return_incident_links'"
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
