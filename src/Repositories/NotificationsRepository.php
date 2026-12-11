<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Database;
use PDO;

final class NotificationsRepository
{
    private const DEFAULT_MAX_AGE_DAYS = 10;
    private const INVENTORY_SCAN_REFERENCE_BATCH_SIZE = 500;
    private const LEGACY_METADATA_MAX_BYTES = 225;
    // Mirrors normalizeNotification(): metadata "e" (default 'system') and metadata "c" over ltype.
    // tblnotifications is latin1, so convert before mixing with JSON (utf8mb4) results on MySQL 8.0.
    private const JOB_TYPE_SQL = "COALESCE(NULLIF(CASE WHEN JSON_VALID(linv_session) THEN JSON_UNQUOTE(JSON_EXTRACT(linv_session, '$.e')) END, ''), 'system')";
    private const CATEGORY_SQL = "(CASE WHEN LOWER(COALESCE(NULLIF(CASE WHEN JSON_VALID(linv_session) THEN JSON_UNQUOTE(JSON_EXTRACT(linv_session, '$.c')) END, ''), NULLIF(CONVERT(ltype USING utf8mb4), ''), 'notification')) = 'alert' THEN 'alert' ELSE 'notification' END)";
    private const LEGACY_METADATA_VALUE_LIMITS = [
        'e' => 24,
        'i' => 64,
        'a' => 32,
        's' => 16,
        'u' => 64,
        't' => 16,
        'c' => 16,
        'ai' => 16,
        'ar' => 24,
        'at' => 24,
        'ci' => 128,
        'ct' => 32,
        'tr' => 64,
    ];

    public function __construct(private readonly Database $db)
    {
    }

    public function listByUser(
        string $userId,
        int $limit = 50,
        ?int $maxAgeDays = self::DEFAULT_MAX_AGE_DAYS,
        array $jobTypes = [],
        ?string $category = null,
        array $search = []
    ): array
    {
        // A chosen date or typed text searches past the bell's usual window.
        $cutoff = self::searchesAllHistory($search) ? null : $this->resolveCutoffDate($maxAgeDays);
        $filterParams = [];
        $sql = 'SELECT *
                FROM tblnotifications
                WHERE luserid = :user_id
                  AND (lstatus IS NULL OR lstatus != -1)';

        if ($cutoff !== null) {
            $sql .= ' AND (ldatetime IS NULL OR ldatetime >= :cutoff)';
        }

        $sql .= $this->buildJobTypeFilterSql($jobTypes, $category, $filterParams);
        $sql .= $this->buildSearchFilterSql($search, $filterParams);

        $sql .= '
             ORDER BY
               CASE WHEN COALESCE(lstatus, 0) = 1 THEN 0 ELSE 1 END ASC,
               ldatetime DESC,
               lid DESC
             LIMIT :limit';

        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_STR);
        if ($cutoff !== null) {
            $stmt->bindValue(':cutoff', $cutoff, PDO::PARAM_STR);
        }
        foreach ($filterParams as $name => $value) {
            $stmt->bindValue($name, $value, PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', max(1, min(500, $limit)), PDO::PARAM_INT);
        $stmt->execute();

        return array_map(fn (array $row): array => $this->normalizeNotification($row), $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Per job type (entity type) totals for the notification bell, so users can
     * jump straight to e.g. Sales Inquiry or Daily Collection Entry (case 70).
     *
     * @return list<array{category: string, job_type: string, total: int, unread: int, latest_at: string}>
     */
    public function jobTypeSummary(string $userId, ?int $maxAgeDays = self::DEFAULT_MAX_AGE_DAYS): array
    {
        $cutoff = $this->resolveCutoffDate($maxAgeDays);
        $sql = 'SELECT
                    ' . self::CATEGORY_SQL . ' AS category,
                    ' . self::JOB_TYPE_SQL . ' AS job_type,
                    COUNT(*) AS total,
                    SUM(CASE WHEN lstatus = 1 THEN 1 ELSE 0 END) AS unread,
                    MAX(ldatetime) AS latest_at
                FROM tblnotifications
                WHERE luserid = :user_id
                  AND (lstatus IS NULL OR lstatus != -1)';

        if ($cutoff !== null) {
            $sql .= ' AND (ldatetime IS NULL OR ldatetime >= :cutoff)';
        }

        $sql .= ' GROUP BY category, job_type';

        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_STR);
        if ($cutoff !== null) {
            $stmt->bindValue(':cutoff', $cutoff, PDO::PARAM_STR);
        }
        $stmt->execute();

        $rows = array_map(fn (array $row): array => [
            'category' => (string) ($row['category'] ?? 'notification'),
            'job_type' => (string) ($row['job_type'] ?? 'system'),
            'total' => (int) ($row['total'] ?? 0),
            'unread' => (int) ($row['unread'] ?? 0),
            'latest_at' => $this->normalizeTimestamp($row['latest_at'] ?? null),
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));

        usort($rows, static fn (array $a, array $b): int => [$b['unread'], $b['latest_at']] <=> [$a['unread'], $a['latest_at']]);

        return $rows;
    }

    /**
     * SQL filter on job type (metadata "e") and bell tab (Notifications/Alerts).
     * Stored entity types are cut to the legacy column limit, so compare the same prefix.
     */
    private function buildJobTypeFilterSql(array $jobTypes, ?string $category, array &$params): string
    {
        $sql = '';
        $category = strtolower(trim((string) $category));
        if ($category === 'alert' || $category === 'notification') {
            $sql .= ' AND ' . self::CATEGORY_SQL . ' = :filter_category';
            $params[':filter_category'] = $category;
        }

        $placeholders = [];
        foreach (array_values(array_unique(array_filter(array_map(
            static fn (mixed $type): string => substr(trim((string) $type), 0, self::LEGACY_METADATA_VALUE_LIMITS['e']),
            $jobTypes
        ), static fn (string $type): bool => $type !== ''))) as $index => $type) {
            $name = ':filter_job_type_' . $index;
            $placeholders[] = $name;
            $params[$name] = $type;
        }

        if ($placeholders !== []) {
            $sql .= ' AND ' . self::JOB_TYPE_SQL . ' IN (' . implode(', ', $placeholders) . ')';
        }

        return $sql;
    }

    /**
     * Unread notifications matching a saved filter (favourite chips in the bell).
     *
     * @param array{job_types?: list<string>, category?: ?string, search?: array<string, mixed>} $filter
     */
    public function countUnreadMatching(string $userId, array $filter, ?int $maxAgeDays = self::DEFAULT_MAX_AGE_DAYS): int
    {
        $search = (array) ($filter['search'] ?? []);
        $cutoff = self::searchesAllHistory($search) ? null : $this->resolveCutoffDate($maxAgeDays);
        $params = [':user_id' => $userId];
        $sql = 'SELECT COUNT(*) FROM tblnotifications WHERE luserid = :user_id AND lstatus = 1';
        if ($cutoff !== null) {
            $sql .= ' AND (ldatetime IS NULL OR ldatetime >= :cutoff)';
            $params[':cutoff'] = $cutoff;
        }
        $sql .= $this->buildJobTypeFilterSql((array) ($filter['job_types'] ?? []), $filter['category'] ?? null, $params);
        $sql .= $this->buildSearchFilterSql($search, $params);
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);

        return (int) ($stmt->fetchColumn() ?: 0);
    }

    /** @param array<string, mixed> $search */
    /**
     * A chosen date or typed text is a deliberate search, so it looks past the
     * bell's usual window (a reference number may be weeks old).
     */
    private static function searchesAllHistory(array $search): bool
    {
        return ($search['date_from'] ?? '') !== ''
            || ($search['date_to'] ?? '') !== ''
            || trim((string) ($search['q'] ?? '')) !== '';
    }

    /**
     * Bell search: text in the title or message, staff (actor id, or the name in
     * the message so system summaries about a person match), and a date range.
     * Staff entries OR together; the groups AND together. Columns are latin1,
     * so convert before comparing with utf8mb4 parameters (MySQL 8.0).
     *
     * @param array{q?: string, actor_ids?: list<string>, actor_names?: list<string>, date_from?: string, date_to?: string} $search
     */
    private function buildSearchFilterSql(array $search, array &$params): string
    {
        $sql = '';
        // Every typed word must appear (any order) in the title or message.
        $words = array_slice(preg_split('/\s+/', trim((string) ($search['q'] ?? ''))) ?: [], 0, 8);
        foreach (array_values(array_filter($words, static fn (string $word): bool => $word !== '')) as $index => $word) {
            // [column expression template, LIKE pattern]; {c} is the column.
            $patterns = [["CONVERT(COALESCE({c}, '') USING utf8mb4) COLLATE utf8mb4_unicode_ci", '%' . self::escapeLike($word) . '%']];
            // Reference numbers (INQ26-21416): match with or without the dash
            // ("inq2621416", "inq-26-21416") and without the year ("inq21416", "inq20").
            if (preg_match('/^([A-Za-z]{2,6})-?(\d+(?:-\d+)*)$/', $word, $ref) === 1) {
                $compact = $ref[1] . str_replace('-', '', $ref[2]);
                $patterns[] = ["REPLACE(CONVERT(COALESCE({c}, '') USING utf8mb4) COLLATE utf8mb4_unicode_ci, '-', '')", '%' . $compact . '%'];
                $patterns[] = ["CONVERT(COALESCE({c}, '') USING utf8mb4) COLLATE utf8mb4_unicode_ci", '%' . $ref[1] . '__-' . str_replace('-', '', $ref[2]) . '%'];
            }
            $alternatives = [];
            foreach ($patterns as $patternIndex => [$expression, $pattern]) {
                foreach (['ltitle', 'lmessage'] as $column) {
                    $name = ":search_q_{$index}_{$patternIndex}_{$column}";
                    $params[$name] = $pattern;
                    $alternatives[] = str_replace('{c}', $column, $expression) . " LIKE $name";
                }
            }
            $sql .= ' AND (' . implode(' OR ', $alternatives) . ')';
        }

        $staff = [];
        foreach (array_values((array) ($search['actor_ids'] ?? [])) as $index => $actorId) {
            $name = ':search_actor_' . $index;
            $params[$name] = (string) $actorId;
            $staff[] = "(CASE WHEN JSON_VALID(linv_session) THEN JSON_UNQUOTE(JSON_EXTRACT(linv_session, '$.ai')) END) = $name";
        }
        foreach (array_values((array) ($search['actor_names'] ?? [])) as $index => $actorName) {
            $name = ':search_actor_name_' . $index;
            $params[$name] = '%' . self::escapeLike((string) $actorName) . '%';
            $staff[] = "CONVERT(COALESCE(lmessage, '') USING utf8mb4) COLLATE utf8mb4_unicode_ci LIKE $name";
        }
        if ($staff !== []) {
            $sql .= ' AND (' . implode(' OR ', $staff) . ')';
        }

        if (($search['date_from'] ?? '') !== '') {
            $sql .= ' AND ldatetime >= :search_from';
            $params[':search_from'] = $search['date_from'] . ' 00:00:00';
        }
        if (($search['date_to'] ?? '') !== '') {
            $sql .= ' AND ldatetime <= :search_to';
            $params[':search_to'] = $search['date_to'] . ' 23:59:59';
        }

        return $sql;
    }

    private static function escapeLike(string $value): string
    {
        return addcslashes($value, '\\%_');
    }

    public function getUnreadCount(string $userId, ?int $maxAgeDays = self::DEFAULT_MAX_AGE_DAYS): int
    {
        $cutoff = $this->resolveCutoffDate($maxAgeDays);
        $sql = 'SELECT COUNT(*)
                FROM tblnotifications
                WHERE luserid = :user_id
                  AND lstatus = 1';

        if ($cutoff !== null) {
            $sql .= ' AND (ldatetime IS NULL OR ldatetime >= :cutoff)';
        }

        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_STR);
        if ($cutoff !== null) {
            $stmt->bindValue(':cutoff', $cutoff, PDO::PARAM_STR);
        }
        $stmt->execute();

        return (int) ($stmt->fetchColumn() ?: 0);
    }

    private function resolveCutoffDate(?int $maxAgeDays): ?string
    {
        if ($maxAgeDays === null) {
            $maxAgeDays = self::DEFAULT_MAX_AGE_DAYS;
        }

        if ($maxAgeDays <= 0) {
            return null;
        }

        $boundedDays = min(365, max(1, $maxAgeDays));
        return date('Y-m-d H:i:s', strtotime(sprintf('-%d days', $boundedDays)));
    }

    public function create(array $input): ?array
    {
        $rawMetadata = is_array($input['metadata'] ?? null) ? $input['metadata'] : [];
        $referenceKey = $this->resolveReferenceKey($rawMetadata);
        $metadata = $this->compactMetadata($input);
        $metadataJson = $this->encodeMetadataForStorage($metadata);
        $recipientId = trim((string) ($input['recipient_id'] ?? ''));
        $title = trim((string) ($input['title'] ?? ''));
        $message = trim((string) ($input['message'] ?? ''));
        $idempotencyKey = trim((string) ($rawMetadata['idempotency_key'] ?? $referenceKey));

        if ($recipientId === '' || $title === '' || $message === '') {
            return null;
        }

        if ($idempotencyKey !== '' && $referenceKey !== '') {
            $existing = $this->findExistingByRecipientAndMetadata(
                $recipientId,
                $referenceKey
            );
            if ($existing !== null) {
                return $existing;
            }
        }

        return $this->insertNotification($input, $referenceKey, $metadata, $metadataJson, $recipientId, $title, $message);
    }

    private function insertNotification(
        array $input,
        string $referenceKey,
        array $metadata,
        ?string $metadataJson,
        string $recipientId,
        string $title,
        string $message
    ): ?array {
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO tblnotifications
                (ltitle, lmessage, ldatetime, lstatus, lmain_id, linv_session, lout_status, ltype, luserid, lrefno)
             VALUES
                (:title, :message, NOW(), 1, :main_id, :metadata, \'0\', :category, :recipient_id, :refno)'
        );

        $stmt->execute([
            ':title' => $title,
            ':message' => $message,
            ':main_id' => trim((string) ($input['main_id'] ?? '')),
            ':metadata' => $metadataJson,
            ':category' => $this->toDatabaseCategory((string) ($metadata['c'] ?? $input['category'] ?? 'notification')),
            ':recipient_id' => $recipientId,
            ':refno' => $referenceKey,
        ]);

        return $this->findById((string) $this->db->pdo()->lastInsertId());
    }

    public function markAsRead(string $id): bool
    {
        $stmt = $this->db->pdo()->prepare('UPDATE tblnotifications SET lstatus = 0 WHERE lid = :id');
        $stmt->execute([':id' => $id]);

        return $stmt->rowCount() > 0;
    }

    public function markAllAsRead(string $userId, array $jobTypes = [], ?string $category = null, array $search = []): bool
    {
        $params = [':user_id' => $userId];
        $sql = 'UPDATE tblnotifications SET lstatus = 0 WHERE luserid = :user_id AND lstatus = 1'
            . $this->buildJobTypeFilterSql($jobTypes, $category, $params)
            . $this->buildSearchFilterSql($search, $params);
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);

        return true;
    }

    public function markByEntityKey(string $userId, ?string $entityType, ?string $entityId, ?string $refno): array
    {
        $entityType = trim((string) $entityType);
        $entityId = trim((string) $entityId);
        $refno = trim((string) $refno);
        $referenceKey = $refno !== '' ? $refno : ($entityType !== '' && $entityId !== '' ? $this->buildReferenceKey($entityType, $entityId) : '');

        if ($referenceKey === '') {
            return [
                'success' => false,
                'updatedCount' => 0,
                'updatedIds' => [],
            ];
        }

        // Stored refnos usually carry an action suffix or a different format
        // ("sales_inquiry:ID:create", "call-report-agent-message:ID"), so "type:id" alone
        // matched nothing and clicked notifications came back unread (case 70 follow-up).
        // Also match on the stored metadata type/id; the type is cut to the legacy length.
        $where = 'luserid = :user_id AND lstatus = 1 AND (lrefno = :refno';
        $params = [
            ':user_id' => $userId,
            ':refno' => $referenceKey,
        ];
        if ($refno === '' && $entityType !== '' && $entityId !== '') {
            $where .= " OR (linv_session LIKE :entity_id_like
                    AND JSON_VALID(linv_session)
                    AND JSON_UNQUOTE(JSON_EXTRACT(linv_session, '$.e')) = :meta_entity_type
                    AND JSON_UNQUOTE(JSON_EXTRACT(linv_session, '$.i')) = :meta_entity_id)";
            $metaEntityId = substr($entityId, 0, self::LEGACY_METADATA_VALUE_LIMITS['i']);
            $params[':entity_id_like'] = '%' . addcslashes($metaEntityId, '%_\\') . '%';
            $params[':meta_entity_type'] = substr($entityType, 0, self::LEGACY_METADATA_VALUE_LIMITS['e']);
            $params[':meta_entity_id'] = $metaEntityId;
        }
        $where .= ')';

        $select = $this->db->pdo()->prepare('SELECT lid FROM tblnotifications WHERE ' . $where);
        $select->execute($params);
        $ids = array_map(
            static fn (array $row): string => (string) ($row['lid'] ?? ''),
            $select->fetchAll(PDO::FETCH_ASSOC)
        );

        if ($ids === []) {
            return [
                'success' => true,
                'updatedCount' => 0,
                'updatedIds' => [],
                'readAt' => date(DATE_ATOM),
            ];
        }

        $update = $this->db->pdo()->prepare('UPDATE tblnotifications SET lstatus = 0 WHERE ' . $where);
        $update->execute($params);

        return [
            'success' => true,
            'updatedCount' => count($ids),
            'updatedIds' => $ids,
            'readAt' => date(DATE_ATOM),
        ];
    }

    public function delete(string $id): bool
    {
        $stmt = $this->db->pdo()->prepare('UPDATE tblnotifications SET lstatus = -1 WHERE lid = :id');
        $stmt->execute([':id' => $id]);

        return $stmt->rowCount() > 0;
    }

    public function dispatchWorkflow(array $payload): array
    {
        $actorId = trim((string) ($payload['actorId'] ?? ''));
        $actorRole = trim((string) ($payload['actorRole'] ?? 'Unknown'));
        $targetRoles = is_array($payload['targetRoles'] ?? null) ? $payload['targetRoles'] : [];
        $targetUserIds = is_array($payload['targetUserIds'] ?? null) ? $payload['targetUserIds'] : [];
        $includeActor = (bool) ($payload['includeActor'] ?? false);
        // A workflow belongs to one company.  Do not resolve a role against every
        // active account, otherwise a notification can cross tenant boundaries.
        $mainId = (int) ($payload['main_id'] ?? 0);
        $recipients = $this->resolveRecipients(
            $targetRoles,
            $targetUserIds,
            $includeActor ? $actorId : null,
            $mainId > 0 ? $mainId : null
        );

        $callerMetadata = is_array($payload['metadata'] ?? null) ? $payload['metadata'] : [];
        $entityType = trim((string) ($callerMetadata['entity_type'] ?? $payload['entityType'] ?? ''));
        $entityId = trim((string) ($callerMetadata['entity_id'] ?? $payload['entityId'] ?? ''));
        $action = trim((string) ($callerMetadata['action'] ?? $payload['action'] ?? ''));
        $status = trim((string) ($callerMetadata['status'] ?? $payload['status'] ?? ''));
        $actionUrl = $callerMetadata['action_url'] ?? $payload['actionUrl'] ?? null;
        $severity = $callerMetadata['severity'] ?? $payload['type'] ?? 'info';
        $category = $callerMetadata['category'] ?? $payload['metadata']['category'] ?? null;
        $alertType = $callerMetadata['alert_type'] ?? $payload['metadata']['alert_type'] ?? null;
        $contactId = trim((string) ($callerMetadata['contact_id'] ?? ''));
        $conversationType = trim((string) ($callerMetadata['conversation_type'] ?? ''));
        $targetRef = trim((string) ($callerMetadata['target_ref'] ?? $entityId));

        $created = [];
        foreach ($recipients as $recipientId) {
            $defaultRefno = $entityType !== '' && $entityId !== ''
                ? $entityType . ':' . $entityId
                : '';
            $refno = $callerMetadata['refno'] ?? $defaultRefno;
            $defaultIdempotency = $refno !== ''
                ? $refno . ':' . $recipientId
                : implode(':', [$recipientId, $entityType, $entityId, $action, $status]);
            $idempotencyKey = $callerMetadata['idempotency_key'] ?? $defaultIdempotency;

            $mergedMetadata = array_merge(
                [
                    'actor_id' => $actorId,
                    'actor_role' => $actorRole,
                    'entity_type' => $entityType,
                    'entity_id' => $entityId,
                    'action' => $action,
                    'status' => $status,
                    'action_url' => $actionUrl,
                    'refno' => $refno,
                    'idempotency_key' => $idempotencyKey,
                    'severity' => $severity,
                    'category' => $category,
                    'alert_type' => $alertType,
                    'contact_id' => $contactId,
                    'conversation_type' => $conversationType,
                    'target_ref' => $targetRef,
                ],
                $callerMetadata
            );

            $notification = $this->create([
                'recipient_id' => $recipientId,
                'title' => $payload['title'] ?? '',
                'message' => $payload['message'] ?? '',
                'type' => $payload['type'] ?? 'info',
                'category' => $mergedMetadata['category'] ?? null,
                'action_url' => $payload['actionUrl'] ?? null,
                'main_id' => $payload['main_id'] ?? null,
                'metadata' => $mergedMetadata,
            ]);

            if ($notification !== null) {
                $created[] = $notification;
            }
        }

        return $created;
    }

    public function scanInventoryAlerts(int $mainId = 0): array
    {
        if (!$this->acquireInventoryScanLock($mainId)) {
            return [];
        }

        try {
            return $this->performInventoryAlertScan($mainId);
        } finally {
            $this->releaseInventoryScanLock($mainId);
        }
    }

    private function performInventoryAlertScan(int $mainId): array
    {
        $products = $this->inventoryAlertCandidates($mainId);
        $recipients = $this->resolveRecipients(
            ['Warehouse Manager', 'Warehouse', 'Purchasing Manager', 'Purchasing Staff', 'Owner'],
            [],
            null,
            $mainId > 0 ? $mainId : null
        );
        if ($products === [] || $recipients === []) {
            return [];
        }

        $pending = [];

        foreach ($products as $product) {
            $conditions = [];
            $stock = (float) ($product['total_stock'] ?? 0);
            $reorderQuantity = (float) ($product['reorder_quantity'] ?? 0);
            $expiryDate = trim((string) ($product['expiry_date'] ?? ''));

            if ($stock <= 0) {
                $conditions[] = [
                    'condition' => 'out_of_stock',
                    'title' => 'Inventory Out of Stock',
                    'message' => sprintf(
                        'Item %s with Part No %s is already out of stock.',
                        trim((string) ($product['item_code'] ?? 'Unknown')),
                        trim((string) ($product['part_no'] ?? 'Unknown'))
                    ),
                    'type' => 'error',
                ];
            } elseif ($reorderQuantity > 0 && $stock <= $reorderQuantity) {
                $conditions[] = [
                    'condition' => 'critical_stock',
                    'title' => 'Inventory Critical Stock',
                    'message' => sprintf(
                        'Item %s with Part No %s is on critical stock (%s remaining).',
                        trim((string) ($product['item_code'] ?? 'Unknown')),
                        trim((string) ($product['part_no'] ?? 'Unknown')),
                        rtrim(rtrim(number_format($stock, 2, '.', ''), '0'), '.')
                    ),
                    'type' => 'warning',
                ];
            }

            if ($expiryDate !== '' && strtotime($expiryDate) !== false && strtotime($expiryDate) <= strtotime(date('Y-m-d'))) {
                $conditions[] = [
                    'condition' => 'expired',
                    'title' => 'Inventory Item Expired',
                    'message' => sprintf(
                        'Item %s with Part No %s expired on %s.',
                        trim((string) ($product['item_code'] ?? 'Unknown')),
                        trim((string) ($product['part_no'] ?? 'Unknown')),
                        date('Y-m-d', strtotime($expiryDate))
                    ),
                    'type' => 'warning',
                ];
            }

            foreach ($conditions as $condition) {
                foreach ($recipients as $recipientId) {
                    $pending[] = [
                        'recipient_id' => $recipientId,
                        'title' => $condition['title'],
                        'message' => $condition['message'],
                        'type' => $condition['type'],
                        'category' => 'alert',
                        'main_id' => $mainId > 0 ? (string) $mainId : '',
                        'metadata' => [
                            'entity_type' => 'inventory',
                            'entity_id' => (string) ($product['product_id'] ?? ''),
                            'action' => $condition['condition'],
                            'status' => 'active',
                            'action_url' => 'warehouse-inventory-product-database',
                            'refno' => $this->buildReferenceKey('inventory', (string) ($product['product_id'] ?? '')),
                            'idempotency_key' => implode(':', [
                                'inventory',
                                (string) ($product['product_id'] ?? ''),
                                $condition['condition'],
                                $recipientId,
                            ]),
                            'severity' => $condition['type'],
                            'category' => 'alert',
                            'alert_type' => $condition['condition'],
                        ],
                    ];
                }
            }
        }

        if ($pending === []) {
            return [];
        }

        $referenceKeys = array_values(array_unique(array_map(
            fn (array $input): string => $this->resolveReferenceKey($input['metadata']),
            $pending
        )));
        $existing = $this->findExistingInventoryNotificationKeys($recipients, $referenceKeys);
        $created = [];

        foreach ($pending as $input) {
            $rawMetadata = $input['metadata'];
            $referenceKey = $this->resolveReferenceKey($rawMetadata);
            $recipientId = trim((string) $input['recipient_id']);
            $lookupKey = $this->notificationLookupKey($recipientId, $referenceKey);
            if ($referenceKey === '' || isset($existing[$lookupKey])) {
                continue;
            }

            $metadata = $this->compactMetadata($input);
            $notification = $this->insertNotification(
                $input,
                $referenceKey,
                $metadata,
                $this->encodeMetadataForStorage($metadata),
                $recipientId,
                trim((string) $input['title']),
                trim((string) $input['message'])
            );

            if ($notification !== null) {
                $created[] = $notification;
                $existing[$lookupKey] = true;
            }
        }

        return $created;
    }

    /**
     * Load existing inventory notifications in a few bounded queries instead of
     * running one table lookup for every product/recipient combination.
     *
     * @return array<string, true>
     */
    private function findExistingInventoryNotificationKeys(array $recipientIds, array $referenceKeys): array
    {
        $recipientIds = array_values(array_unique(array_filter(array_map(
            static fn (mixed $value): string => trim((string) $value),
            $recipientIds
        ))));
        $referenceKeys = array_values(array_unique(array_filter(array_map(
            static fn (mixed $value): string => trim((string) $value),
            $referenceKeys
        ))));

        if ($recipientIds === [] || $referenceKeys === []) {
            return [];
        }

        $existing = [];
        foreach (array_chunk($referenceKeys, self::INVENTORY_SCAN_REFERENCE_BATCH_SIZE) as $batchIndex => $referenceBatch) {
            $params = [];
            $recipientPlaceholders = [];
            foreach ($recipientIds as $index => $recipientId) {
                $placeholder = sprintf(':recipient_%d_%d', $batchIndex, $index);
                $recipientPlaceholders[] = $placeholder;
                $params[$placeholder] = $recipientId;
            }

            $referencePlaceholders = [];
            foreach ($referenceBatch as $index => $referenceKey) {
                $placeholder = sprintf(':reference_%d_%d', $batchIndex, $index);
                $referencePlaceholders[] = $placeholder;
                $params[$placeholder] = $referenceKey;
            }

            $sql = sprintf(
                'SELECT luserid, lrefno
                 FROM tblnotifications
                 WHERE (lstatus IS NULL OR lstatus != -1)
                   AND luserid IN (%s)
                   AND lrefno IN (%s)',
                implode(', ', $recipientPlaceholders),
                implode(', ', $referencePlaceholders)
            );
            $stmt = $this->db->pdo()->prepare($sql);
            $stmt->execute($params);

            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $existing[$this->notificationLookupKey(
                    (string) ($row['luserid'] ?? ''),
                    (string) ($row['lrefno'] ?? '')
                )] = true;
            }
        }

        return $existing;
    }

    private function notificationLookupKey(string $recipientId, string $referenceKey): string
    {
        return $recipientId . "\0" . $referenceKey;
    }

    private function acquireInventoryScanLock(int $mainId): bool
    {
        $stmt = $this->db->pdo()->prepare('SELECT GET_LOCK(:lock_name, 0)');
        $stmt->execute([':lock_name' => $this->inventoryScanLockName($mainId)]);

        return (int) $stmt->fetchColumn() === 1;
    }

    private function releaseInventoryScanLock(int $mainId): void
    {
        $stmt = $this->db->pdo()->prepare('SELECT RELEASE_LOCK(:lock_name)');
        $stmt->execute([':lock_name' => $this->inventoryScanLockName($mainId)]);
    }

    private function inventoryScanLockName(int $mainId): string
    {
        return 'james:inventory-alert-scan:' . max(0, $mainId);
    }

    private function findById(string $id): ?array
    {
        $stmt = $this->db->pdo()->prepare('SELECT * FROM tblnotifications WHERE lid = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ? $this->normalizeNotification($row) : null;
    }

    private function findExistingByRecipientAndMetadata(string $recipientId, string $referenceKey): ?array
    {
        if ($referenceKey === '') {
            return null;
        }

        $stmt = $this->db->pdo()->prepare(
            'SELECT *
             FROM tblnotifications
             WHERE luserid = :user_id
               AND lrefno = :refno
               AND (lstatus IS NULL OR lstatus != -1)
             ORDER BY lid DESC
             LIMIT 1'
        );
        $stmt->execute([
            ':user_id' => $recipientId,
            ':refno' => $referenceKey,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ? $this->normalizeNotification($row) : null;
    }

    private function normalizeNotification(array $row): array
    {
        $metadata = $this->decodeMetadata($row['linv_session'] ?? null);
        $category = $this->normalizeCategory($row['ltype'] ?? null, $metadata['c'] ?? null);
        $type = $this->normalizeSeverity($metadata['t'] ?? null, $category);
        $referenceKey = trim((string) ($row['lrefno'] ?? ''));

        return [
            'id' => (string) ($row['lid'] ?? ''),
            'recipient_id' => (string) ($row['luserid'] ?? ''),
            'title' => (string) ($row['ltitle'] ?? ''),
            'message' => (string) ($row['lmessage'] ?? ''),
            'type' => $type,
            'category' => $category,
            'action_url' => $this->resolveActionUrl($metadata),
            'metadata' => [
                'actor_id' => (string) ($metadata['ai'] ?? 'system'),
                'actor_role' => (string) ($metadata['ar'] ?? 'system'),
                'entity_type' => (string) ($metadata['e'] ?? 'system'),
                'entity_id' => (string) ($metadata['i'] ?? $referenceKey),
                'severity' => $type,
                'category' => $category,
                'action' => (string) ($metadata['a'] ?? 'notify'),
                'status' => (string) ($metadata['s'] ?? (((int) ($row['lstatus'] ?? 0)) === 1 ? 'unread' : 'read')),
                'action_url' => $this->resolveActionUrl($metadata),
                'idempotency_key' => $referenceKey,
                'refno' => $referenceKey,
                'alert_type' => $metadata['at'] ?? null,
                'contact_id' => (string) ($metadata['ci'] ?? ''),
                'conversation_type' => (string) ($metadata['ct'] ?? ''),
                'target_ref' => (string) ($metadata['tr'] ?? ''),
            ],
            'is_read' => (int) ($row['lstatus'] ?? 0) !== 1,
            'created_at' => $this->normalizeTimestamp($row['ldatetime'] ?? null),
            'read_at' => (int) ($row['lstatus'] ?? 0) !== 1 ? $this->normalizeTimestamp($row['ldatetime'] ?? null) : null,
        ];
    }

    private function compactMetadata(array $input): array
    {
        $metadata = is_array($input['metadata'] ?? null) ? $input['metadata'] : [];
        $entityType = trim((string) ($metadata['entity_type'] ?? ''));
        $entityId = trim((string) ($metadata['entity_id'] ?? ''));

        $compact = [
            'e' => $entityType,
            'i' => $entityId,
            'a' => trim((string) ($metadata['action'] ?? 'notify')),
            's' => trim((string) ($metadata['status'] ?? 'created')),
            'u' => trim((string) ($input['action_url'] ?? $metadata['action_url'] ?? '')),
            't' => trim((string) ($input['type'] ?? $metadata['severity'] ?? 'info')),
            'c' => trim((string) ($input['category'] ?? $metadata['category'] ?? 'notification')),
            'ai' => trim((string) ($metadata['actor_id'] ?? 'system')),
            'ar' => trim((string) ($metadata['actor_role'] ?? 'system')),
            'at' => trim((string) ($metadata['alert_type'] ?? '')),
            'ci' => trim((string) ($metadata['contact_id'] ?? '')),
            'ct' => trim((string) ($metadata['conversation_type'] ?? '')),
            'tr' => trim((string) ($metadata['target_ref'] ?? $metadata['entity_id'] ?? '')),
        ];

        return array_filter($compact, static fn (mixed $value): bool => $value !== '');
    }

    private function resolveReferenceKey(array $metadata): string
    {
        $refno = trim((string) ($metadata['refno'] ?? ''));
        if ($refno !== '') {
            return $refno;
        }

        $entityType = trim((string) ($metadata['entity_type'] ?? ''));
        $entityId = trim((string) ($metadata['entity_id'] ?? ''));
        if ($entityType === '' || $entityId === '') {
            return '';
        }

        return $this->buildReferenceKey($entityType, $entityId);
    }

    private function encodeMetadataForStorage(array $metadata): ?string
    {
        if ($metadata === []) {
            return null;
        }

        $normalized = [];
        foreach ($metadata as $key => $value) {
            if (!is_string($key) || !is_scalar($value)) {
                continue;
            }

            $trimmed = trim((string) $value);
            if ($trimmed === '') {
                continue;
            }

            $maxLength = self::LEGACY_METADATA_VALUE_LIMITS[$key] ?? 64;
            $normalized[$key] = substr($trimmed, 0, $maxLength);
        }

        if ($normalized === []) {
            return null;
        }

        $dropOrder = ['ar', 'ai', 'c', 'u', 'at', 's', 'a', 't', 'i', 'e'];
        $current = $normalized;

        while ($current !== []) {
            $json = json_encode($current, JSON_UNESCAPED_SLASHES);
            if (is_string($json) && strlen($json) <= self::LEGACY_METADATA_MAX_BYTES) {
                return $json;
            }

            $keyToDrop = array_shift($dropOrder);
            if ($keyToDrop === null) {
                break;
            }

            unset($current[$keyToDrop]);
        }

        return null;
    }

    private function resolveActionUrl(array $metadata): ?string
    {
        $actionUrl = trim((string) ($metadata['u'] ?? ''));
        if ($actionUrl !== '') {
            return $actionUrl;
        }

        if (trim((string) ($metadata['e'] ?? '')) === 'inventory') {
            return 'warehouse-inventory-product-database';
        }

        return null;
    }

    private function decodeMetadata(mixed $raw): array
    {
        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }

        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }

    private function toDatabaseCategory(string $category): string
    {
        return strtolower(trim($category)) === 'alert' ? 'Alert' : 'Notification';
    }

    private function normalizeCategory(mixed $dbCategory, mixed $metadataCategory): string
    {
        $category = strtolower(trim((string) ($metadataCategory ?: $dbCategory ?: 'notification')));
        return $category === 'alert' ? 'alert' : 'notification';
    }

    private function normalizeSeverity(mixed $value, string $category): string
    {
        $severity = strtolower(trim((string) $value));
        if (in_array($severity, ['info', 'success', 'warning', 'error'], true)) {
            return $severity;
        }

        return $category === 'alert' ? 'warning' : 'info';
    }

    private function normalizeTimestamp(mixed $value): string
    {
        $timestamp = is_string($value) && trim($value) !== '' ? strtotime($value) : false;
        return $timestamp === false ? date(DATE_ATOM) : date(DATE_ATOM, $timestamp);
    }

    private function resolveRecipients(
        array $targetRoles,
        array $targetUserIds,
        ?string $actorId = null,
        ?int $mainId = null
    ): array
    {
        $recipients = [];

        $requestedUserIds = array_values(array_filter(array_map(
            static fn (mixed $userId): string => trim((string) $userId),
            $targetUserIds
        ), static fn (string $userId): bool => $userId !== ''));
        if ($actorId !== null && trim($actorId) !== '') {
            $requestedUserIds[] = trim($actorId);
            $requestedUserIds = array_values(array_unique($requestedUserIds));
        }

        if ($mainId === null) {
            // Preserve legacy direct-recipient behavior for callers that do not
            // have a tenant context. New workflow callers should always provide it.
            foreach ($requestedUserIds as $userId) {
                $recipients[$userId] = true;
            }
        }

        if ($targetRoles !== [] || $mainId !== null) {
            $sql = 'SELECT
                        a.lid,
                        a.ltype,
                        ut.ltype_name AS role_name
                    FROM tblaccount a
                    LEFT JOIN tblusertype ut ON ut.lid = a.ltype
                    WHERE COALESCE(a.lstatus, 0) = 1';
            $params = [];
            if ($mainId !== null) {
                $sql .= ' AND (a.lid = :main_id OR a.lmother_id = :main_id_2)';
                $params = [
                    'main_id' => $mainId,
                    'main_id_2' => $mainId,
                ];
            }

            $stmt = $this->db->pdo()->prepare($sql);
            $stmt->execute($params);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $recipientId = trim((string) ($row['lid'] ?? ''));
                if ($recipientId === '') {
                    continue;
                }

                if (in_array($recipientId, $requestedUserIds, true)) {
                    $recipients[$recipientId] = true;
                    continue;
                }

                $candidateRoles = $this->accountRoleCandidates($row);
                foreach ($targetRoles as $targetRole) {
                    $normalizedTargetRole = $this->normalizeRole((string) $targetRole);
                    foreach ($candidateRoles as $candidateRole) {
                        if ($this->roleMatches($candidateRole, $normalizedTargetRole)) {
                            $recipients[$recipientId] = true;
                            break 2;
                        }
                    }
                }
            }
        }

        if ($actorId !== null && trim($actorId) !== '') {
            $normalizedActorId = trim($actorId);
            if ($mainId === null || isset($recipients[$normalizedActorId])) {
                $recipients[$normalizedActorId] = true;
            }
        }

        return array_values(array_filter(array_keys($recipients), static fn (string $value): bool => $value !== ''));
    }

    private function normalizeRole(string $value): string
    {
        return preg_replace('/[^a-z0-9]+/', '', strtolower(trim($value))) ?: '';
    }

    private function roleMatches(string $candidate, string $target): bool
    {
        if ($candidate === '' || $target === '') {
            return false;
        }

        return $candidate === $target;
    }

    /**
     * @return array<int, string>
     */
    private function accountRoleCandidates(array $row): array
    {
        $type = trim((string) ($row['ltype'] ?? ''));
        $roleName = trim((string) ($row['role_name'] ?? ''));
        $candidates = [];

        if ($type === '1') {
            $candidates[] = 'owner';
            $candidates[] = 'main';
        } elseif ($type === '2') {
            $candidates[] = 'salesagent';
            $candidates[] = 'salesperson';
        } elseif ($type === '3') {
            $candidates[] = 'accountant';
        } elseif ($type === '4') {
            $candidates[] = 'warehouse';
            $candidates[] = 'warehousepersonnel';
        }

        $normalizedRoleName = $this->normalizeRole($roleName);
        if ($normalizedRoleName !== '') {
            $candidates[] = $normalizedRoleName;
        }

        return array_values(array_unique(array_filter($candidates, static fn (string $candidate): bool => $candidate !== '')));
    }

    private function buildReferenceKey(string $entityType, string $entityId): string
    {
        return trim($entityType) . ':' . trim($entityId);
    }

    private function inventoryAlertCandidates(int $mainId = 0): array
    {
        $sql = <<<SQL
SELECT
    CAST(itm.lsession AS CHAR) AS product_id,
    COALESCE(itm.litemcode, '') AS item_code,
    COALESCE(itm.lpartno, '') AS part_no,
    CAST(COALESCE(itm.lreorder_amt, 0) AS DECIMAL(15,2)) AS reorder_quantity,
    CASE
        WHEN COALESCE(itm.lenablexp, '') <> '' THEN itm.ldate_expire
        ELSE NULL
    END AS expiry_date,
    CAST(COALESCE((
        SELECT SUM(COALESCE(lg.lin, 0) - COALESCE(lg.lout, 0))
        FROM tblinventory_logs lg
        WHERE lg.linvent_id = itm.lsession
    ), 0) AS DECIMAL(15,2)) AS total_stock
FROM tblinventory_item itm
WHERE COALESCE(itm.lnot_inventory, 0) = 0
SQL;

        $params = [];
        if ($mainId > 0) {
            $sql .= ' AND itm.lmain_id = :main_id';
            $params[':main_id'] = $mainId;
        }

        $stmt = $this->db->pdo()->prepare($sql);
        foreach ($params as $key => $value) {
            $stmt->bindValue($key, $value, PDO::PARAM_INT);
        }
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Send batched duplicate-approval notifications to a master user
     * Groups multiple pending duplicates into a single summarized notification
     * within a 5-minute window to prevent notification spam
     */
    public function sendDuplicateApprovalNotificationBatch(
        string $masterUserId,
        int $pendingCount,
        ?string $actionUrl = 'duplicate-approval-dashboard'
    ): ?array {
        if ($masterUserId === '' || $pendingCount <= 0) {
            return null;
        }

        $title = $pendingCount === 1
            ? '1 Duplicate Prospect Requires Approval'
            : sprintf('%d Duplicate Prospects Require Approval', $pendingCount);

        $message = sprintf(
            'You have %d pending duplicate prospect approval%s awaiting review. Review and approve/reject to prevent duplicate records.',
            $pendingCount,
            $pendingCount === 1 ? '' : 's'
        );

        return $this->create([
            'recipient_id' => $masterUserId,
            'title' => $title,
            'message' => $message,
            'type' => 'warning',
            'category' => 'duplicate-approval',
            'action_url' => $actionUrl,
            'metadata' => [
                'entity_type' => 'duplicate_approval',
                'entity_id' => 'batch',
                'action' => 'approve-duplicates',
                'status' => 'pending',
                'severity' => 'warning',
                'category' => 'duplicate-approval',
                'alert_type' => 'duplicate-approval-batch',
                'batch_count' => (string) $pendingCount,
                'idempotency_key' => sprintf('duplicate-approval:batch:%s:%s', $masterUserId, date('Y-m-d-H')),
            ],
        ]);
    }
}
