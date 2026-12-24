<?php

declare(strict_types=1);

namespace App\Support;

use PDO;
use Throwable;

/**
 * Guarantees every successful signed-in write action leaves an Activity Logs row.
 *
 * Many endpoints write their own detailed audit entry. For a write request that
 * did not, this adds a generic entry (page, action, user, time, record) after
 * the handler succeeds. It never blocks or fails the request itself.
 */
final class ActivityAuditSafetyNet
{
    /** @var array{user_id:int, main_id:int}|null */
    private static ?array $actor = null;

    /**
     * Background/device traffic and read-only "write" endpoints. These are not
     * staff actions, and logging them would bury real activity.
     */
    private const SKIPPED_ROUTES = [
        'POST /api/v1/activity-logs',
        'POST /api/v1/page-visits',
        'POST /api/v1/page-visits/heartbeat',
        'POST /api/v1/auth/login',
        'POST /api/v1/auth/logout',
        'POST /api/v1/internal-chat/conversations/{conversationKey}/read',
        'POST /api/v1/messenger/conversations/{conversationId}/read',
        'POST /api/v1/messenger/import/step',
        'POST /api/v1/internal-chat/conversations/{conversationKey}/typing',
        'POST /api/v1/internal-chat/messages/{messageId}/reaction',
        'POST /api/v1/notifications',
        'PATCH /api/v1/notifications/{id}/read',
        'POST /api/v1/notifications/mark-all-read',
        'POST /api/v1/notifications/mark-by-entity-read',
        'DELETE /api/v1/notifications/{id}',
        'POST /api/v1/notifications/workflow-dispatch',
        'POST /api/v1/notifications/inventory-alerts/scan',
        'POST /api/v1/notifications/filter-counts',
        'PATCH /api/v1/notifications/favorites',
        'PATCH /api/v1/daily-call-monitoring/customers/{contactId}/sales-report-conversation/read',
        'PATCH /api/v1/daily-call-monitoring/call-report-threads/{threadId}/read',
        'POST /api/v1/daily-call-monitoring/sales-report-attachments/upload',
        'POST /api/v1/daily-call-monitoring/incident-attachments/uploads',
        'POST /api/v1/daily-call-monitoring/incident-attachments/uploads/{uploadId}/chunks',
        'DELETE /api/v1/daily-call-monitoring/incident-attachments/uploads/{uploadId}',
        'POST /api/v1/call-system/devices/register',
        'POST /api/v1/call-system/devices/heartbeat',
        'POST /api/v1/call-system/dial-requests/poll',
        'PATCH /api/v1/call-system/dial-requests/{requestId}/status',
        'POST /api/v1/call-system/call-logs',
        'POST /api/v1/sms-gateway/register-device',
        'POST /api/v1/sms-gateway/fetch-jobs',
        'POST /api/v1/sms-gateway/report-status',
        'POST /api/v1/outreach/queue/process',
        'POST /api/v1/freight-charges/customers/{customerId}/ledger-duplicates/preview',
        'POST /api/v1/customer-merges/preview',
        'POST /api/v1/profit-protection/validate-items',
        'POST /api/v1/promotions/upload-screenshot',
        'POST /api/v1/server-maintenance/corporate-dump/uploads/{uploadId}/chunks',
        'POST /api/v1/server-maintenance/freight-charges-backup/uploads/{uploadId}/chunks',
        'POST /api/v1/server-maintenance/google-drive/connect/poll',
    ];

    /** Route root segment => Activity Logs page name (matches existing page names). */
    private const PAGE_NAMES = [
        'sales-orders' => 'Sales Order',
        'sales-order-items' => 'Sales Order',
        'sales-inquiries' => 'Sales Inquiry',
        'sales-inquiry-items' => 'Sales Inquiry',
        'sales-documents' => 'Sales Documents',
        'invoices' => 'Invoice',
        'invoice-items' => 'Invoice',
        'order-slips' => 'Order Slip',
        'order-slip-items' => 'Order Slip',
        'purchase-requests' => 'Purchase Request',
        'purchase-request-items' => 'Purchase Request',
        'purchase-orders' => 'Purchase Order',
        'purchase-order-items' => 'Purchase Order',
        'receiving-stocks' => 'Receiving Report',
        'receiving-stock-items' => 'Receiving Report',
        'return-to-suppliers' => 'Return to Supplier',
        'return-to-supplier-items' => 'Return to Supplier',
        'transfer-stocks' => 'Transfer Stock',
        'transfer-stock-items' => 'Transfer Stock',
        'stock-adjustments' => 'Stock Adjustment',
        'stock-movements' => 'Stock Movement',
        'inventory-audits' => 'Inventory Audit',
        'collections' => 'Daily Collection Entry',
        'collection-items' => 'Daily Collection Entry',
        'adjustment-entries' => 'Adjustment Entry',
        'freight-charges' => 'Freight Charges',
        'sales-returns' => 'Sales Return Entry',
        'sales-return-items' => 'Sales Return Entry',
        'products' => 'Product Database',
        'customer-database' => 'Customer Database',
        'daily-call-monitoring' => 'Daily Call Monitoring Dashboard',
        'customer-merges' => 'Customer Merge',
        'customer-workflows' => 'Customer Requests',
        'duplicate-requests' => 'Duplicate Customers',
        'customer-groups' => 'Customer Group',
        'contacts' => 'Contacts',
        'staff' => 'Staff Records',
        'profiles' => 'User Profile',
        'access-groups' => 'Group Access',
        'roles' => 'Role Permissions',
        'teams' => 'Team',
        'messages' => 'Team Messages',
        'approvers' => 'Approver',
        'suppliers' => 'Supplier Record',
        'categories' => 'Category',
        'couriers' => 'Courier',
        'payment-terms' => 'Payment Terms',
        'remark-templates' => 'Remark Templates',
        'message-templates' => 'Message Templates',
        'campaigns' => 'Campaign',
        'outreach' => 'Campaign',
        'special-prices' => 'Special Prices',
        'promotions' => 'Promotions',
        'promotion-products' => 'Promotions',
        'promotion-postings' => 'Promotions',
        'loyalty-discounts' => 'Loyalty Discount',
        'profit-protection' => 'Profit Protection',
        'vip-tier-settings' => 'VIP Tier Settings',
        'suggested-stock-report' => 'Suggested Stock Report',
        'reorder-report' => 'Reorder Report',
        'incident-report-items' => 'Incident Report',
        'recycle-bin' => 'Recycle Bin',
        'internal-chat' => 'Internal Chat',
        'call-system' => 'Call System',
        'sms-gateway' => 'SMS',
        'server-maintenance' => 'Server Maintenance',
        'facebook-connection' => 'Facebook Connection',
        'messenger' => 'Messenger Inbox',
    ];

    /** Trailing route words that name a thing being added (POST) rather than a verb. */
    private const ADDED_THINGS = [
        'items', 'customers', 'areas', 'categories', 'products', 'members', 'contacts', 'terms',
        'messages', 'payments', 'postings', 'requests', 'outreach', 'feedback', 'counts',
        'adjustments', 'stock-adjustments', 'groups', 'batch', 'uploads', 'purchase-orders',
        'call-logs', 'customer-logs', 'incident-reports', 'sales-report-messages', 'overrides',
        'admin-overrides', 'dial-requests', 'queue', 'call-claims',
    ];

    /** Trailing route words that need a clearer label. */
    private const LABELS = [
        'password' => 'Change Password',
        'role' => 'Change Role',
        'star' => 'Star / Unstar',
    ];

    /** Param names that are not record references. */
    private const NON_REFERENCE_PARAMS = ['action', 'documentType', 'type'];

    /** Body fields that safely describe the record (never secrets). */
    private const NAME_FIELDS = ['name', 'title', 'company', 'lcompany', 'label', 'description'];

    public function __construct(private readonly PDO $pdo)
    {
    }

    /** Called by the auth wrappers once a session token is verified. */
    public static function setActor(array $claims): void
    {
        $userId = (int) ($claims['sub'] ?? 0);
        $mainId = (int) ($claims['main_userid'] ?? 0);
        self::$actor = $userId > 0 && $mainId > 0 ? ['user_id' => $userId, 'main_id' => $mainId] : null;
    }

    public static function resetActor(): void
    {
        self::$actor = null;
    }

    /** @return array{user_id:int, main_id:int}|null The signed-in user of this request, if verified. */
    public static function actor(): ?array
    {
        return self::$actor;
    }

    public static function isWriteMethod(string $method): bool
    {
        return in_array(strtoupper($method), ['POST', 'PUT', 'PATCH', 'DELETE'], true);
    }

    /** Snapshot the newest audit row before the handler runs. */
    public function begin(): ?int
    {
        try {
            return (int) ($this->pdo->query('SELECT COALESCE(MAX(lid), 0) FROM tblaudit_trail')->fetchColumn() ?: 0);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param array<string,string> $params
     * @param array<string,mixed> $body
     */
    public function complete(?int $snapshot, string $method, string $routePath, array $params, array $body, mixed $result = null): void
    {
        $actor = self::$actor;
        if ($snapshot === null || $actor === null) {
            return;
        }

        $method = strtoupper($method);
        if (in_array($method . ' ' . $routePath, self::SKIPPED_ROUTES, true)) {
            return;
        }

        try {
            if (!$this->requestAlreadyLogged($snapshot, $actor)) {
                $this->insertEntry($actor, self::describe($method, $routePath, $params, $body, $result));
            }
            $this->recordTargets($snapshot, $actor, $method, $routePath, self::targetRefs($params, $body, $result));
        } catch (Throwable) {
            // Logging must never undo or fail an action that already succeeded.
        }
    }

    /**
     * @param array{user_id:int, main_id:int} $actor
     * @param array{page:string, action:string, refno:string, reason:string} $entry
     */
    private function insertEntry(array $actor, array $entry): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO tblaudit_trail
                (lmain_id, luser_id, lpage, laction, lrefno, lreason, ldatetime)
             VALUES
                (:main_id, :user_id, :page, :action, :refno, :reason, NOW())'
        );
        $stmt->execute([
            'main_id' => $actor['main_id'],
            'user_id' => $actor['user_id'],
            'page' => $entry['page'],
            'action' => $entry['action'],
            'refno' => $entry['refno'],
            'reason' => $entry['reason'] !== '' ? $entry['reason'] : null,
        ]);
    }

    /**
     * Staff Activity links: remembers where each Activity Logs row this request
     * created happened (route, its IDs, the new record's ID) — including rows the
     * endpoint logged itself — so the timeline can open the exact record and item.
     *
     * @param array{user_id:int, main_id:int} $actor
     * @param array<string,string> $refs
     */
    private function recordTargets(int $snapshot, array $actor, string $method, string $routePath, array $refs): void
    {
        $stmt = $this->pdo->prepare(
            'SELECT lid FROM tblaudit_trail
             WHERE lid > :snapshot AND lmain_id = :main_id AND luser_id = :user_id
             ORDER BY lid LIMIT 50'
        );
        $stmt->bindValue('snapshot', $snapshot, PDO::PARAM_INT);
        $stmt->bindValue('main_id', $actor['main_id'], PDO::PARAM_INT);
        $stmt->bindValue('user_id', $actor['user_id'], PDO::PARAM_INT);
        $stmt->execute();
        $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
        if ($ids === []) {
            return;
        }

        $insert = $this->pdo->prepare(
            'INSERT IGNORE INTO tblaudit_target (audit_id, method, route, refs) VALUES (:id, :method, :route, :refs)'
        );
        $json = json_encode($refs, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}';
        foreach ($ids as $id) {
            $insert->execute([
                'id' => (int) $id,
                'method' => $method,
                'route' => substr($routePath, 0, 200),
                'refs' => $json,
            ]);
        }
    }

    /** Body fields that identify the record an action touched (IDs only, never content). */
    private const TARGET_BODY_KEYS = [
        'id', 'contact_id', 'contactId', 'customer_id', 'customerId', 'session_id', 'sessionId',
        'report_id', 'reportId', 'refno', 'collection_refno', 'folder_id', 'folderId',
        'subject_id', 'subjectId', 'parent_id', 'request_id', 'requestId', 'survivor_session_id', 'keep_session_id',
    ];

    /** Result fields that hold the ID of a record the request created. */
    private const CREATED_ID_KEYS = ['id', 'refno', 'lrefno', 'lid', 'message_id', 'item_id'];

    /**
     * IDs that pin down where an action happened: route params, ID fields from the
     * body, and the created record's ID (`created`).
     *
     * @param array<string,string> $params
     * @param array<string,mixed> $body
     * @return array<string,string>
     */
    public static function targetRefs(array $params, array $body, mixed $result): array
    {
        $refs = [];
        foreach ($params as $name => $value) {
            $value = trim(rawurldecode((string) $value));
            if ($value !== '') {
                $refs[(string) $name] = substr($value, 0, 120);
            }
        }
        foreach (self::TARGET_BODY_KEYS as $key) {
            $value = $body[$key] ?? null;
            if ((is_string($value) || is_int($value)) && trim((string) $value) !== '' && !isset($refs[$key])) {
                $refs[$key] = substr(trim((string) $value), 0, 120);
            }
        }
        $created = self::createdId($result);
        if ($created !== '') {
            $refs['created'] = $created;
        }

        return $refs;
    }

    private static function createdId(mixed $result): string
    {
        if (!is_array($result)) {
            return '';
        }
        foreach ([$result['item'] ?? null, $result['data'] ?? null, $result['message'] ?? null, $result] as $candidate) {
            if (!is_array($candidate)) {
                continue;
            }
            foreach (self::CREATED_ID_KEYS as $key) {
                $value = $candidate[$key] ?? null;
                if ((is_string($value) || is_int($value)) && trim((string) $value) !== '') {
                    return substr(trim((string) $value), 0, 120);
                }
            }
        }

        return '';
    }

    /** @param array{user_id:int, main_id:int} $actor */
    private function requestAlreadyLogged(int $snapshot, array $actor): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT 1 FROM tblaudit_trail
             WHERE lid > :snapshot AND lmain_id = :main_id AND luser_id = :user_id
             LIMIT 1'
        );
        $stmt->bindValue('snapshot', $snapshot, PDO::PARAM_INT);
        $stmt->bindValue('main_id', $actor['main_id'], PDO::PARAM_INT);
        $stmt->bindValue('user_id', $actor['user_id'], PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchColumn() !== false;
    }

    /**
     * @param array<string,string> $params
     * @param array<string,mixed> $body
     * @return array{page:string, action:string, refno:string, reason:string}
     */
    public static function describe(string $method, string $routePath, array $params, array $body = [], mixed $result = null): array
    {
        $method = strtoupper($method);
        $segments = array_values(array_filter(
            explode('/', preg_replace('#^/api/v\d+/#', '', $routePath) ?? $routePath),
            static fn (string $segment): bool => $segment !== ''
        ));
        $root = $segments[0] ?? '';
        $page = self::pageNameForRoute($routePath);

        $literals = [];
        foreach (array_slice($segments, 1) as $segment) {
            if (!str_starts_with($segment, '{') && !in_array($segment, ['actions', 'me'], true)) {
                $literals[] = $segment;
            }
        }

        $action = self::action($method, $root, $literals, $params);

        $refno = '';
        foreach ($params as $name => $value) {
            if (!in_array($name, self::NON_REFERENCE_PARAMS, true) && trim((string) $value) !== '') {
                $refno = trim(rawurldecode((string) $value));
                break;
            }
        }
        // Creates have no ID in the URL; take the new record's ID from the response.
        if ($refno === '' && is_array($result)) {
            $created = is_array($result['item'] ?? null) ? $result['item'] : $result;
            foreach (['refno', 'lrefno', 'id', 'lid'] as $field) {
                $value = $created[$field] ?? null;
                if ((is_string($value) || is_int($value)) && trim((string) $value) !== '') {
                    $refno = trim((string) $value);
                    break;
                }
            }
        }

        $name = '';
        foreach (self::NAME_FIELDS as $field) {
            $value = $body[$field] ?? null;
            if (is_string($value) && trim($value) !== '') {
                $name = trim($value);
                break;
            }
        }
        $reasonParts = [];
        if ($name !== '') {
            $reasonParts[] = (function_exists('mb_substr') ? mb_substr($name, 0, 120) : substr($name, 0, 120));
        }
        if ($refno !== '') {
            $reasonParts[] = 'ID: ' . $refno;
        }

        return [
            'page' => $page,
            'action' => $action,
            'refno' => (function_exists('mb_substr') ? mb_substr($refno, 0, 100) : substr($refno, 0, 100)),
            // ASCII only: tblaudit_trail is not UTF-8.
            'reason' => implode(' - ', $reasonParts),
        ];
    }

    /** Activity Logs page name for a route, from its root segment. */
    public static function pageNameForRoute(string $routePath): string
    {
        $path = preg_replace('#^/api/v\d+/#', '', $routePath) ?? $routePath;
        $root = '';
        foreach (explode('/', $path) as $segment) {
            if ($segment !== '') {
                $root = $segment;
                break;
            }
        }

        return self::PAGE_NAMES[$root] ?? self::titleCase($root !== '' ? $root : 'System');
    }

    /**
     * @param list<string> $literals
     * @param array<string,string> $params
     */
    private static function action(string $method, string $root, array $literals, array $params): string
    {
        if (isset($params['action']) && trim($params['action']) !== '') {
            return self::titleCase(rawurldecode($params['action']));
        }
        if (in_array('convert', $literals, true) && isset($params['documentType'])) {
            return 'Convert to ' . self::titleCase(rawurldecode($params['documentType']));
        }

        $isItem = str_ends_with($root, '-items');
        if ($literals === []) {
            $verb = match ($method) {
                'POST' => 'Create',
                'DELETE' => 'Delete',
                default => 'Update',
            };
            return $isItem ? $verb . ' Item' : $verb;
        }

        $last = $literals[count($literals) - 1];
        if (count($literals) === 1 && isset(self::LABELS[$last])) {
            return self::LABELS[$last];
        }
        $label = self::titleCase(implode(' ', $literals));

        return match (true) {
            $method === 'DELETE' => 'Remove ' . $label,
            $method === 'POST' && in_array($last, self::ADDED_THINGS, true) => 'Add ' . $label,
            $method === 'PATCH' || $method === 'PUT' => 'Update ' . $label,
            default => $label,
        };
    }

    private static function titleCase(string $value): string
    {
        return ucwords(strtolower(trim(str_replace(['-', '_'], ' ', $value))));
    }
}
