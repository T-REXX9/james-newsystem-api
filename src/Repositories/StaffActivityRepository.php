<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Database;
use App\Services\StaffActivityLinkResolver;
use PDO;

final class StaffActivityRepository
{
    /**
     * Seconds between the database session time zone and UTC. Call logs store
     * lcall_timestamp in UTC (CallSystemController); every other activity table
     * stores session-local time. Works without MySQL time zone tables.
     */
    private const UTC_OFFSET_SECONDS = 'TIME_TO_SEC(TIMEDIFF(NOW(), UTC_TIMESTAMP()))';

    /** Read routes whose first parameter is a customer session id (tblpatient.lsessionid). */
    private const CUSTOMER_ROUTE_PREFIXES = ['/api/v1/customer-database/{sessionId}', '/api/v1/customers/{sessionId}'];

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Active accounts under a company, sorted by name. Without $includeMasters,
     * Master User accounts (ltype 1) are left out.
     *
     * @return list<array{user_id: string, name: string}>
     */
    public function staff(int $mainId, bool $includeMasters = true): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT lid, lfname, llname FROM tblaccount
             WHERE lmother_id = :main AND COALESCE(lstatus, 0) = 1'
            . ($includeMasters ? '' : ' AND CAST(COALESCE(ltype, 0) AS SIGNED) <> 1')
        );
        $stmt->execute(['main' => $mainId]);
        $items = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $name = trim(trim((string) $row['lfname']) . ' ' . trim((string) $row['llname']));
            $items[] = ['user_id' => (string) $row['lid'], 'name' => $name !== '' ? $name : 'Account ' . $row['lid']];
        }
        usort($items, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        return $items;
    }

    /** Database session time 'Y-m-d H:i:s', the clock every activity row is stored in. */
    public function now(): string
    {
        return (string) $this->db->pdo()->query('SELECT CAST(NOW() AS CHAR)')->fetchColumn();
    }

    /** True when the account is the company owner or one of its staff. */
    public function belongsToCompany(int $userId, int $mainId): bool
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT 1 FROM tblaccount WHERE lid = :uid AND (lid = :main1 OR lmother_id = :main2) LIMIT 1'
        );
        $stmt->execute(['uid' => $userId, 'main1' => $mainId, 'main2' => $mainId]);

        return $stmt->fetchColumn() !== false;
    }

    /** True when the account is a non-master staff member of the company (never the owner). */
    public function isStaffMember(int $userId, int $mainId): bool
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT 1 FROM tblaccount
             WHERE lid = :uid AND lmother_id = :main AND CAST(COALESCE(ltype, 0) AS SIGNED) <> 1 LIMIT 1'
        );
        $stmt->execute(['uid' => $userId, 'main' => $mainId]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * Distinct days with any activity in [from 00:00:00, to 23:59:59], newest first.
     *
     * @return list<string> 'Y-m-d'
     */
    public function activeDates(int $mainId, int $userId, string $from, string $to, int $limit): array
    {
        $off = self::UTC_OFFSET_SECONDS;
        $sql = '
            SELECT DATE(opened_at) AS d FROM tblpage_visit
              WHERE main_id = :m1 AND user_id = :u1 AND opened_at BETWEEN :f1 AND :t1
            UNION
            SELECT DATE(slot_start) FROM tblstaff_active_slot
              WHERE main_id = :m2 AND user_id = :u2 AND slot_start BETWEEN :f2 AND :t2
            UNION
            SELECT DATE(`at`) FROM tblstaff_request_log
              WHERE main_id = :m3 AND user_id = :u3 AND `at` BETWEEN :f3 AND :t3
            UNION
            SELECT DATE(ldatetime) FROM tblaudit_trail
              WHERE lmain_id = :m4 AND luser_id = :u4 AND ldatetime BETWEEN :f4 AND :t4
            UNION
            SELECT DATE(DATE_ADD(lcall_timestamp, INTERVAL ' . $off . ' SECOND)) FROM tblcall_logs_v2
              WHERE lagent_id = :u5
                AND lcall_timestamp BETWEEN DATE_SUB(:f5, INTERVAL ' . $off . ' SECOND) AND DATE_SUB(:t5, INTERVAL ' . $off . ' SECOND)
            ORDER BY d DESC
            LIMIT ' . (int) $limit;
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($this->bind($mainId, $userId, $from . ' 00:00:00', $to . ' 23:59:59'));

        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Events for builder input, between whole days $from and $to inclusive.
     * Customer record views carry `ref_label` (the customer name) when found.
     *
     * @return list<array<string, string>>
     */
    public function events(int $mainId, int $userId, string $from, string $to): array
    {
        $c = 'COLLATE utf8mb4_unicode_ci';
        $off = self::UTC_OFFSET_SECONDS;
        $sql = "
            SELECT CAST(opened_at AS CHAR) $c AS at,
                   IF(kind = 'print', 'print', 'page') $c AS kind,
                   CAST(page_label AS CHAR) $c AS page, '' $c AS action, '' $c AS refno, '' $c AS detail, '' $c AS route,
                   '' $c AS target_route, '' $c AS target_refs
              FROM tblpage_visit
              WHERE main_id = :m1 AND user_id = :u1 AND opened_at BETWEEN :f1 AND :t1
            UNION ALL
            SELECT CAST(slot_start AS CHAR) $c, 'slot' $c, CAST(module_id AS CHAR) $c, '' $c, '' $c, '' $c, '' $c, '' $c, '' $c
              FROM tblstaff_active_slot
              WHERE main_id = :m2 AND user_id = :u2 AND slot_start BETWEEN :f2 AND :t2
            UNION ALL
            SELECT CAST(`at` AS CHAR) $c, 'view' $c, CAST(page AS CHAR) $c, '' $c,
                   CAST(COALESCE(record_ref, '') AS CHAR) $c, CAST(COALESCE(query_summary, '') AS CHAR) $c,
                   CAST(COALESCE(route, '') AS CHAR) $c, CAST(COALESCE(route, '') AS CHAR) $c, '' $c
              FROM tblstaff_request_log
              WHERE main_id = :m3 AND user_id = :u3 AND `at` BETWEEN :f3 AND :t3
            UNION ALL
            SELECT CAST(ldatetime AS CHAR) $c, 'action' $c,
                   CONVERT(COALESCE(lpage, '') USING utf8mb4) $c, CONVERT(COALESCE(laction, '') USING utf8mb4) $c,
                   CONVERT(COALESCE(lrefno, '') USING utf8mb4) $c, CONVERT(COALESCE(lreason, '') USING utf8mb4) $c, '' $c,
                   COALESCE(target.route, '') $c, COALESCE(target.refs, '') $c
              FROM tblaudit_trail
              LEFT JOIN tblaudit_target target ON target.audit_id = tblaudit_trail.lid
              WHERE lmain_id = :m4 AND luser_id = :u4 AND ldatetime BETWEEN :f4 AND :t4
            UNION ALL
            SELECT CAST(DATE_ADD(lcall_timestamp, INTERVAL $off SECOND) AS CHAR) $c, 'call' $c, '' $c, CAST(ldirection AS CHAR) $c,
                   CAST(lphone_number AS CHAR) $c, CAST(lduration_seconds AS CHAR) $c, '' $c,
                   '' $c, CAST(JSON_OBJECT('customer', COALESCE(lcustomer_id, '')) AS CHAR) $c
              FROM tblcall_logs_v2
              WHERE lagent_id = :u5
                AND lcall_timestamp BETWEEN DATE_SUB(:f5, INTERVAL $off SECOND) AND DATE_SUB(:t5, INTERVAL $off SECOND)
            ORDER BY at";
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($this->bind($mainId, $userId, $from . ' 00:00:00', $to . ' 23:59:59'));

        $events = $this->resolveDocumentIds($mainId, $this->labelCustomerViews($mainId, $stmt->fetchAll(PDO::FETCH_ASSOC)));

        // Where each entry leads: exact record, tab and item (Call Report message, payment line…).
        return (new StaffActivityLinkResolver($this->db->pdo()))->resolve($mainId, $userId, $events);
    }

    /**
     * Adds `ref_label` (customer name) and `ref_type` 'customer' to views of
     * customer routes and to saved actions whose refno is a customer ID, with
     * one lookup scoped to the company. Drops the internal `route` column.
     *
     * @param list<array<string, string>> $events
     * @return list<array<string, string>>
     */
    private function labelCustomerViews(int $mainId, array $events): array
    {
        $refs = [];
        foreach ($events as $i => $event) {
            $route = (string) ($event['route'] ?? '');
            unset($events[$i]['route']);
            $ref = trim((string) ($event['refno'] ?? ''));
            $kind = (string) ($event['kind'] ?? '');
            // Saved actions keep the record ID as refno; long numeric IDs may be customers.
            if ($ref !== '' && (($kind === 'view' && self::isCustomerRoute($route))
                || ($kind === 'action' && preg_match('/^\d{10,}$/', $ref) === 1))) {
                $refs[strtolower($ref)][] = $i;
            }
        }
        if ($refs === []) {
            return $events;
        }

        // Keys are lowercased: lsessionid compares case-insensitively.
        $ids = array_keys($refs);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->db->pdo()->prepare(
            "SELECT lsessionid, TRIM(COALESCE(lcompany, '')) AS name FROM tblpatient
             WHERE lmain_id = ? AND lsessionid IN ($placeholders)"
        );
        $stmt->execute(array_merge([$mainId], array_map('strval', $ids)));
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $name = (string) $row['name'];
            foreach ($name === '' ? [] : ($refs[strtolower((string) $row['lsessionid'])] ?? []) as $i) {
                $events[$i]['ref_label'] = $name;
                $events[$i]['ref_type'] = 'customer';
            }
        }

        return $events;
    }

    /**
     * Pages that open a record by its internal ID, while saved actions often
     * keep only the document number: page label => [table, number column].
     */
    private const DOCUMENT_ID_LOOKUPS = [
        'sales inquiry' => ['tblinquiry', 'linqno'],
        'sales order' => ['tbltransaction', 'lsaleno'],
    ];

    /**
     * Adds `record_id` (the record's lrefno) to saved actions on those pages
     * whose refno is a document number, with one lookup per page.
     *
     * @param list<array<string, string>> $events
     * @return list<array<string, string>>
     */
    private function resolveDocumentIds(int $mainId, array $events): array
    {
        $wanted = [];
        foreach ($events as $i => $event) {
            $page = strtolower(trim((string) ($event['page'] ?? '')));
            $ref = trim((string) ($event['refno'] ?? ''));
            if (($event['kind'] ?? '') === 'action' && isset(self::DOCUMENT_ID_LOOKUPS[$page])
                && $ref !== '' && preg_match('/^\d{10,}$/', $ref) !== 1) {
                $wanted[$page][strtolower($ref)][] = $i;
            }
        }
        foreach ($wanted as $page => $refs) {
            [$table, $column] = self::DOCUMENT_ID_LOOKUPS[$page];
            $numbers = array_keys($refs);
            $placeholders = implode(',', array_fill(0, count($numbers), '?'));
            $stmt = $this->db->pdo()->prepare(
                "SELECT $column AS number, lrefno FROM $table WHERE lmain_id = ? AND $column IN ($placeholders)"
            );
            $stmt->execute(array_merge([$mainId], array_map('strval', $numbers)));
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $id = trim((string) $row['lrefno']);
                foreach ($id === '' ? [] : ($refs[strtolower((string) $row['number'])] ?? []) as $i) {
                    $events[$i]['record_id'] = $id;
                }
            }
        }

        return $events;
    }

    private static function isCustomerRoute(string $route): bool
    {
        foreach (self::CUSTOMER_ROUTE_PREFIXES as $prefix) {
            if ($route === $prefix || str_starts_with($route, $prefix . '/')) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, int|string> */
    private function bind(int $mainId, int $userId, string $from, string $to): array
    {
        $params = [];
        for ($i = 1; $i <= 5; $i++) {
            if ($i <= 4) {
                $params["m$i"] = $mainId;
            }
            $params["u$i"] = $userId;
            $params["f$i"] = $from;
            $params["t$i"] = $to;
        }

        return $params;
    }
}
