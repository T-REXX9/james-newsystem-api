<?php

declare(strict_types=1);

namespace App\Services;

use PDO;
use Throwable;

/**
 * Staff Activity (case 193): where each timeline entry leads — the exact page,
 * record, tab and item (a Call Report message, an incident report, a payment
 * line), so clicking an entry lands where the staff member did the work.
 *
 * Adds `link` = {tab, payload} to events it can place. Entries it cannot place
 * keep no link; the frontend then falls back to its document-number links.
 *
 * Inputs per event: kind, at, page, action, refno, detail, plus
 * `target_route`/`target_refs` (tblaudit_target, recorded since this shipped,
 * or the request-log route for views). Older entries without a target are
 * placed from refno/detail, and sub-records (a message, a payment line) are
 * matched by the same staff member within the same minute.
 */
final class StaffActivityLinkResolver
{
    public const DAILY_CALL = 'home';
    public const CUSTOMER_DATABASE = 'sales-database-customer-database';
    public const COLLECTION = 'accounting-transactions-daily-collection-entry';
    public const PRODUCT = 'warehouse-inventory-product-database';
    public const PAYMENT_TERMS = 'maintenance-customer-payment-terms';
    public const SERVER_MAINTENANCE = 'maintenance-profile-server-maintenance';

    /**
     * Document pages that open by the record's internal ID. Numbers repeat in
     * imported data (order slips, invoices, purchase orders), so the server
     * picks the exact record and the page never has to search by number.
     *
     * page => [table, number column, ID column, main-ID column|null, time column|null, extra condition, tab, payload key]
     *
     * @var array<string, array{0: string, 1: string, 2: string, 3: ?string, 4: ?string, 5: string, 6: string, 7: string}>
     */
    private const DOCUMENTS = [
        'order slip' => ['tbldelivery_receipt', 'linvoice_no', 'lrefno', 'lmain_id', 'ldatetime', '', 'sales-transaction-order-slip', 'orderSlipId'],
        'invoice' => ['tblinvoice_list', 'linvoice_no', 'lrefno', 'lmain_id', 'ldatetime', '', 'sales-transaction-invoice', 'invoiceId'],
        'adjustment entry' => ['tbladjustment', 'lno', 'lrefno', null, 'created_at', '', 'accounting-transactions-adjustment-entry', 'adjustmentRefNo'],
        'sales return entry' => ['tblcredit_memo', 'lcredit_no', 'lrefno', 'lmainid', 'ldatetime', '', 'accounting-transactions-sales-return-credit', 'salesReturnRefNo'],
        'sales return' => ['tblcredit_memo', 'lcredit_no', 'lrefno', 'lmainid', 'ldatetime', '', 'accounting-transactions-sales-return-credit', 'salesReturnRefNo'],
        'purchase order' => ['tblpo_list', 'lpurchaseno', 'lrefno', 'lmain_id', null, 'COALESCE(ldeleted, 0) = 0', 'warehouse-purchasing-purchase-order', 'poId'],
    ];

    /** @var array<string, list<array{id: string, at: string, lid: int}>> "page|number or ID" => matching live records */
    private array $documents = [];

    /** @var array<string, array<string, string>> lookup cache: kind => id => value */
    private array $cache = [];

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @param list<array<string, mixed>> $events
     * @return list<array<string, mixed>>
     */
    public function resolve(int $mainId, int $userId, array $events): array
    {
        $this->prefetch($mainId, $userId, $events);
        foreach ($events as $i => $event) {
            try {
                $link = $this->linkFor($mainId, $userId, $event);
            } catch (Throwable) {
                $link = null;
            }
            if ($link !== null) {
                $events[$i]['link'] = $link;
            } elseif (self::isDocumentEvent($event)) {
                // The record was deleted (or this entry is the deletion): nothing to open.
                $events[$i]['link'] = false;
            }
            unset($events[$i]['target_route'], $events[$i]['target_refs']);
        }

        return $events;
    }

    /**
     * @param array<string, mixed> $event
     * @return array{tab: string, payload: array<string, string>}|null
     */
    public function linkFor(int $mainId, int $userId, array $event): ?array
    {
        $kind = (string) ($event['kind'] ?? '');
        $route = self::stripVersion((string) ($event['target_route'] ?? ''));
        $refs = self::decodeRefs($event['target_refs'] ?? '');

        if ($kind === 'call') {
            return $this->callLink($mainId, $userId, $event, $refs);
        }
        if (self::isDocumentEvent($event)) {
            return $this->documentLink($event);
        }
        if ($kind === 'view') {
            return $route === '' ? null : $this->viewLink($route, trim((string) ($event['refno'] ?? '')));
        }
        if ($kind !== 'action') {
            return null;
        }
        if ($route !== '') {
            $link = $this->routeLink($mainId, $userId, $event, $route, $refs);
            if ($link !== null) {
                return $link;
            }
        }

        return $this->legacyLink($mainId, $userId, $event);
    }

    /**
     * Saved actions recorded with their route (since tblaudit_target shipped).
     *
     * @param array<string, mixed> $event
     * @param array<string, string> $refs
     * @return array{tab: string, payload: array<string, string>}|null
     */
    private function routeLink(int $mainId, int $userId, array $event, string $route, array $refs): ?array
    {
        $created = $refs['created'] ?? '';
        $contact = $refs['contactId'] ?? $refs['contact_id'] ?? '';

        // Daily Call: Call Report messages and threads.
        if (preg_match('#^daily-call-monitoring/customers/\{contactId\}/sales-report-messages(/\{messageId\})?$#', $route) === 1) {
            return self::callReport($contact, $refs['messageId'] ?? $created);
        }
        if (str_starts_with($route, 'daily-call-monitoring/customers/{contactId}/sales-report-conversation')) {
            return self::callReport($contact, '');
        }
        if (preg_match('#^daily-call-monitoring/call-report-threads/\{threadId\}#', $route) === 1) {
            $threadId = $refs['threadId'] ?? '';
            $message = $created !== '' ? $created : 'report:' . $threadId;
            return self::callReport($this->lookup('thread_contact', $threadId), $message);
        }
        if ($route === 'daily-call-monitoring/sales-report-conversations/read-all'
            || $route === 'daily-call-monitoring/incident-reports/read-all') {
            return self::dailyCall(['workspace' => 'customers']);
        }

        // Daily Call: incident reports.
        if ($route === 'daily-call-monitoring/incident-reports') {
            return self::customerTab($contact, 'incident', $created !== '' ? $created : ($refs['id'] ?? ''));
        }
        if (preg_match('#^daily-call-monitoring/incident-reports/\{reportId\}#', $route) === 1) {
            $reportId = $refs['reportId'] ?? '';
            return self::customerTab($this->lookup('incident_contact', $reportId), 'incident', $reportId);
        }
        if ($route === 'daily-call-monitoring/customers/{contactId}/incident-reports/read') {
            return self::customerTab($contact, 'incident', '');
        }

        // Daily Call: status logs, bookmark, prospects, playbook, scripts, approvals.
        if ($route === 'daily-call-monitoring/customer-logs') {
            return self::customerTab($contact, 'overview', '');
        }
        if ($route === 'daily-call-monitoring/call-bookmark') {
            // The bookmark marks the customer the staff member stopped at.
            return $contact !== '' ? self::customerTab($contact, 'overview', '') : self::dailyCall(['workspace' => 'customers']);
        }
        if (str_starts_with($route, 'daily-call-monitoring/call-playbook/subjects')) {
            return $this->playbook('subjectId', $refs['subjectId'] ?? $created);
        }
        if (str_starts_with($route, 'daily-call-monitoring/call-playbook/folders')) {
            return $this->playbook('folderId', $refs['folderId'] ?? $created);
        }
        if (str_starts_with($route, 'daily-call-monitoring/call-playbook/attachment-uploads')) {
            return $this->playbook('subjectId', $refs['subject_id'] ?? $refs['subjectId'] ?? '');
        }
        if ($route === 'daily-call-monitoring/call-scripts') {
            return self::dailyCall(['workspace' => 'scripts']);
        }
        if (str_starts_with($route, 'customer-workflows/{contactId}/requests')) {
            $requestId = $refs['requestId'] ?? $created;
            return self::dailyCall(array_filter(['workspace' => 'approvals', 'requestId' => $requestId]));
        }
        if (str_starts_with($route, 'duplicate-requests/{id}')) {
            return self::dailyCall(array_filter(['workspace' => 'approvals', 'requestId' => $refs['id'] ?? '']));
        }

        // Daily Collection Entry: the report, and the exact payment line.
        if ($route === 'collections') {
            return self::collection($created, '');
        }
        if ($route === 'collections/{collectionRefno}/payments') {
            return self::collection($refs['collectionRefno'] ?? '', $created);
        }
        if (str_starts_with($route, 'collections/{collectionRefno}')) {
            $line = self::paymentLineFromDetail((string) ($event['detail'] ?? ''));
            return self::collection($refs['collectionRefno'] ?? '', $line);
        }
        if (str_starts_with($route, 'collection-items/{itemId}')) {
            $itemId = $refs['itemId'] ?? '';
            $collectionRefNo = $this->lookup('payment_collection', $itemId);
            if ($collectionRefNo === '') {
                // The payment line was deleted: open its report (the entry keeps the DCR number).
                return self::collection($this->lookup('collection_by_no', trim((string) ($event['refno'] ?? ''))), '');
            }
            return self::collection($collectionRefNo, $itemId);
        }

        // Customer Database.
        if ($route === 'customer-database') {
            return self::customerDatabase($created, 'profile');
        }
        if (preg_match('#^customer-database/\{sessionId\}#', $route) === 1) {
            return self::customerDatabase($refs['sessionId'] ?? '', 'profile');
        }
        if (str_starts_with($route, 'customer-merges/')) {
            $survivor = $refs['survivor_session_id'] ?? $refs['keep_session_id'] ?? '';
            return $survivor !== '' ? self::customerDatabase($survivor, 'profile') : null;
        }

        // Product Database, Payment Terms, automatic backup.
        if ($route === 'products') {
            return self::product($created);
        }
        if (preg_match('#^products/\{productSession\}#', $route) === 1) {
            return self::product($refs['productSession'] ?? '');
        }
        if (str_starts_with($route, 'payment-terms')) {
            return $this->paymentTerm($refs['termId'] ?? $created, (string) ($event['action'] ?? ''));
        }
        if (str_starts_with($route, 'server-maintenance/automatic-backup')) {
            return ['tab' => self::SERVER_MAINTENANCE, 'payload' => ['section' => 'automatic-backup']];
        }

        return null;
    }

    /**
     * Entries saved before routes were recorded: place them from refno/detail.
     *
     * @param array<string, mixed> $event
     * @return array{tab: string, payload: array<string, string>}|null
     */
    private function legacyLink(int $mainId, int $userId, array $event): ?array
    {
        $page = strtolower(trim((string) ($event['page'] ?? '')));
        $action = strtolower(trim((string) ($event['action'] ?? '')));
        $refno = trim((string) ($event['refno'] ?? ''));
        $detail = (string) ($event['detail'] ?? '');
        $at = (string) ($event['at'] ?? '');

        if ($page === 'daily call monitoring dashboard') {
            if ($action === 'add customers sales report messages') {
                return self::callReport($refno, $this->matchMessage($userId, $refno, $at));
            }
            if (str_contains($action, 'sales report conversations read') || str_contains($action, 'incident reports read all')) {
                return self::dailyCall(['workspace' => 'customers']);
            }
            if ($action === 'update customers incident reports read') {
                return self::customerTab($refno, 'incident', '');
            }
            if ($action === 'add incident reports' || str_starts_with($action, 'update incident reports')) {
                return self::customerTab($this->lookup('incident_contact', $refno), 'incident', $refno);
            }
            if ($action === 'add customer logs') {
                return self::customerTab($this->lookup('log_contact', $refno), 'overview', '');
            }
            if ($action === 'verify prospect' || str_starts_with($action, 'reject prospect')) {
                // Older rows keep the company name; newer ones the customer's ID.
                return self::customerTab($this->customerByName($userId, $refno, $action, $at), 'overview', '');
            }
            if ($action === 'update call bookmark') {
                return self::dailyCall(['workspace' => 'customers']);
            }
            if (str_contains($action, 'call playbook subjects')) {
                return $this->playbook('subjectId', $refno);
            }
            if (str_contains($action, 'call playbook folders')) {
                return $this->playbook('folderId', $refno);
            }
            if (str_contains($action, 'call playbook')) {
                return $this->playbook('subjectId', '');
            }
            if ($action === 'update call scripts') {
                return self::dailyCall(['workspace' => 'scripts']);
            }

            return null;
        }

        if ($page === 'daily collection entry') {
            if ($refno === '' || $action === 'delete collection report') {
                return null;
            }
            // Older rows keep the report number (DCR-…); the page opens by its refno.
            $refno = $this->lookup('collection_by_no', $refno) ?: $refno;
            $line = self::paymentLineFromDetail($detail);
            if ($line === '' && $action === 'add collection payment') {
                $line = $this->matchPayment($userId, $refno, $at);
            }
            return self::collection($refno, $line);
        }

        if ($page === 'product database' && $refno !== '') {
            // Older rows keep the item code; the page opens by the product's ID.
            return self::product($this->lookup('product_by_code', $refno));
        }
        if ($page === 'customer database' && $refno !== '' && $action !== 'delete') {
            // Older rows keep the company name; the page opens by the customer's ID.
            return self::customerDatabase($this->customerByName($userId, $refno, $action, $at), 'profile');
        }
        if ($page === 'customer merge' && preg_match('/survivor=(\S+)/', $detail, $m) === 1) {
            return self::customerDatabase($m[1], 'profile');
        }
        if ($page === 'customer requests' && $refno !== '') {
            return self::dailyCall(['workspace' => 'approvals', 'requestId' => $refno]);
        }
        if ($page === 'payment terms' && $refno !== '') {
            return $this->paymentTerm($refno, $action);
        }
        if ($page === 'server maintenance' && str_contains($action, 'automatic backup')) {
            return ['tab' => self::SERVER_MAINTENANCE, 'payload' => ['section' => 'automatic-backup']];
        }

        return null;
    }

    /**
     * Records the staff member opened (request log): the same place as saving it.
     *
     * @return array{tab: string, payload: array<string, string>}|null
     */
    private function viewLink(string $route, string $ref): ?array
    {
        if ($ref === '') {
            return null;
        }
        return match (true) {
            str_starts_with($route, 'daily-call-monitoring/customers/{contactId}/sales-report') => self::callReport($ref, ''),
            str_starts_with($route, 'daily-call-monitoring/customers/{contactId}/incident-reports') => self::customerTab($ref, 'incident', ''),
            str_starts_with($route, 'daily-call-monitoring/customers/{contactId}/sales-reports') => self::customerTab($ref, 'sales', ''),
            str_starts_with($route, 'daily-call-monitoring/customers/{contactId}') => self::customerTab($ref, 'overview', ''),
            str_starts_with($route, 'customers/{sessionId}/ledger') => self::customerDatabase($ref, 'financials'),
            str_starts_with($route, 'customer-database/{sessionId}') => self::customerDatabase($ref, ''),
            str_starts_with($route, 'collections/{collectionRefno}') => self::collection($ref, ''),
            default => null,
        };
    }

    /**
     * A call: the customer's Call Report, at the report filed for that call.
     *
     * @param array<string, mixed> $event
     * @param array<string, string> $refs
     * @return array{tab: string, payload: array<string, string>}|null
     */
    private function callLink(int $mainId, int $userId, array $event, array $refs): ?array
    {
        $contact = $refs['customer'] ?? '';
        if ($contact === '') {
            return null;
        }
        $thread = $this->matchCallThread($mainId, $userId, $contact, (string) ($event['at'] ?? ''));

        return self::callReport($contact, $thread !== '' ? 'report:' . $thread : '');
    }

    // ---- destinations -------------------------------------------------------

    /** @return array{tab: string, payload: array<string, string>}|null */
    private static function callReport(string $contactId, string $messageId): ?array
    {
        if ($contactId === '') {
            return null;
        }
        return self::dailyCall(array_filter([
            'contactId' => $contactId,
            'detailTab' => 'sales-report',
            'activityRef' => $messageId,
        ]));
    }

    /** @return array{tab: string, payload: array<string, string>}|null */
    private static function customerTab(string $contactId, string $tab, string $focusId): ?array
    {
        if ($contactId === '') {
            return null;
        }
        return self::dailyCall(array_filter(['contactId' => $contactId, 'detailTab' => $tab, 'focusId' => $focusId]));
    }

    /**
     * Q&A Training at that subject or folder; none once it has been deleted.
     *
     * @return array{tab: string, payload: array<string, string>}|null
     */
    private function playbook(string $key, string $id): ?array
    {
        if ($id !== '' && !isset($this->livePlaybook($key)[$id])) {
            return null;
        }
        return self::dailyCall(array_filter(['workspace' => 'training', $key => $id]));
    }

    /** @param array<string, mixed> $event */
    private static function isDocumentEvent(array $event): bool
    {
        $kind = (string) ($event['kind'] ?? '');
        $page = strtolower(trim((string) ($event['page'] ?? '')));

        return ($kind === 'action' || $kind === 'view') && isset(self::DOCUMENTS[$page])
            && trim((string) ($event['refno'] ?? '')) !== '';
    }

    /**
     * The exact document: by its ID when the entry kept it, else by number —
     * the one saved at that moment when the number repeats, else the latest
     * saved before the entry. Deleted documents and deletions have no link.
     *
     * @param array<string, mixed> $event
     * @return array{tab: string, payload: array<string, string>}|null
     */
    private function documentLink(array $event): ?array
    {
        $page = strtolower(trim((string) ($event['page'] ?? '')));
        $action = strtolower(trim((string) ($event['action'] ?? '')));
        if (str_starts_with($action, 'delete')) {
            return null;
        }
        [, , , , , , $tab, $key] = self::DOCUMENTS[$page];
        $ref = trim((string) ($event['refno'] ?? ''));
        $matches = $this->documents[self::documentKey($page, $ref)] ?? [];
        $byId = array_values(array_filter($matches, static fn (array $row): bool => $row['id'] === $ref));
        $id = $byId !== [] ? $ref : $this->pickDocument($matches, (string) ($event['at'] ?? ''));

        return $id === '' ? null : ['tab' => $tab, 'payload' => [$key => $id]];
    }

    /** @param list<array{id: string, at: string, lid: int}> $matches */
    private function pickDocument(array $matches, string $at): string
    {
        if ($matches === []) {
            return '';
        }
        if (count($matches) === 1 || strlen($at) < 16) {
            usort($matches, static fn (array $a, array $b): int => $b['lid'] <=> $a['lid']);
            return $matches[0]['id'];
        }
        $eventTime = strtotime($at) ?: 0;
        $closest = null;
        $closestGap = PHP_INT_MAX;
        $latestBefore = null;
        foreach ($matches as $row) {
            $time = $row['at'] !== '' ? (strtotime($row['at']) ?: 0) : 0;
            $gap = abs($time - $eventTime);
            if ($time > 0 && $gap <= 180 && $gap < $closestGap) {
                $closest = $row;
                $closestGap = $gap;
            }
            if ($time > 0 && $time <= $eventTime + 180 && ($latestBefore === null || $time > (strtotime($latestBefore['at']) ?: 0))) {
                $latestBefore = $row;
            }
        }
        if ($closest !== null) {
            return $closest['id'];
        }
        if ($latestBefore !== null) {
            return $latestBefore['id'];
        }
        usort($matches, static fn (array $a, array $b): int => $b['lid'] <=> $a['lid']);

        return $matches[0]['id'];
    }

    private static function documentKey(string $page, string $ref): string
    {
        return $page . '|' . strtolower($ref);
    }

    /** Loads the documents the events name, one query per page. */
    private function prefetchDocuments(int $mainId, array $events): void
    {
        $refsByPage = [];
        foreach ($events as $event) {
            if (self::isDocumentEvent($event)) {
                $page = strtolower(trim((string) $event['page']));
                $refsByPage[$page][] = trim((string) $event['refno']);
            }
        }
        foreach ($refsByPage as $page => $refs) {
            [$table, $numberColumn, $idColumn, $mainColumn, $timeColumn, $extra] = self::DOCUMENTS[$page];
            $refs = array_values(array_unique($refs));
            $marks = implode(',', array_fill(0, count($refs), '?'));
            $where = ["($numberColumn IN ($marks) OR $idColumn IN ($marks))"];
            $params = array_merge($refs, $refs);
            if ($mainColumn !== null) {
                $where[] = "$mainColumn = ?";
                $params[] = $mainId;
            }
            if ($extra !== '') {
                $where[] = $extra;
            }
            $time = $timeColumn !== null ? "COALESCE($timeColumn, '')" : "''";
            try {
                $stmt = $this->pdo->prepare(
                    "SELECT $numberColumn, $idColumn, $time, lid FROM $table WHERE " . implode(' AND ', $where)
                );
                $stmt->execute($params);
                foreach ($stmt->fetchAll(PDO::FETCH_NUM) as [$number, $id, $at, $lid]) {
                    $row = ['id' => trim((string) $id), 'at' => (string) $at, 'lid' => (int) $lid];
                    if ($row['id'] === '') {
                        continue;
                    }
                    $this->documents[self::documentKey($page, trim((string) $number))][] = $row;
                    $this->documents[self::documentKey($page, $row['id'])][] = $row;
                }
            } catch (Throwable) {
                // A missing table only means fewer exact links.
            }
        }
    }

    /** @var array<string, true>|null payment term IDs that still exist */
    private ?array $termIds = null;

    /**
     * Payment Terms at that term; none once it was deleted (or for the deletion).
     *
     * @return array{tab: string, payload: array<string, string>}|null
     */
    private function paymentTerm(string $termId, string $action): ?array
    {
        if (str_starts_with(strtolower(trim($action)), 'delete')) {
            return null;
        }
        if ($termId === '') {
            return ['tab' => self::PAYMENT_TERMS, 'payload' => []];
        }
        if ($this->termIds === null) {
            $this->termIds = [];
            try {
                $stmt = $this->pdo->prepare('SELECT CAST(lid AS CHAR) FROM tblterms WHERE lmainid = ?');
                $stmt->execute([$this->playbookMainId]);
                foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
                    $this->termIds[(string) $id] = true;
                }
            } catch (Throwable) {
                // A missing table only means fewer exact links.
            }
        }

        return isset($this->termIds[$termId]) ? ['tab' => self::PAYMENT_TERMS, 'payload' => ['focusId' => $termId]] : null;
    }

    /** @var array<string, array<string, true>> subjectId|folderId => IDs not deleted */
    private array $playbookIds = [];

    private int $playbookMainId = 0;

    /** @return array<string, true> */
    private function livePlaybook(string $key): array
    {
        if (!isset($this->playbookIds[$key])) {
            $this->playbookIds[$key] = [];
            $table = $key === 'folderId' ? 'daily_call_qa_folders' : 'daily_call_qa_subjects';
            try {
                $stmt = $this->pdo->prepare("SELECT CAST(id AS CHAR) FROM $table WHERE main_id = ? AND deleted_at IS NULL");
                $stmt->execute([$this->playbookMainId]);
                foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
                    $this->playbookIds[$key][(string) $id] = true;
                }
            } catch (Throwable) {
                // A missing table only means fewer exact links.
            }
        }

        return $this->playbookIds[$key];
    }

    /**
     * @param array<string, string> $payload
     * @return array{tab: string, payload: array<string, string>}
     */
    private static function dailyCall(array $payload): array
    {
        return ['tab' => self::DAILY_CALL, 'payload' => $payload];
    }

    /** @return array{tab: string, payload: array<string, string>}|null */
    private static function collection(string $collectionRefNo, string $paymentLineId): ?array
    {
        if ($collectionRefNo === '') {
            return null;
        }
        return ['tab' => self::COLLECTION, 'payload' => array_filter(['collectionRefNo' => $collectionRefNo, 'focusId' => $paymentLineId])];
    }

    /** @return array{tab: string, payload: array<string, string>}|null */
    private static function customerDatabase(string $contactId, string $detailTab): ?array
    {
        if ($contactId === '') {
            return null;
        }
        return ['tab' => self::CUSTOMER_DATABASE, 'payload' => array_filter(['contactId' => $contactId, 'detailTab' => $detailTab])];
    }

    /** @return array{tab: string, payload: array<string, string>}|null */
    private static function product(string $productId): ?array
    {
        return $productId === '' ? null : ['tab' => self::PRODUCT, 'payload' => ['productId' => $productId]];
    }

    // ---- lookups --------------------------------------------------------------

    /** Loads every lookup the events need with one query per kind. */
    private function prefetch(int $mainId, int $userId, array $events): void
    {
        $this->playbookMainId = $mainId;
        $this->playbookIds = [];
        $this->documents = [];
        $this->termIds = null;
        $this->prefetchDocuments($mainId, $events);
        $want = [
            'thread_contact' => [], 'incident_contact' => [], 'log_contact' => [], 'payment_collection' => [],
            'collection_by_no' => [], 'product_by_code' => [],
        ];
        $customerNames = [];
        foreach ($events as $event) {
            $refs = self::decodeRefs($event['target_refs'] ?? '');
            $route = self::stripVersion((string) ($event['target_route'] ?? ''));
            $page = strtolower(trim((string) ($event['page'] ?? '')));
            $action = strtolower(trim((string) ($event['action'] ?? '')));
            $refno = trim((string) ($event['refno'] ?? ''));
            if (isset($refs['threadId'])) {
                $want['thread_contact'][] = $refs['threadId'];
            }
            if (isset($refs['reportId'])) {
                $want['incident_contact'][] = $refs['reportId'];
            }
            if (isset($refs['itemId']) && str_starts_with($route, 'collection-items/')) {
                $want['payment_collection'][] = $refs['itemId'];
            }
            if (($route === '' || str_starts_with($route, 'collection-items/')) && $page === 'daily collection entry' && $refno !== '') {
                $want['collection_by_no'][] = $refno;
            }
            if ($route === '' && $page === 'product database' && $refno !== '') {
                $want['product_by_code'][] = $refno;
            }
            if ($route === '' && $refno !== '' && ($page === 'customer database'
                || ($page === 'daily call monitoring dashboard' && ($action === 'verify prospect' || str_starts_with($action, 'reject prospect'))))) {
                $customerNames[] = $refno;
            }
            if ($route === '' && $page === 'daily call monitoring dashboard' && $refno !== '') {
                if ($action === 'add incident reports' || str_starts_with($action, 'update incident reports')) {
                    $want['incident_contact'][] = $refno;
                } elseif ($action === 'add customer logs') {
                    $want['log_contact'][] = $refno;
                }
            }
        }

        $queries = [
            'thread_contact' => 'SELECT CAST(id AS CHAR), contact_id FROM call_report_threads WHERE main_id = ? AND id IN (%s)',
            'incident_contact' => 'SELECT id, contact_id FROM incident_reports WHERE main_id = ? AND id IN (%s)',
            'log_contact' => 'SELECT CAST(lid AS CHAR), lcustomer_id FROM tblcustomer_logs WHERE lmain_id = ? AND lid IN (%s)',
            'payment_collection' => 'SELECT CAST(lid AS CHAR), lrefno FROM tblcollection_item WHERE lmainid = ? AND lid IN (%s)',
            'collection_by_no' => 'SELECT lcolection_no, lrefno FROM tblcollection WHERE lmain_id = ? AND lcolection_no IN (%s)',
            // Matches the item code, or the product ID itself (image updates keep the ID).
            'product_by_code' => 'SELECT litemcode, lsession FROM tblinventory_item WHERE lmain_id = ? AND litemcode IN (%1$s)
                                  UNION ALL SELECT lsession, lsession FROM tblinventory_item WHERE lmain_id = ? AND lsession IN (%1$s)',
        ];
        $this->prefetchCustomers($mainId, $customerNames);
        foreach ($want as $kind => $ids) {
            $ids = array_values(array_unique(array_filter(array_map('strval', $ids), static fn (string $id): bool => $id !== '')));
            $this->cache[$kind] ??= [];
            if ($ids === []) {
                continue;
            }
            try {
                $stmt = $this->pdo->prepare(sprintf($queries[$kind], implode(',', array_fill(0, count($ids), '?'))));
                $params = array_merge([$mainId], $ids);
                $stmt->execute($kind === 'product_by_code' ? array_merge($params, $params) : $params);
                foreach ($stmt->fetchAll(PDO::FETCH_NUM) as [$id, $value]) {
                    $this->cache[$kind][(string) $id] = trim((string) $value);
                }
            } catch (Throwable) {
                // A missing table only means fewer exact links.
            }
        }
    }

    /** @var array<string, list<array{id: string, by: int, at: string}>> company name or ID => live customers */
    private array $customers = [];

    /** @param list<string> $names */
    private function prefetchCustomers(int $mainId, array $names): void
    {
        $names = array_values(array_unique(array_filter($names, static fn (string $name): bool => $name !== '')));
        if ($names === []) {
            return;
        }
        $marks = implode(',', array_fill(0, count($names), '?'));
        try {
            $stmt = $this->pdo->prepare(
                "SELECT lcompany, lsessionid, COALESCE(lencoded_by, 0), COALESCE(ldatetime, '')
                   FROM tblpatient
                  WHERE lmain_id = ? AND COALESCE(ldeleted, 0) = 0 AND (lcompany IN ($marks) OR lsessionid IN ($marks))"
            );
            $stmt->execute(array_merge([$mainId], $names, $names));
            foreach ($stmt->fetchAll(PDO::FETCH_NUM) as [$company, $session, $by, $at]) {
                $row = ['id' => trim((string) $session), 'by' => (int) $by, 'at' => (string) $at];
                $this->customers[trim((string) $session)][] = $row;
                $this->customers[trim((string) $company)][] = $row;
            }
        } catch (Throwable) {
            // A missing table only means fewer exact links.
        }
    }

    /**
     * The customer an older Customer Database row names. A name several
     * customers share resolves only for the one this staff member created at
     * that minute; otherwise the entry stays unlinked rather than guessing.
     */
    private function customerByName(int $userId, string $ref, string $action, string $at): string
    {
        $matches = $this->customers[$ref] ?? [];
        $ids = array_values(array_unique(array_column($matches, 'id')));
        if (count($ids) === 1) {
            return $ids[0];
        }
        if ($ids === [] || !str_starts_with($action, 'create') || strlen($at) < 16) {
            return '';
        }
        $from = self::shift($at, -60);
        $to = self::shift($at, 60);
        $mine = array_filter($matches, static fn (array $row): bool => $row['by'] === $userId);
        $atMinute = array_values(array_unique(array_column(array_filter(
            $mine,
            static fn (array $row): bool => $row['at'] >= $from && $row['at'] <= $to
        ), 'id')));
        if (count($atMinute) === 1) {
            return $atMinute[0];
        }
        // Saved times can differ from the log; the only one this staff member created still identifies it.
        $created = array_values(array_unique(array_column($mine, 'id')));

        return $atMinute === [] && count($created) === 1 ? $created[0] : '';
    }

    private function lookup(string $kind, string $id): string
    {
        return $id === '' ? '' : ($this->cache[$kind][$id] ?? '');
    }

    /** The Call Report message this staff member posted to the customer at that minute. */
    private function matchMessage(int $userId, string $contactId, string $at): string
    {
        if ($contactId === '' || strlen($at) < 16) {
            return '';
        }
        return $this->firstUnused('message', $this->column(
            'SELECT CAST(m.id AS CHAR) FROM call_report_messages m
               JOIN call_report_threads t ON t.id = m.thread_id
              WHERE t.contact_id = ? AND m.sender_user_id = ?
                AND m.created_at BETWEEN ? AND ?
              ORDER BY m.created_at, m.id',
            [$contactId, $userId, self::shift($at, -60), self::shift($at, 60)]
        ));
    }

    /** The payment line this staff member added to the collection at that minute. */
    private function matchPayment(int $userId, string $collectionRefNo, string $at): string
    {
        if (strlen($at) < 16) {
            return '';
        }
        return $this->firstUnused('payment', $this->column(
            'SELECT CAST(lid AS CHAR) FROM tblcollection_item
              WHERE lrefno = ? AND luserid = ? AND ldatetime BETWEEN ? AND ?
              ORDER BY ldatetime, lid',
            [$collectionRefNo, $userId, self::shift($at, -60), self::shift($at, 60)]
        ));
    }

    /** @var array<string, array<string, true>> sub-records already given to an earlier entry */
    private array $used = [];

    /**
     * Two entries in the same minute (two payments added) each get their own
     * record, in order, rather than both pointing at the first.
     *
     * @param list<string> $candidates
     */
    private function firstUnused(string $kind, array $candidates): string
    {
        foreach ($candidates as $id) {
            if (!isset($this->used[$kind][$id])) {
                $this->used[$kind][$id] = true;
                return $id;
            }
        }

        return $candidates[0] ?? '';
    }

    /** The Call Report thread this staff member filed for a call to that customer. */
    private function matchCallThread(int $mainId, int $userId, string $contactId, string $at): string
    {
        if (strlen($at) < 16) {
            return '';
        }
        return $this->first(
            'SELECT CAST(id AS CHAR) FROM call_report_threads
              WHERE main_id = ? AND contact_id = ? AND agent_user_id = ?
                AND created_at BETWEEN ? AND ?
              ORDER BY created_at LIMIT 1',
            [$mainId, $contactId, $userId, self::shift($at, -120), self::shift($at, 3600)]
        );
    }

    /** @param list<string|int> $params */
    private function first(string $sql, array $params): string
    {
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            $value = $stmt->fetchColumn();
            return $value === false || $value === null ? '' : trim((string) $value);
        } catch (Throwable) {
            return '';
        }
    }

    /**
     * @param list<string|int> $params
     * @return list<string>
     */
    private function column(string $sql, array $params): array
    {
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        } catch (Throwable) {
            return [];
        }
    }

    // ---- helpers ----------------------------------------------------------------

    private static function shift(string $at, int $seconds): string
    {
        $time = strtotime($at);
        return $time === false ? $at : date('Y-m-d H:i:s', $time + $seconds);
    }

    public static function paymentLineFromDetail(string $detail): string
    {
        return preg_match('/Payment line (\d+)/i', $detail, $m) === 1 ? $m[1] : '';
    }

    private static function stripVersion(string $route): string
    {
        return ltrim((string) preg_replace('#^/?api/v\d+/#', '', $route), '/');
    }

    /** @return array<string, string> */
    private static function decodeRefs(mixed $refs): array
    {
        if (is_array($refs)) {
            return array_map('strval', $refs);
        }
        $decoded = json_decode((string) $refs, true);
        if (!is_array($decoded)) {
            return [];
        }
        $out = [];
        foreach ($decoded as $key => $value) {
            if (is_scalar($value) && trim((string) $value) !== '') {
                $out[(string) $key] = trim((string) $value);
            }
        }

        return $out;
    }
}
