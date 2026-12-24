<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Database;
use App\Support\DiscountTrail;
use App\Support\PostedSalesDocumentSql;
use PDO;
use RuntimeException;

/**
 * Case 195: referral discount.
 *
 * Customer A refers new customer B; staff note B on A's Sales Inquiry. Once B
 * has an Order Slip or Invoice, A earns a one-time referral discount (owner
 * settings: name, percent, validity months, on/off), applied after VIP. A
 * referral is used once an active Sales Order, Order Slip or Invoice carries it.
 */
final class ReferralDiscountRepository
{
    public const DEFAULT_NAME = 'Referral Discount';
    public const DEFAULT_PERCENTAGE = 10.0;
    public const DEFAULT_VALIDITY_MONTHS = 12;

    private static bool $tablesReady = false;

    public function __construct(private readonly Database $db)
    {
    }

    public function ensureTables(): void
    {
        if (self::$tablesReady) {
            return;
        }
        $pdo = $this->db->pdo();
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite' && !$pdo->inTransaction()) {
            // Migration 102 creates these; this covers databases that skipped it.
            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS referral_discount_settings (
                    main_id INT NOT NULL,
                    name VARCHAR(80) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'Referral Discount',
                    percentage DECIMAL(5,2) NOT NULL DEFAULT 10.00,
                    validity_months INT NOT NULL DEFAULT 12,
                    active TINYINT NOT NULL DEFAULT 1,
                    updated_by INT NULL,
                    updated_at DATETIME NULL,
                    PRIMARY KEY (main_id)
                ) ENGINE=InnoDB"
            );
            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS customer_referrals (
                    id INT NOT NULL AUTO_INCREMENT,
                    main_id INT NOT NULL,
                    referrer_customer_id VARCHAR(64) CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL,
                    referred_customer_id VARCHAR(64) CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL,
                    created_by INT NULL,
                    created_at DATETIME NOT NULL,
                    PRIMARY KEY (id),
                    UNIQUE KEY uniq_referred_customer (main_id, referred_customer_id),
                    KEY idx_referrer (main_id, referrer_customer_id)
                ) ENGINE=InnoDB'
            );
        }
        self::$tablesReady = true;
    }

    /** @return array{name:string,percentage:float,validity_months:int,active:bool} */
    public function getSettings(int $mainId): array
    {
        $this->ensureTables();
        $stmt = $this->db->pdo()->prepare(
            'SELECT name, percentage, validity_months, active FROM referral_discount_settings WHERE main_id = :main_id LIMIT 1'
        );
        $stmt->execute(['main_id' => $mainId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return [
                'name' => self::DEFAULT_NAME,
                'percentage' => self::DEFAULT_PERCENTAGE,
                'validity_months' => self::DEFAULT_VALIDITY_MONTHS,
                'active' => true,
            ];
        }
        return [
            'name' => (string) $row['name'],
            'percentage' => (float) $row['percentage'],
            'validity_months' => (int) $row['validity_months'],
            'active' => (int) $row['active'] === 1,
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{name:string,percentage:float,validity_months:int,active:bool}
     */
    public function saveSettings(int $mainId, int $userId, array $input): array
    {
        $current = $this->getSettings($mainId);
        $name = trim((string) ($input['name'] ?? $current['name']));
        $percentage = round((float) ($input['percentage'] ?? $current['percentage']), 2);
        $validity = (int) ($input['validity_months'] ?? $current['validity_months']);
        $active = array_key_exists('active', $input)
            ? filter_var($input['active'], FILTER_VALIDATE_BOOL)
            : $current['active'];

        if ($name === '' || strlen($name) > 80) {
            throw new RuntimeException('Discount name is required (up to 80 characters).');
        }
        if ($percentage <= 0 || $percentage > 100) {
            throw new RuntimeException('Discount percent must be more than 0 and at most 100.');
        }
        if ($validity < 1 || $validity > 120) {
            throw new RuntimeException('Validity must be between 1 and 120 months.');
        }

        $pdo = $this->db->pdo();
        $upsert = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
            ? 'ON CONFLICT (main_id) DO UPDATE SET name = excluded.name, percentage = excluded.percentage,
                validity_months = excluded.validity_months, active = excluded.active,
                updated_by = excluded.updated_by, updated_at = excluded.updated_at'
            : 'ON DUPLICATE KEY UPDATE name = VALUES(name), percentage = VALUES(percentage),
                validity_months = VALUES(validity_months), active = VALUES(active),
                updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)';
        $stmt = $pdo->prepare(
            'INSERT INTO referral_discount_settings (main_id, name, percentage, validity_months, active, updated_by, updated_at)
             VALUES (:main_id, :name, :percentage, :validity, :active, :user_id, :updated_at) ' . $upsert
        );
        $pdo->beginTransaction();
        try {
            $stmt->execute([
                'main_id' => $mainId,
                'name' => $name,
                'percentage' => $percentage,
                'validity' => $validity,
                'active' => $active ? 1 : 0,
                'user_id' => $userId > 0 ? $userId : null,
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
            $text = static fn(array $s): string => sprintf('%s%%, %d months, %s', rtrim(rtrim(number_format($s['percentage'], 2, '.', ''), '0'), '.'), $s['validity_months'], $s['active'] ? 'on' : 'off');
            $saved = $this->getSettings($mainId);
            $renamed = $saved['name'] !== $current['name'] ? 'Renamed from ' . $current['name'] . '.' : '';
            (new DiscountTrail($this->db, $mainId, $userId))->setting(
                'Referral Discount', 'Discount Rule Changed', $saved['name'],
                $text($current), $text($saved) . ($renamed !== '' ? ' (renamed)' : ''), $renamed
            );
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }

        return $this->getSettings($mainId);
    }

    /**
     * Customers that $referrerId referred, with their discount status.
     *
     * @param list<array{0:string,1:string}> $ignoredDocuments documents that do not count as "used"
     *        (e.g. the Sales Order linked to the inquiry being edited)
     * @return list<array<string, mixed>>
     */
    public function listForReferrer(int $mainId, string $referrerId, array $ignoredDocuments = []): array
    {
        $this->ensureTables();
        $stmt = $this->db->pdo()->prepare(
            'SELECT r.id, r.referred_customer_id, r.created_at, COALESCE(p.lcompany, \'\') AS referred_company
             FROM customer_referrals r
             LEFT JOIN tblpatient p ON p.lsessionid = r.referred_customer_id
             WHERE r.main_id = :main_id AND r.referrer_customer_id = :referrer
             ORDER BY r.id DESC'
        );
        $stmt->execute(['main_id' => $mainId, 'referrer' => $referrerId]);
        $settings = $this->getSettings($mainId);
        $today = date('Y-m-d');

        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id = (int) $row['id'];
            $earnedDate = $this->firstPurchaseDate($mainId, (string) $row['referred_customer_id']);
            $expiresDate = $earnedDate !== null ? $this->expiryDate($earnedDate, $settings['validity_months']) : null;
            $used = $this->activeUsage($mainId, $id, $ignoredDocuments);
            $status = match (true) {
                $used !== null => 'used',
                $earnedDate === null => 'waiting',
                $expiresDate !== null && $today > $expiresDate => 'expired',
                default => 'available',
            };
            $rows[] = [
                'id' => $id,
                'referred_customer_id' => (string) $row['referred_customer_id'],
                'referred_company' => (string) $row['referred_company'],
                'created_at' => (string) $row['created_at'],
                'earned_date' => $earnedDate,
                'expires_date' => $expiresDate,
                'status' => $status,
                'used_document_type' => $used['type'] ?? null,
                'used_document_no' => $used['number'] ?? null,
            ];
        }
        return $rows;
    }

    /** @return array<string, mixed> */
    public function addReferral(int $mainId, int $userId, string $referrerId, string $referredId): array
    {
        $this->ensureTables();
        $referrerId = trim($referrerId);
        $referredId = trim($referredId);
        if ($referrerId === '' || $referredId === '') {
            throw new RuntimeException('Choose the referred customer.');
        }
        if ($referrerId === $referredId) {
            throw new RuntimeException('A customer cannot refer themselves.');
        }
        $pdo = $this->db->pdo();
        $exists = $pdo->prepare(
            'SELECT lsessionid FROM tblpatient
             WHERE lmain_id = :main_id AND lsessionid IN (:referrer, :referred) AND COALESCE(ldeleted, 0) = 0'
        );
        $exists->execute(['main_id' => (string) $mainId, 'referrer' => $referrerId, 'referred' => $referredId]);
        if (count($exists->fetchAll(PDO::FETCH_COLUMN)) < 2) {
            throw new RuntimeException('Customer not found.');
        }

        $taken = $pdo->prepare(
            'SELECT COALESCE(p.lcompany, \'\') FROM customer_referrals r
             LEFT JOIN tblpatient p ON p.lsessionid = r.referrer_customer_id
             WHERE r.main_id = :main_id AND r.referred_customer_id = :referred LIMIT 1'
        );
        $taken->execute(['main_id' => $mainId, 'referred' => $referredId]);
        $takenBy = $taken->fetchColumn();
        if ($takenBy !== false) {
            throw new RuntimeException(
                'This customer is already noted as referred' . ($takenBy !== '' ? ' by ' . $takenBy : '') . '.'
            );
        }

        $insert = $pdo->prepare(
            'INSERT INTO customer_referrals (main_id, referrer_customer_id, referred_customer_id, created_by, created_at)
             VALUES (:main_id, :referrer, :referred, :user_id, :created_at)'
        );
        $pdo->beginTransaction();
        try {
            $insert->execute([
                'main_id' => $mainId,
                'referrer' => $referrerId,
                'referred' => $referredId,
                'user_id' => $userId > 0 ? $userId : null,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
            $id = (int) $pdo->lastInsertId();
            $this->recordReferral($mainId, $userId, $id, 'Referral Added');
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        foreach ($this->listForReferrer($mainId, $referrerId) as $row) {
            if ($row['id'] === $id) {
                return $row;
            }
        }
        throw new RuntimeException('Referral was not saved.');
    }

    public function deleteReferral(int $mainId, int $referralId): void
    {
        $this->ensureTables();
        if ($this->activeUsage($mainId, $referralId) !== null) {
            throw new RuntimeException('This referral discount was already used and cannot be removed.');
        }
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $this->recordReferral($mainId, 0, $referralId, 'Referral Removed');
            $delete = $pdo->prepare('DELETE FROM customer_referrals WHERE main_id = :main_id AND id = :id');
            $delete->execute(['main_id' => $mainId, 'id' => $referralId]);
            if ($delete->rowCount() === 0) {
                throw new RuntimeException('Referral not found.');
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /** Why these two customers' referrals cannot be merged, or null when they can. */
    public function mergeBlocker(int $mainId, string $survivorId, string $duplicateId): ?string
    {
        return $this->planMerge($mainId, $survivorId, $duplicateId)['blocker'];
    }

    /**
     * Moves the duplicate customer's referrals (made and received) to the surviving
     * customer. Runs inside the merge transaction.
     *
     * @return int referral rows of the duplicate that were moved or removed
     */
    public function mergeCustomers(int $mainId, int $userId, string $survivorId, string $duplicateId): int
    {
        $plan = $this->planMerge($mainId, $survivorId, $duplicateId, true);
        if ($plan['blocker'] !== null) {
            throw new RuntimeException($plan['blocker']);
        }
        $pdo = $this->db->pdo();
        $delete = $pdo->prepare('DELETE FROM customer_referrals WHERE main_id = :main_id AND id = :id');
        foreach ($plan['remove'] as $id) {
            $this->recordReferral($mainId, $userId, $id, 'Referral Removed');
            $delete->execute(['main_id' => $mainId, 'id' => $id]);
        }
        foreach (['referrer_customer_id', 'referred_customer_id'] as $column) {
            $pdo->prepare("UPDATE customer_referrals SET {$column} = :survivor WHERE main_id = :main_id AND {$column} = :duplicate")
                ->execute(['survivor' => $survivorId, 'main_id' => $mainId, 'duplicate' => $duplicateId]);
        }
        return $plan['duplicate_rows'];
    }

    /**
     * A customer can be referred only once, and never by themselves. When the merge
     * would break that, keep the referral already used on a document, else the first
     * one noted. Two used referrals cannot both be kept, so that merge is stopped.
     *
     * @return array{remove:list<int>,duplicate_rows:int,blocker:string|null}
     */
    private function planMerge(int $mainId, string $survivorId, string $duplicateId, bool $lock = false): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT id, referrer_customer_id, referred_customer_id FROM customer_referrals
             WHERE main_id = :main_id
               AND (referrer_customer_id IN (:survivor, :duplicate) OR referred_customer_id IN (:survivor_2, :duplicate_2))
             ORDER BY id' . ($lock ? ' FOR UPDATE' : '')
        );
        $stmt->execute([
            'main_id' => $mainId,
            'survivor' => $survivorId, 'duplicate' => $duplicateId,
            'survivor_2' => $survivorId, 'duplicate_2' => $duplicateId,
        ]);
        $pair = [$survivorId, $duplicateId];
        $duplicateRows = 0;
        $remove = [];
        $usedReceived = [];
        $unusedReceived = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id = (int) $row['id'];
            $referrer = (string) $row['referrer_customer_id'];
            $referred = (string) $row['referred_customer_id'];
            $duplicateRows += in_array($duplicateId, [$referrer, $referred], true) ? 1 : 0;
            if (!in_array($referred, $pair, true)) {
                continue;
            }
            if ($this->activeUsage($mainId, $id) !== null) {
                $usedReceived[] = $id;
            } elseif (in_array($referrer, $pair, true)) {
                $remove[] = $id;
            } else {
                $unusedReceived[] = $id;
            }
        }
        $blocker = count($usedReceived) > 1
            ? 'Both customers were noted as referred, and both referral discounts were already used on a Sales Order, Order Slip or Invoice, so they cannot be merged.'
            : null;
        return [
            'remove' => array_merge($remove, $usedReceived !== [] ? $unusedReceived : array_slice($unusedReceived, 1)),
            'duplicate_rows' => $duplicateRows,
            'blocker' => $blocker,
        ];
    }

    /** A noted referral is what earns the referral discount, so adding or removing one is recorded. */
    private function recordReferral(int $mainId, int $userId, int $referralId, string $action): void
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT COALESCE(a.lcompany, \'\') AS referrer, COALESCE(b.lcompany, \'\') AS referred
             FROM customer_referrals r
             LEFT JOIN tblpatient a ON a.lsessionid = r.referrer_customer_id
             LEFT JOIN tblpatient b ON b.lsessionid = r.referred_customer_id
             WHERE r.main_id = :main_id AND r.id = :id LIMIT 1'
        );
        $stmt->execute(['main_id' => $mainId, 'id' => $referralId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return;
        }
        $added = $action === 'Referral Added';
        (new DiscountTrail($this->db, $mainId, $userId))->setting(
            'Referral Discount', $action, (string) $row['referrer'],
            $added ? 'None' : 'Referred ' . $row['referred'], $added ? 'Referred ' . $row['referred'] : 'None',
            'Referred customer: ' . $row['referred'] . '.'
        );
    }

    /**
     * Can this referral be newly applied to a document of $customerId today?
     * Requires the program to be on, the referral earned, not expired, not used.
     *
     * @param list<array{0:string,1:string}> $ignoredDocuments
     * @return array{id:int,name:string,percentage:float}|null
     */
    public function offerFor(int $mainId, string $customerId, int $referralId, array $ignoredDocuments = []): ?array
    {
        $settings = $this->getSettings($mainId);
        if (!$settings['active'] || $referralId <= 0) {
            return null;
        }
        foreach ($this->listForReferrer($mainId, $customerId, $ignoredDocuments) as $row) {
            if ($row['id'] === $referralId && $row['status'] === 'available') {
                return ['id' => $referralId, 'name' => $settings['name'], 'percentage' => $settings['percentage']];
            }
        }
        return null;
    }

    /**
     * Is the referral owned by $customerId and not used by another active document?
     * Used when a document already carries it (re-save or conversion).
     *
     * @param list<array{0:string,1:string}> $ignoredDocuments
     */
    public function stillUsableBy(int $mainId, string $customerId, int $referralId, array $ignoredDocuments): bool
    {
        $this->ensureTables();
        $owner = $this->db->pdo()->prepare(
            'SELECT 1 FROM customer_referrals WHERE main_id = :main_id AND id = :id AND referrer_customer_id = :customer LIMIT 1'
        );
        $owner->execute(['main_id' => $mainId, 'id' => $referralId, 'customer' => $customerId]);
        if ($owner->fetchColumn() === false) {
            return false;
        }
        return $this->activeUsage($mainId, $referralId, $ignoredDocuments) === null;
    }

    /**
     * Documents of the same deal (Sales Inquiry -> Sales Order -> Order Slip / Invoice).
     * They share one referral, so they never count as "used" against each other.
     *
     * @return list<array{0:string,1:string}>
     */
    public function dealDocuments(int $mainId, string $documentType, string $documentRefno): array
    {
        $documentRefno = trim($documentRefno);
        if ($documentRefno === '' || $documentType === '') {
            return [];
        }
        $pdo = $this->db->pdo();
        $main = (string) $mainId;
        $salesRefnos = [];
        $inquiryRefnos = [];
        if ($documentType === 'sales_inquiry') {
            $inquiryRefnos[] = $documentRefno;
        } elseif ($documentType === 'sales_order') {
            $salesRefnos[] = $documentRefno;
        } else {
            $table = $documentType === 'order_slip' ? 'tbldelivery_receipt' : 'tblinvoice_list';
            $stmt = $pdo->prepare("SELECT COALESCE(lsales_refno, '') FROM {$table} WHERE lmain_id = :main_id AND lrefno = :refno LIMIT 1");
            $stmt->execute(['main_id' => $main, 'refno' => $documentRefno]);
            $salesRef = trim((string) ($stmt->fetchColumn() ?: ''));
            if ($salesRef !== '') {
                $salesRefnos[] = $salesRef;
            }
        }
        foreach ($salesRefnos as $salesRef) {
            $stmt = $pdo->prepare("SELECT COALESCE(linquiry_refno, '') FROM tbltransaction WHERE lmain_id = :main_id AND lrefno = :refno LIMIT 1");
            $stmt->execute(['main_id' => $main, 'refno' => $salesRef]);
            $inquiryRef = trim((string) ($stmt->fetchColumn() ?: ''));
            if ($inquiryRef !== '') {
                $inquiryRefnos[] = $inquiryRef;
            }
        }
        foreach (array_unique($inquiryRefnos) as $inquiryRef) {
            $stmt = $pdo->prepare('SELECT lrefno FROM tbltransaction WHERE lmain_id = :main_id AND linquiry_refno = :refno');
            $stmt->execute(['main_id' => $main, 'refno' => $inquiryRef]);
            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $salesRef) {
                $salesRefnos[] = (string) $salesRef;
            }
        }
        $documents = [];
        foreach (array_unique($inquiryRefnos) as $ref) {
            $documents[] = ['sales_inquiry', $ref];
        }
        foreach (array_unique($salesRefnos) as $salesRef) {
            $documents[] = ['sales_order', $salesRef];
            foreach (['order_slip' => 'tbldelivery_receipt', 'invoice' => 'tblinvoice_list'] as $type => $table) {
                $stmt = $pdo->prepare("SELECT lrefno FROM {$table} WHERE lmain_id = :main_id AND lsales_refno = :refno");
                $stmt->execute(['main_id' => $main, 'refno' => $salesRef]);
                foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $ref) {
                    $documents[] = [$type, (string) $ref];
                }
            }
        }
        $documents[] = [$documentType, $documentRefno];
        return $documents;
    }

    private function firstPurchaseDate(int $mainId, string $customerId): ?string
    {
        $receiptPosted = PostedSalesDocumentSql::deliveryReceiptIsPosted('dr');
        $invoicePosted = PostedSalesDocumentSql::invoiceIsPosted('inv');
        $stmt = $this->db->pdo()->prepare(<<<SQL
SELECT MIN(first_date) FROM (
    SELECT MIN(DATE(dr.ldate)) AS first_date
    FROM tbldelivery_receipt dr
    WHERE dr.lmain_id = :receipt_main_id AND dr.lcustomerid = :receipt_customer
      AND {$receiptPosted} AND LOWER(TRIM(COALESCE(dr.lstatus, ''))) <> 'cancelled'
    UNION ALL
    SELECT MIN(DATE(inv.ldate)) AS first_date
    FROM tblinvoice_list inv
    WHERE inv.lmain_id = :invoice_main_id AND inv.lcustomerid = :invoice_customer
      AND {$invoicePosted}
) purchases
SQL);
        $stmt->execute([
            'receipt_main_id' => (string) $mainId,
            'receipt_customer' => $customerId,
            'invoice_main_id' => (string) $mainId,
            'invoice_customer' => $customerId,
        ]);
        $date = $stmt->fetchColumn();
        return $date ? substr((string) $date, 0, 10) : null;
    }

    private function expiryDate(string $earnedDate, int $months): string
    {
        return (new \DateTimeImmutable($earnedDate))->modify('+' . max(1, $months) . ' months')->format('Y-m-d');
    }

    /**
     * First active Sales Order / Order Slip / Invoice carrying this referral.
     *
     * @param list<array{0:string,1:string}> $ignoredDocuments
     * @return array{type:string,refno:string,number:string}|null
     */
    private function activeUsage(int $mainId, int $referralId, array $ignoredDocuments = []): ?array
    {
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare(
            "SELECT ldocument_type, ldocument_refno FROM tblvip_document_discount
             WHERE lmain_id = :main_id AND lreferral_id = :id AND lreferral_amount > 0
               AND ldocument_type IN ('sales_order', 'order_slip', 'invoice')
             ORDER BY lid ASC"
        );
        try {
            $stmt->execute(['main_id' => $mainId, 'id' => $referralId]);
        } catch (\PDOException) {
            return null; // Referral columns not migrated yet: nothing can be using it.
        }
        $ignored = [];
        foreach ($ignoredDocuments as [$type, $refno]) {
            if ($type !== '' && $refno !== '') {
                $ignored[$type . ':' . $refno] = true;
            }
        }
        $receiptPosted = PostedSalesDocumentSql::deliveryReceiptIsPosted('dr');
        $invoicePosted = PostedSalesDocumentSql::invoiceIsPosted('inv');
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $type = (string) $row['ldocument_type'];
            $refno = (string) $row['ldocument_refno'];
            if (isset($ignored[$type . ':' . $refno])) {
                continue;
            }
            $sql = match ($type) {
                'sales_order' => "SELECT COALESCE(lsaleno, '') FROM tbltransaction
                    WHERE lmain_id = :main_id AND lrefno = :refno AND COALESCE(lcancel, 0) = 0
                      AND LOWER(TRIM(COALESCE(lsubmitstat, ''))) <> 'cancelled'
                      AND LOWER(TRIM(COALESCE(ltransaction_status, ''))) <> 'cancelled' LIMIT 1",
                'order_slip' => "SELECT COALESCE(dr.linvoice_no, '') FROM tbldelivery_receipt dr
                    WHERE dr.lmain_id = :main_id AND dr.lrefno = :refno AND {$receiptPosted}
                      AND LOWER(TRIM(COALESCE(dr.lstatus, ''))) <> 'cancelled' LIMIT 1",
                default => "SELECT COALESCE(inv.linvoice_no, '') FROM tblinvoice_list inv
                    WHERE inv.lmain_id = :main_id AND inv.lrefno = :refno AND {$invoicePosted} LIMIT 1",
            };
            $doc = $pdo->prepare($sql);
            $doc->execute(['main_id' => (string) $mainId, 'refno' => $refno]);
            $number = $doc->fetchColumn();
            if ($number !== false) {
                return ['type' => $type, 'refno' => $refno, 'number' => (string) $number];
            }
        }
        return null;
    }
}
