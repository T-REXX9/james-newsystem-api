<?php

declare(strict_types=1);

namespace App\Support;

use App\Database;
use App\Repositories\ReferralDiscountRepository;
use App\Repositories\VipDocumentDiscountRepository;
use PDO;
use RuntimeException;

/**
 * Accountability for discounts: who gave, changed or removed one, on which
 * order, how much, and why.
 *
 * Usage, inside the caller's transaction:
 *   $trail = (new DiscountTrail($db, $mainId, $userId))->watch('sales_order', $refno);
 *   ... save the order ...
 *   $trail->close();   // before commit
 *
 * watch() photographs the discounts of the whole deal (Sales Inquiry, Sales
 * Order, Order Slip, Invoice). close() compares and writes one audit entry plus
 * one line in the order's "Discount remarks" per difference, or nothing when no
 * discount changed. Any failure throws, so the discount rolls back with it.
 */
final class DiscountTrail
{
    private const DOCUMENTS = [
        'sales_inquiry' => [
            'table' => 'tblinquiry', 'page' => 'Sales Inquiry', 'number' => 'linqno', 'cancelled' => 'IsCancel', 'status' => 'lsubmitstat',
            'items' => 'tblinquiry_item', 'link' => 'linq_refno', 'code' => 'litem_code',
            'product' => "COALESCE(NULLIF(i.litem_refno, ''), i.litem_id, '')",
        ],
        'sales_order' => [
            'table' => 'tbltransaction', 'page' => 'Sales Order', 'number' => 'lsaleno', 'cancelled' => 'lcancel', 'status' => 'lsubmitstat',
            'items' => 'tbltransaction_item', 'link' => 'lrefno', 'code' => 'litemcode',
            'product' => "COALESCE(NULLIF(i.linv_refno, ''), NULLIF(i.litem_refno, ''), i.litemid, '')",
        ],
        'order_slip' => [
            'table' => 'tbldelivery_receipt', 'page' => 'Order Slip', 'number' => 'linvoice_no', 'cancelled' => 'lcancel', 'status' => 'lstatus',
            'items' => 'tbldelivery_receipt_items', 'link' => 'lor_refno', 'code' => 'litemcode',
            'product' => "COALESCE(NULLIF(i.linv_refno, ''), NULLIF(i.litem_refno, ''), i.litemid, '')",
        ],
        'invoice' => [
            'table' => 'tblinvoice_list', 'page' => 'Invoice', 'number' => 'linvoice_no', 'cancelled' => 'lcancel_invoice', 'status' => 'lstatus',
            'items' => 'tblinvoice_itemrec', 'link' => 'linvoice_refno', 'code' => 'litemcode',
            'product' => "COALESCE(NULLIF(i.linv_refno, ''), NULLIF(i.litem_refno, ''), i.litemid, '')",
        ],
    ];
    private const NO_REASON = 'no reason given';

    private static bool $columnsReady = false;

    /** @var array<string, array{0:string,1:string}> Watched starting points. */
    private array $roots = [];
    /** @var array<string, array<string, mixed>> Document state before the save. */
    private array $before = [];
    /** @var array<string, string> New document key => key it was copied from. */
    private array $copiedFrom = [];
    /** @var list<string> Discount kinds the user set in this request (vip, referral). */
    private array $staffSet = [];
    private readonly string $now;

    public function __construct(
        private readonly Database $db,
        private readonly int $mainId,
        private readonly int $userId = 0
    ) {
        $this->now = date('Y-m-d H:i:s');
    }

    // ------------------------------------------------------------------
    // Storage
    // ------------------------------------------------------------------

    /** Migration 104 adds the column; this covers databases that skipped it. Call before a transaction. */
    public static function ensureColumns(Database $db): void
    {
        if (self::$columnsReady) {
            return;
        }
        $pdo = $db->pdo();
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            return;
        }
        $tables = array_column(self::DOCUMENTS, 'table');
        $marks = implode(', ', array_fill(0, count($tables), '?'));
        $stmt = $pdo->prepare(
            "SELECT TABLE_NAME FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'ldiscount_remarks' AND TABLE_NAME IN ({$marks})"
        );
        $stmt->execute($tables);
        $missing = array_diff($tables, array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
        if ($missing !== []) {
            if ($pdo->inTransaction()) {
                throw new RuntimeException('Discount remarks storage is missing; apply the API database migrations before saving orders.');
            }
            foreach ($missing as $table) {
                $pdo->exec("ALTER TABLE {$table} ADD COLUMN ldiscount_remarks MEDIUMTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL");
            }
        }
        self::$columnsReady = true;
    }

    /**
     * The read-only "Discount remarks" of one order, for the signed-in order
     * screens only. Never return this from a print, export or public endpoint.
     */
    public static function remarksOf(Database $db, int $mainId, string $type, string $refno): string
    {
        if ($db->pdo()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            return '';
        }
        if (!$db->pdo()->inTransaction()) {
            self::ensureColumns($db);
        }
        $stmt = $db->pdo()->prepare(
            'SELECT ldiscount_remarks FROM ' . self::DOCUMENTS[$type]['table'] . ' WHERE lmain_id = :main_id AND lrefno = :refno LIMIT 1'
        );
        $stmt->execute(['main_id' => (string) $mainId, 'refno' => $refno]);
        return (string) ($stmt->fetchColumn() ?: '');
    }

    // ------------------------------------------------------------------
    // Orders
    // ------------------------------------------------------------------

    public function watch(string $type, string $refno): self
    {
        $refno = trim($refno);
        if ($refno === '') {
            return $this;
        }
        $this->roots[$type . ':' . $refno] = [$type, $refno];
        foreach ($this->family($type, $refno) as $key => [$docType, $docRefno]) {
            if (!isset($this->before[$key])) {
                $state = $this->state($docType, $docRefno);
                if ($state !== null) {
                    $this->before[$key] = $state;
                }
            }
        }
        return $this;
    }

    /** The new document starts from another one's discounts and history. */
    public function copiedFrom(string $newType, string $newRefno, string $sourceType, string $sourceRefno): self
    {
        $this->copiedFrom[$newType . ':' . $newRefno] = $sourceType . ':' . $sourceRefno;
        return $this;
    }

    /** Which discounts this request set by hand. Everything else VIP/referral is automatic. */
    public function setByStaff(string ...$kinds): self
    {
        $this->staffSet = array_values(array_unique([...$this->staffSet, ...$kinds]));
        return $this;
    }

    public function close(string $reason = ''): void
    {
        $keys = [];
        foreach ($this->roots as [$type, $refno]) {
            $keys += $this->family($type, $refno);
        }
        foreach ($this->before as $key => $state) {
            $keys[$key] ??= [$state['type'], $state['refno']];
        }
        // Inquiry first, then Sales Order, then the final documents, so history flows down.
        $order = array_flip(array_keys(self::DOCUMENTS));
        uasort($keys, static fn(array $a, array $b): int => $order[$a[0]] <=> $order[$b[0]]);

        $after = [];
        $removedLines = [];
        foreach ($keys as $key => [$type, $refno]) {
            $after[$key] = $this->state($type, $refno);
            if ($after[$key] === null && isset($this->before[$key]) && $this->before[$key]['parent'] !== '') {
                // Unposting deletes the slip/invoice: its history goes back to the Sales Order.
                $parent = $this->before[$key]['parent'];
                $removedLines[$parent] = self::merge($removedLines[$parent] ?? [], $this->before[$key]['lines']);
                if (self::hasDiscount($this->before[$key])) {
                    $removedLines[$parent][] = $this->line(
                        "{$this->before[$key]['page']} {$this->before[$key]['number']} unposted, its discount no longer counts: " . self::summary($this->before[$key]),
                        'Reason: ' . self::reasonText($reason)
                    );
                }
            }
        }

        $newLines = [];
        foreach ($keys as $key => $_) {
            $was = $this->before[$key] ?? null;
            $is = $after[$key];
            if ($is === null) {
                if ($was !== null && self::hasDiscount($was)) {
                    $this->auditSummary($was, 'Discount Unposted', self::summary($was), 'None: document unposted', $reason);
                }
                continue;
            }

            $sourceKey = $this->copiedFrom[$key] ?? $is['parent'];
            $source = $sourceKey !== '' ? ($after[$sourceKey] ?? $this->before[$sourceKey] ?? null) : null;
            $isNew = $was === null;
            if ($isNew && !isset($this->roots[$key]) && !isset($this->before[$sourceKey])) {
                continue; // Reached through an older link, not part of this save.
            }
            $lines = $is['lines'];
            if ($isNew && $source !== null) {
                $lines = self::merge($lines, $source['lines']);
            }
            $lines = self::merge($lines, $removedLines[$key] ?? []);

            $own = [];
            foreach ($this->changes($isNew ? $source : $was, $is) as $change) {
                $own[] = $this->record($is, $change, $reason);
            }
            if ($isNew && $source !== null && self::hasDiscount($is)) {
                $this->auditSummary(
                    $is,
                    $is['posted'] ? 'Discount Posted' : 'Discount Carried Over',
                    self::summary($source),
                    self::summary($is),
                    $reason,
                    'From ' . $source['page'] . ' ' . $source['number'] . '. '
                );
            }
            if (!$isNew && $was['cancelled'] !== $is['cancelled'] && (self::hasDiscount($was) || self::hasDiscount($is))) {
                $verb = $is['cancelled'] ? 'Cancelled' : 'Restored';
                $this->auditSummary($is, 'Discount ' . $verb, self::summary($was), $is['cancelled'] ? 'None: order cancelled' : self::summary($is), $reason);
                $own[] = $this->line(
                    'Discount ' . strtolower($verb) . ' with the order: ' . self::summary($is),
                    'Reason: ' . self::reasonText($reason)
                );
            } elseif (!$isNew && $was['posted'] !== $is['posted'] && self::hasDiscount($is)) {
                $this->auditSummary(
                    $is,
                    $is['posted'] ? 'Discount Posted' : 'Discount Unposted',
                    $is['posted'] ? 'Not posted' : self::summary($was),
                    $is['posted'] ? self::summary($is) : 'Not posted',
                    $reason
                );
            }

            if ($isNew || $own !== []) {
                $lines = self::merge($lines, $newLines[$sourceKey] ?? []);
            }
            $newLines[$key] = self::merge($newLines[$sourceKey] ?? [], $own);
            $this->saveLines($is, self::merge($lines, $own));
        }
        $this->before = [];
    }

    // ------------------------------------------------------------------
    // Credits entered in Adjustment Entry
    // ------------------------------------------------------------------

    /**
     * Every Credit lowers what a customer owes, so all of them are recorded; the
     * ones worded as a discount also get a line on the order they name.
     *
     * @param array<string, mixed>|null $was tbladjustment row before
     * @param array<string, mixed>|null $is tbladjustment row after
     */
    public function credit(?array $was, ?array $is, string $verb): void
    {
        $tracked = static fn(?array $row): bool => $row !== null
            && (strcasecmp((string) ($row['ltype'] ?? ''), 'Credit') === 0 || self::namesDiscount($row));
        if (!$tracked($was) && !$tracked($is)) {
            return;
        }
        if ($verb === 'Changed') {
            $same = true;
            foreach (['ltype', 'lcustomerid', 'lremark'] as $field) {
                $same = $same && trim((string) ($was[$field] ?? '')) === trim((string) ($is[$field] ?? ''));
            }
            if ($same && abs((float) ($was['lamount'] ?? 0) - (float) ($is['lamount'] ?? 0)) < 0.005) {
                return;
            }
        }

        $row = $is ?? $was;
        $isDiscount = self::namesDiscount($was) || self::namesDiscount($is);
        $word = $isDiscount ? 'Discount' : 'Credit';
        $number = (string) ($row['lno'] ?? '');
        $old = self::creditText($was);
        $new = $verb === 'Removed' ? 'None: credit deleted' : self::creditText($is);
        $reason = self::reasonText((string) ($row['lremark'] ?? ''));

        $orders = $isDiscount && $is !== null ? $this->ordersNamedIn($is) : [];
        $formerOrders = $isDiscount && $was !== null ? $this->ordersNamedIn($was) : [];
        $named = $orders !== [] ? reset($orders) : ($verb === 'Removed' && $formerOrders !== [] ? reset($formerOrders) : null);
        $this->audit(
            'Adjustment Entry',
            $word . ' ' . $verb,
            $number,
            sprintf(
                '%s. %s credit %s%s. Reason: %s',
                (string) ($row['lcustomername'] ?? ''),
                $word,
                $number,
                $named !== null ? ', order ' . $named['number'] : ($isDiscount ? ', no exact order found in the remark' : ''),
                $reason
            ),
            $old,
            $new
        );

        if (!$isDiscount) {
            return;
        }
        $text = "Discount credit {$number} " . strtolower($verb) . ": {$old} to {$new}";
        foreach ($orders + $formerOrders as $key => $document) {
            $moved = $verb === 'Changed' && !isset($orders[$key]);
            $added = $verb === 'Changed' && !isset($formerOrders[$key]);
            $line = $this->line(
                $moved ? "Discount credit {$number} removed from this order: {$old}"
                    : ($added ? "Discount credit {$number} added: None to {$new}" : $text),
                'Reason: ' . $reason
            );
            $this->saveLines($document, self::merge($document['lines'], [$line]));
        }
    }

    /** @param array<string, mixed>|null $row */
    private static function namesDiscount(?array $row): bool
    {
        return $row !== null && stripos((string) ($row['lremark'] ?? ''), 'discount') !== false;
    }

    /** @param array<string, mixed>|null $row */
    private static function creditText(?array $row): string
    {
        if ($row === null) {
            return 'None';
        }
        $percent = preg_match('/(\d+(?:\.\d+)?)\s*%/', (string) ($row['lremark'] ?? ''), $match) === 1 ? $match[1] . '% ' : '';
        return $percent . self::peso((float) ($row['lamount'] ?? 0)) . ' ' . (string) ($row['ltype'] ?? '')
            . ' (' . (string) ($row['lstatus'] ?? 'Pending') . ')';
    }

    /**
     * The order a credit's remark names, plus the documents made from it. Only an
     * exact number belonging to the same customer counts; anything unclear returns none.
     *
     * @param array<string, mixed> $row
     * @return array<string, array<string, mixed>>
     */
    private function ordersNamedIn(array $row): array
    {
        $customerId = trim((string) ($row['lcustomerid'] ?? ''));
        preg_match_all('/(?<![A-Z0-9-])(?:INQ\d+-\d+|NSO-\d+|N-D\d+|TT?-\d+|D\d{3,})(?![A-Z0-9-])/i', (string) ($row['lremark'] ?? ''), $match);
        $numbers = array_values(array_unique(array_map('strtoupper', $match[0])));
        if ($customerId === '' || $numbers === []) {
            return [];
        }
        $found = [];
        foreach ($numbers as $number) {
            $hits = [];
            foreach (self::DOCUMENTS as $type => $doc) {
                $stmt = $this->db->pdo()->prepare(
                    "SELECT lrefno, COALESCE({$doc['cancelled']}, 0) AS cancelled FROM {$doc['table']}
                     WHERE lmain_id = :main_id AND {$doc['number']} = :number AND lcustomerid = :customer_id"
                );
                $stmt->execute(['main_id' => (string) $this->mainId, 'number' => $number, 'customer_id' => $customerId]);
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $hit) {
                    $hits[$type . ':' . $hit['lrefno']] = [$type, (string) $hit['lrefno'], (int) $hit['cancelled'] > 0];
                }
            }
            $active = array_filter($hits, static fn(array $hit): bool => !$hit[2]);
            $hits = $active !== [] ? $active : $hits;
            if (count($hits) !== 1) {
                return [];
            }
            $found += $hits;
        }
        [$type, $refno] = array_values($found)[0];
        $family = $this->family($type, $refno);
        if (array_diff_key($found, $family) !== []) {
            return []; // Names more than one order.
        }
        // The named order first, then any document made from it (never the ones before it).
        $rank = array_flip(array_keys(self::DOCUMENTS));
        $documents = [];
        foreach ($found + $family as $key => $document) {
            if (!isset($found[$key]) && $rank[$document[0]] <= $rank[$type]) {
                continue;
            }
            $state = $this->state($document[0], $document[1]);
            if ($state !== null) {
                $documents[$key] = $state;
            }
        }
        return $documents;
    }

    // ------------------------------------------------------------------
    // Sales returns: the discount taken off a returned amount
    // ------------------------------------------------------------------

    /** @return array<string, mixed>|null */
    public function returnState(string $refno): ?array
    {
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare(
            'SELECT lcredit_no, clname, ltype, linvoice_refno, lstatus, lremark, COALESCE(ldiscount_amt, 0) AS discount
             FROM tblcredit_memo WHERE lrefno = :refno AND CAST(COALESCE(lmainid, 0) AS SIGNED) = :main_id LIMIT 1'
        );
        $stmt->execute(['refno' => $refno, 'main_id' => $this->mainId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $items = $pdo->prepare('SELECT COALESCE(SUM(COALESCE(ldiscount, 0)), 0) FROM tblcredit_return_item WHERE lrefno = :refno');
        $items->execute(['refno' => $refno]);
        $row['item_discount'] = (float) $items->fetchColumn();
        return $row;
    }

    /** @param array<string, mixed>|null $was @param array<string, mixed>|null $is */
    public function salesReturn(?array $was, ?array $is, string $reason = ''): void
    {
        $header = static fn(?array $row): float => (float) ($row['discount'] ?? 0);
        $items = static fn(?array $row): float => (float) ($row['item_discount'] ?? 0);
        $changed = abs($header($was) - $header($is)) >= 0.005 || abs($items($was) - $items($is)) >= 0.005;
        $isPosted = strcasecmp((string) ($is['lstatus'] ?? ''), 'Posted') === 0;
        $wasPosted = strcasecmp((string) ($was['lstatus'] ?? ''), 'Posted') === 0;
        $has = $header($was) + $items($was) + $header($is) + $items($is) >= 0.005;
        if (!$has || (!$changed && $isPosted === $wasPosted)) {
            return;
        }
        $verb = match (true) {
            $changed && $header($was) + $items($was) < 0.005 => 'Added',
            $changed && $header($is) + $items($is) < 0.005 => 'Removed',
            $changed => 'Changed',
            $isPosted => 'Posted',
            default => 'Unposted',
        };
        $text = static function (?array $row) use ($header, $items): string {
            if ($row === null || $header($row) + $items($row) < 0.005) {
                return 'None';
            }
            return self::peso($header($row)) . ($items($row) >= 0.005 ? ' + items ' . self::peso($items($row)) : '')
                . ' (' . (string) $row['lstatus'] . ')';
        };
        $row = $is ?? $was;
        $number = (string) $row['lcredit_no'];
        $reasonText = self::reasonText($reason);
        $this->audit('Sales Return Entry', 'Return Discount ' . $verb, $number,
            sprintf('%s. Discount taken off sales return %s. Reason: %s', (string) $row['clname'], $number, $reasonText),
            $text($was), $text($is));

        $refno = trim((string) ($row['linvoice_refno'] ?? ''));
        $type = strtoupper(trim((string) ($row['ltype'] ?? ''))) === 'OR' ? 'order_slip' : 'invoice';
        $document = $refno !== '' ? $this->state($type, $refno) : null;
        if ($document !== null) {
            $line = $this->line("Discount on sales return {$number} " . strtolower($verb) . ': ' . $text($was) . ' to ' . $text($is), 'Reason: ' . $reasonText);
            $this->saveLines($document, self::merge($document['lines'], [$line]));
        }
    }

    // ------------------------------------------------------------------
    // Rules, settings and customer codes that lead to discounts
    // ------------------------------------------------------------------

    public function setting(string $page, string $action, string $label, string $old, string $new, string $detail = '', string $reason = ''): void
    {
        if ($old === $new) {
            return;
        }
        $this->audit($page, $action, $label, trim($label . '. ' . $detail) . ' Reason: ' . self::reasonText($reason), $old, $new);
    }

    /** @return array{name:string,code:string,price_code:string,discount_code:string}|null */
    public function customerCodes(string $sessionId): ?array
    {
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare('SELECT * FROM tblpatient WHERE lsessionid = :session_id LIMIT 1');
        $stmt->execute(['session_id' => $sessionId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : [
            'name' => trim((string) ($row['lcompany'] ?? '')),
            'code' => trim((string) ($row['lpatient_code'] ?? '')),
            'price_code' => trim((string) ($row['lprice_group'] ?? '')),
            'discount_code' => trim((string) ($row['ldiscount_code'] ?? '')),
        ];
    }

    /** @param array<string, string>|null $was @param array<string, string>|null $is */
    public function customerCodesChanged(?array $was, ?array $is): void
    {
        if ($is === null) {
            return;
        }
        foreach (['price_code' => 'Price Code', 'discount_code' => 'Discount Code'] as $field => $label) {
            $old = (string) ($was[$field] ?? '');
            $new = $is[$field];
            $code = static fn(string $value): string => strcasecmp($value, 'regular') === 0 ? '' : strtolower($value);
            if ($code($old) === $code($new)) { // Blank and Regular both mean no discount.
                continue;
            }
            $this->audit('Customer Database', "Customer {$label} Changed", $is['code'] !== '' ? $is['code'] : $is['name'],
                $is['name'] . '. ' . $label . ' decides the price or discount on new orders. Reason: ' . self::NO_REASON,
                $old !== '' ? $old : 'None', $new !== '' ? $new : 'None');
        }
    }

    // ------------------------------------------------------------------
    // State and comparison
    // ------------------------------------------------------------------

    /** @return array<string, array{0:string,1:string}> */
    private function family(string $type, string $refno): array
    {
        $referrals = new ReferralDiscountRepository($this->db);
        $documents = $referrals->dealDocuments($this->mainId, $type, $refno);
        if ($type === 'sales_inquiry') {
            // Older inquiries only carry the link on their own row.
            $stmt = $this->db->pdo()->prepare("SELECT COALESCE(lso_refno, '') FROM tblinquiry WHERE lmain_id = :main_id AND lrefno = :refno LIMIT 1");
            $stmt->execute(['main_id' => (string) $this->mainId, 'refno' => $refno]);
            $linked = trim((string) ($stmt->fetchColumn() ?: ''));
            if ($linked !== '' && !in_array(['sales_order', $linked], $documents, true)) {
                $documents = [...$documents, ...$referrals->dealDocuments($this->mainId, 'sales_order', $linked)];
            }
        }
        $family = [];
        foreach ($documents as [$docType, $docRefno]) {
            $family[$docType . ':' . $docRefno] = [$docType, $docRefno];
        }
        return $family;
    }

    /** @return array<string, mixed>|null */
    private function state(string $type, string $refno): ?array
    {
        $doc = self::DOCUMENTS[$type];
        $pdo = $this->db->pdo();
        $parentColumn = ['sales_inquiry' => "''", 'sales_order' => 'd.linquiry_refno'][$type] ?? 'd.lsales_refno';
        $remarks = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? "''" : 'd.ldiscount_remarks';
        $stmt = $pdo->prepare(
            "SELECT d.{$doc['number']} AS number, COALESCE(d.{$doc['cancelled']}, 0) AS cancelled, COALESCE(d.{$doc['status']}, '') AS status, d.lcustomerid AS customer_id,
                    COALESCE({$parentColumn}, '') AS parent, {$remarks} AS remarks,
                    COALESCE(p.lcompany, '') AS customer, COALESCE(p.lprice_group, '') AS price_code
             FROM {$doc['table']} d
             LEFT JOIN tblpatient p ON p.lsessionid = d.lcustomerid
             WHERE d.lmain_id = :main_id AND d.lrefno = :refno LIMIT 1"
        );
        $stmt->execute(['main_id' => (string) $this->mainId, 'refno' => $refno]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $parent = trim((string) $row['parent']);
        $status = strtolower(trim((string) $row['status']));
        $vip = (new VipDocumentDiscountRepository($this->db))->get($type, $refno);
        $lines = preg_split('/\R/', trim((string) $row['remarks']), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        return [
            'type' => $type,
            'refno' => $refno,
            'page' => $doc['page'],
            'number' => trim((string) $row['number']),
            'cancelled' => (int) $row['cancelled'] > 0 || $status === 'cancelled',
            'posted' => $status === 'posted' && in_array($type, ['order_slip', 'invoice'], true),
            'customer' => trim((string) $row['customer']),
            'parent' => $parent !== '' ? ($type === 'sales_order' ? 'sales_inquiry:' : 'sales_order:') . $parent : '',
            'lines' => $lines,
            'vip_off' => ((int) ($vip['vip_disabled'] ?? 0)) > 0,
            'vip' => $vip !== null && $vip['vip_applied'] > 0 && $vip['vip_discount_amount'] > 0
                ? ['name' => 'VIP ' . ucfirst($vip['vip_tier']), 'percent' => $vip['vip_percentage'], 'amount' => $vip['vip_discount_amount']]
                : null,
            'referral' => $vip !== null && $vip['referral_id'] !== null
                ? ['name' => $vip['referral_name'] !== '' ? $vip['referral_name'] : 'Referral Discount',
                    'percent' => $vip['referral_percentage'], 'amount' => $vip['referral_discount_amount'], 'id' => $vip['referral_id']]
                : null,
            'items' => $this->itemsWithListPrice($doc, $refno, (string) $row['price_code']),
        ];
    }

    /**
     * The normal price is the product's price for the customer's own price code,
     * or the regular price when it has none. Unlike the order screens
     * (getProductPrice), VIP 3 also uses the regular price, so that a low price
     * is always recorded (Melson, 2026-12-24).
     *
     * @param array<string, string> $doc
     * @return list<array{product:string,code:string,qty:float,price:float,list:float}>
     */
    private function itemsWithListPrice(array $doc, string $refno, string $priceCode): array
    {
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare(
            "SELECT {$doc['product']} AS product, COALESCE(i.{$doc['code']}, '') AS code, COALESCE(i.lqty, 0) AS qty, COALESCE(i.lprice, 0) AS price
             FROM {$doc['items']} i WHERE i.{$doc['link']} = :refno"
        );
        $stmt->execute(['refno' => $refno]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $products = array_values(array_unique(array_filter(array_map(static fn(array $row): string => trim((string) $row['product']), $rows))));

        $prices = [];
        if ($products !== [] && $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite') {
            $marks = implode(', ', array_fill(0, count($products), '?'));
            $priceStmt = $pdo->prepare(
                "SELECT linv_refno, lprice_name, lprice_amt FROM tblinventory_price
                 WHERE linv_refno IN ({$marks}) AND lprice_name IN ('AAA', 'VIP 1', 'VIP2', 'VIP3') ORDER BY lid"
            );
            $priceStmt->execute($products);
            foreach ($priceStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $prices[(string) $row['linv_refno']][(string) $row['lprice_name']] = (float) $row['lprice_amt'];
            }
        }
        $code = strtolower((string) preg_replace('/[\s_-]+/', '', $priceCode));
        $items = [];
        foreach ($rows as $row) {
            $product = trim((string) $row['product']);
            $own = $prices[$product] ?? [];
            $regular = $own['AAA'] ?? 0.0;
            $list = match ($code) {
                '' => $regular,
                'vip1', 'silver' => ($own['VIP 1'] ?? 0) > 0 ? $own['VIP 1'] : $regular,
                'vip2', 'gold' => ($own['VIP2'] ?? 0) > 0 ? $own['VIP2'] : $regular,
                'vip3', 'platinum' => ($own['VIP3'] ?? 0) > 0 ? $own['VIP3'] : $regular,
                default => $regular,
            };
            $items[] = [
                'product' => $product !== '' ? $product : trim((string) $row['code']),
                'code' => trim((string) $row['code']) !== '' ? trim((string) $row['code']) : 'item without a code',
                'qty' => (float) $row['qty'],
                'price' => (float) $row['price'],
                'list' => (float) $list,
            ];
        }
        return $items;
    }

    /**
     * Lines sold below the normal price. When a product has no list price, the
     * price it had before this save is the only honest yardstick.
     *
     * @param array<string, mixed>|null $state
     * @param array<string, mixed>|null $was
     * @return array{amount:float,percent:float,lines:array<string,string>}|null
     */
    private static function priceCut(?array $state, ?array $was = null): ?array
    {
        $previous = [];
        foreach ($was['items'] ?? [] as $item) {
            $previous[$item['product']] = max($previous[$item['product']] ?? 0.0, $item['price']);
        }
        $amount = 0.0;
        $full = 0.0;
        $lines = [];
        foreach ($state['items'] ?? [] as $item) {
            $normal = $item['list'] > 0 ? $item['list'] : ($previous[$item['product']] ?? 0.0);
            $full += max($normal, $item['price']) * $item['qty'];
            if ($item['qty'] <= 0 || $normal - $item['price'] < 0.005) {
                continue;
            }
            $amount += ($normal - $item['price']) * $item['qty'];
            $lines[$item['product'] . '@' . $item['price']] = sprintf(
                '%s %s to %s x %s', $item['code'], number_format($normal, 2), number_format($item['price'], 2), rtrim(rtrim(number_format($item['qty'], 2, '.', ''), '0'), '.')
            );
        }
        ksort($lines);
        return $amount >= 0.005
            ? ['amount' => round($amount, 2), 'percent' => round($amount / $full * 100, 2), 'lines' => $lines]
            : null;
    }

    /**
     * @param array<string, mixed>|null $was
     * @param array<string, mixed> $is
     * @return list<array{name:string,verb:string,old:string,new:string,detail:string,automatic:string}>
     */
    private function changes(?array $was, array $is): array
    {
        $changes = [];
        $wasOff = (bool) ($was['vip_off'] ?? false);
        if ($wasOff !== $is['vip_off']) {
            $changes[] = [
                'name' => $is['vip']['name'] ?? $was['vip']['name'] ?? 'VIP',
                'verb' => $is['vip_off'] ? 'Removed' : 'Added',
                'old' => $wasOff ? 'Switched off' : self::text($was['vip'] ?? null),
                'new' => $is['vip_off'] ? 'Switched off' : ($is['vip'] !== null ? self::text($is['vip']) : 'Switched on, none due'),
                'detail' => '',
                'automatic' => '',
            ];
        } else {
            $changes[] = $this->compare($was['vip'] ?? null, $is['vip'], 'vip', 'VIP rule');
        }

        $changes[] = $this->compare($was['referral'] ?? null, $is['referral'], 'referral', 'referral no longer available');

        $oldCut = self::priceCut($was);
        $newCut = self::priceCut($is, $was);
        if (abs(($oldCut['amount'] ?? 0.0) - ($newCut['amount'] ?? 0.0)) >= 0.005 || array_keys($oldCut['lines'] ?? []) !== array_keys($newCut['lines'] ?? [])) {
            // Same prices with a different quantity or fewer lines is not a new price cut.
            $repriced = array_diff_key($newCut['lines'] ?? [], $oldCut['lines'] ?? []) !== [];
            $remaining = array_column($is['items'], 'price', 'product');
            foreach (array_diff_key($oldCut['lines'] ?? [], $newCut['lines'] ?? []) as $key => $_) {
                $repriced = $repriced || isset($remaining[substr($key, 0, (int) strrpos($key, '@'))]);
            }
            $changes[] = [
                'name' => 'Item price',
                'verb' => $oldCut === null ? 'Added' : ($newCut === null ? 'Removed' : 'Changed'),
                'old' => self::text($oldCut),
                'new' => self::text($newCut),
                'detail' => implode('; ', $newCut['lines'] ?? []),
                'automatic' => $repriced ? '' : 'items or quantity changed',
            ];
        }
        return array_values(array_filter($changes));
    }

    /** @return array{name:string,verb:string,old:string,new:string,detail:string,automatic:string}|null */
    private function compare(?array $was, ?array $is, string $kind, string $rule): ?array
    {
        if ($was === null && $is === null) {
            return null;
        }
        $sameTerms = $was !== null && $is !== null && $was['name'] === $is['name']
            && ($was['id'] ?? null) === ($is['id'] ?? null) && abs($was['percent'] - $is['percent']) < 0.005;
        if ($sameTerms && abs($was['amount'] - $is['amount']) < 0.005) {
            return null;
        }
        $byStaff = in_array($kind, $this->staffSet, true) || ($kind === 'referral' && $is !== null);
        return [
            'name' => ($is ?? $was)['name'],
            'verb' => $was === null ? 'Added' : ($is === null ? 'Removed' : 'Changed'),
            'old' => self::text($was),
            'new' => self::text($is),
            'detail' => '',
            'automatic' => $sameTerms ? 'recalculated from the order total' : ($byStaff ? '' : $rule),
        ];
    }

    /** @param array<string, mixed> $state */
    private static function hasDiscount(array $state): bool
    {
        return $state['vip'] !== null || $state['referral'] !== null || self::priceCut($state) !== null;
    }

    /** @param array<string, mixed> $state */
    private static function summary(array $state): string
    {
        $parts = [];
        $names = ['VIP' => $state['vip'], 'Referral' => $state['referral'], 'Item price' => self::priceCut($state)];
        foreach ($names as $name => $discount) {
            if ($discount !== null) {
                $parts[] = $name . ' ' . self::text($discount);
            }
        }
        return $parts !== [] ? implode(', ', $parts) : 'None';
    }

    /** @param array<string, mixed>|null $discount */
    private static function text(?array $discount): string
    {
        return $discount === null ? 'None' : self::percent((float) $discount['percent']) . ' ' . self::peso((float) $discount['amount']);
    }

    // ------------------------------------------------------------------
    // Writing
    // ------------------------------------------------------------------

    /**
     * @param array<string, mixed> $document
     * @param array{name:string,verb:string,old:string,new:string,detail:string,automatic:string} $change
     */
    private function record(array $document, array $change, string $reason): string
    {
        $automatic = $change['automatic'] !== '';
        $why = $automatic ? 'Automatic: ' . $change['automatic'] : 'Reason: ' . self::reasonText($reason);
        $what = $change['name'] . (stripos($change['name'], 'discount') === false ? ' discount' : '') . ' ' . strtolower($change['verb']);
        $this->audit(
            $document['page'],
            'Discount ' . $change['verb'] . ($automatic ? ' (Automatic)' : ''),
            $document['number'],
            sprintf('%s. %s on %s. %s. %s', $document['customer'], $what, $document['number'], $why, $change['detail']),
            $change['old'],
            $change['new']
        );
        return $this->line(
            "{$what}: {$change['old']} to {$change['new']}" . ($change['detail'] !== '' ? " [{$change['detail']}]" : ''),
            $why,
            $automatic
        );
    }

    /** @param array<string, mixed> $document */
    private function auditSummary(array $document, string $action, string $old, string $new, string $reason, string $prefix = ''): void
    {
        $this->audit($document['page'], $action, $document['number'],
            sprintf('%s. %s %s. %sReason: %s. Discounts: %s', $document['customer'], $document['page'], $document['number'], $prefix, self::reasonText($reason), self::summary($document)),
            $old, $new);
    }

    private function audit(string $page, string $action, string $refno, string $reason, string $old, string $new): void
    {
        try {
            (new AuditTrailWriter($this->db->pdo()))->writeStrict($this->mainId, $this->actorId(), $page, $action, $refno, $reason, $old, $new);
        } catch (\Throwable $e) {
            error_log('Discount audit failed: ' . $e->getMessage());
            throw new RuntimeException('The discount could not be recorded in the audit trail, so nothing was saved. Please try again.', 0, $e);
        }
    }

    private function line(string $what, string $why, bool $automatic = false): string
    {
        $who = $this->actorName();
        return self::oneLine(implode(' | ', [$this->now, $automatic ? "Automatic (saved by {$who})" : $who, $what, $why]));
    }

    /** The signed-in user from the verified session; the argument only serves command-line use. */
    private function actorId(): int
    {
        $actor = ActivityAuditSafetyNet::actor();
        return $actor !== null ? $actor['user_id'] : $this->userId;
    }

    private function actorName(): string
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT COALESCE(lfname, '') AS first_name, COALESCE(llname, '') AS last_name FROM tblaccount WHERE lid = :id LIMIT 1"
        );
        $stmt->execute(['id' => $this->actorId()]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $name = trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''));
        return $name !== '' ? $name : 'Account with no name';
    }

    /**
     * @param array<string, mixed> $document
     * @param list<string> $lines
     */
    private function saveLines(array $document, array $lines): void
    {
        if ($lines === $document['lines'] || $this->db->pdo()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            return;
        }
        // Lock and re-read, so two people saving at once never lose a line.
        $table = self::DOCUMENTS[$document['type']]['table'];
        // lrefno has no index: locking by it would lock every document and clash
        // with other people's saves, so find the row first and lock only that one.
        $find = $this->db->pdo()->prepare("SELECT lid FROM {$table} WHERE lmain_id = :main_id AND lrefno = :refno ORDER BY lid LIMIT 1");
        $find->execute(['main_id' => (string) $this->mainId, 'refno' => $document['refno']]);
        $rowId = $find->fetchColumn();
        if ($rowId === false) {
            throw new RuntimeException('The discount could not be recorded, so nothing was saved. Please try again.');
        }
        $current = $this->db->pdo()->prepare("SELECT ldiscount_remarks FROM {$table} WHERE lid = :id FOR UPDATE");
        $current->execute(['id' => $rowId]);
        $saved = preg_split('/\R/', trim((string) $current->fetchColumn()), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $lines = self::merge($saved, $lines);
        $stmt = $this->db->pdo()->prepare(
            'UPDATE ' . $table . ' SET ldiscount_remarks = :remarks WHERE lid = :id'
        );
        $stmt->execute(['remarks' => implode("\n", $lines), 'id' => $rowId]);
    }

    /** Append only: existing lines keep their place and a line is never repeated. */
    private static function merge(array $lines, array $more): array
    {
        foreach ($more as $line) {
            if (!in_array($line, $lines, true)) {
                $lines[] = $line;
            }
        }
        return $lines;
    }

    private static function reasonText(string $reason): string
    {
        $reason = self::oneLine($reason);
        return $reason !== '' ? $reason : self::NO_REASON;
    }

    private static function oneLine(string $value): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $value));
    }

    private static function percent(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.') . '%';
    }

    private static function peso(float $value): string
    {
        return 'PHP ' . number_format($value, 2);
    }
}
