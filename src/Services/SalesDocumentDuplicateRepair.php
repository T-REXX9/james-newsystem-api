<?php

declare(strict_types=1);

namespace App\Services;

use App\Database;
use App\Support\SalesDocumentGuard;
use PDO;
use RuntimeException;

/** Repair only superseded copies proved by the Sales Order's current link. */
final class SalesDocumentDuplicateRepair
{
    private const TYPES = [
        'order_slip' => ['tbldelivery_receipt', 'tbldelivery_receipt_items', 'lor_refno', 'ldr_refno', 'Order Slip'],
        'invoice' => ['tblinvoice_list', 'tblinvoice_itemrec', 'linvoice_refno', 'invoice_refno', 'Invoice'],
    ];

    public function __construct(private readonly Database $db)
    {
    }

    public function run(?string $archivePath = null, ?string $customerId = null, bool $laterCopiesOnly = false): array
    {
        $pdo = $this->db->pdo();
        $apply = $archivePath !== null;
        $repairs = [];
        $skipped = [];
        $pdo->beginTransaction();
        try {
            foreach (self::TYPES as $type => [$table, $items, $itemRef, $link, $label]) {
                $query = "SELECT d.lid, d.lrefno, d.lmain_id, d.lsales_refno, so.{$link} AS current_ref,
                        (SELECT MIN(cur.lid) FROM {$table} cur WHERE cur.lmain_id = d.lmain_id AND cur.lrefno = so.{$link}) AS current_lid
                    FROM {$table} d
                    INNER JOIN tbltransaction so ON so.lmain_id = d.lmain_id AND so.lrefno = d.lsales_refno
                        AND so.lcustomerid = d.lcustomerid
                    WHERE COALESCE(d.lcancel, 0) = 0 AND LOWER(COALESCE(d.lstatus, '')) <> 'cancelled'
                        AND COALESCE(so.lcancel, 0) = 0
                        AND COALESCE(so.{$link}, '') <> '' AND so.{$link} <> d.lrefno";
                $params = [];
                if ($customerId !== null) {
                    $query .= ' AND d.lcustomerid = :customer';
                    $params['customer'] = $customerId;
                }
                $stmt = $pdo->prepare($query);
                $stmt->execute($params);
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $key) {
                    // Optionally keep the earlier record when the Sales Order links to a later copy.
                    if ($laterCopiesOnly && (int) $key['lid'] < (int) ($key['current_lid'] ?? 0)) {
                        $skipped[] = ['type' => $type, 'refno' => $key['lrefno'], 'reason' => 'sales order links to a later copy'];
                        continue;
                    }
                    if ($apply) SalesDocumentGuard::lockOrder($pdo, (int) $key['lmain_id'], $key['lsales_refno']);
                    $repair = $this->assess($pdo, $type, $key, $apply);
                    if (isset($repair['reason'])) {
                        $skipped[] = ['type' => $type, 'refno' => $key['lrefno'], 'reason' => $repair['reason']];
                    } else {
                        $repairs[] = $repair;
                    }
                }
            }

            if ($apply && $repairs !== []) {
                $this->archive($archivePath, $repairs);
                foreach ($repairs as $repair) {
                    [$table] = self::TYPES[$repair['type']];
                    $cancel = $repair['type'] === 'invoice' ? ', lcancel_invoice = 1' : '';
                    $stmt = $pdo->prepare("UPDATE {$table} SET lcancel = 1, lstatus = 'Cancelled'{$cancel} WHERE lid = :id AND lmain_id = :main_id AND lrefno = :refno");
                    $stmt->execute(['id' => $repair['document']['lid'], 'main_id' => $repair['document']['lmain_id'], 'refno' => $repair['document']['lrefno']]);
                    if ($stmt->rowCount() !== 1) throw new RuntimeException('Document changed during duplicate repair');
                    foreach ($repair['inventory'] as $row) {
                        $delete = $pdo->prepare('DELETE FROM tblinventory_logs WHERE lid = :id AND lrefno = :refno');
                        $delete->execute(['id' => $row['lid'], 'refno' => $row['lrefno']]);
                        if ($delete->rowCount() !== 1) throw new RuntimeException('Stock movement changed during duplicate repair');
                    }
                    foreach ($repair['ledger'] as $row) {
                        $delete = $pdo->prepare('DELETE FROM tblledger WHERE lid = :id AND lrefno = :refno AND lmainid = :main_id');
                        $delete->execute(['id' => $row['lid'], 'refno' => $row['lrefno'], 'main_id' => $row['lmainid']]);
                        if ($delete->rowCount() !== 1) throw new RuntimeException('Ledger changed during duplicate repair');
                    }
                }
            }
            $pdo->commit();
        } catch (\Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $error;
        }

        return [
            'applied' => $apply,
            'documents' => count($repairs),
            'ledger_rows' => array_sum(array_map(static fn (array $r): int => count($r['ledger']), $repairs)),
            'inventory_rows' => array_sum(array_map(static fn (array $r): int => count($r['inventory']), $repairs)),
            'duplicate_debit' => array_sum(array_map(static fn (array $r): float => array_sum(array_column($r['ledger'], 'ldebit')), $repairs)),
            'copies' => array_map(static fn (array $r): array => ['type' => $r['type'], 'number' => $r['document']['linvoice_no'], 'refno' => $r['document']['lrefno'], 'keep' => $r['current_ref']], $repairs),
            'skipped' => $skipped,
            'archive' => $repairs !== [] ? $archivePath : null,
        ];
    }

    private function assess(PDO $pdo, string $type, array $key, bool $lock): array
    {
        [$table, $items, $itemRef, $link, $label] = self::TYPES[$type];
        $suffix = $lock ? ' FOR UPDATE' : '';
        $read = static function (string $sql, array $params) use ($pdo, $suffix): array {
            $stmt = $pdo->prepare($sql . $suffix);
            $stmt->execute($params);
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        };
        $orders = $read('SELECT * FROM tbltransaction WHERE lmain_id = ? AND lrefno = ?', [$key['lmain_id'], $key['lsales_refno']]);
        if (count($orders) !== 1 || ($orders[0][$link] ?? '') !== $key['current_ref']) return ['reason' => 'source link changed or ambiguous'];
        $documents = $read("SELECT * FROM {$table} WHERE lmain_id = ? AND lrefno IN (?, ?)", [$key['lmain_id'], $key['lrefno'], $key['current_ref']]);
        if (count($documents) !== 2) return ['reason' => 'missing or ambiguous documents'];
        $byRef = array_column($documents, null, 'lrefno');
        $old = $byRef[$key['lrefno']];
        $current = $byRef[$key['current_ref']];
        foreach ([$old, $current] as $document) {
            if ($document['lsales_refno'] !== $key['lsales_refno'] || $document['lcustomerid'] !== $orders[0]['lcustomerid']
                || (int) ($document['lcancel'] ?? 0) !== 0 || (int) ($document['lcancel_invoice'] ?? 0) !== 0
                || strtolower((string) $document['lstatus']) !== 'posted') return ['reason' => 'documents do not belong to the same active sale'];
        }
        $oldItems = $read("SELECT * FROM {$items} WHERE {$itemRef} = ? ORDER BY lid", [$key['lrefno']]);
        $currentItems = $read("SELECT * FROM {$items} WHERE {$itemRef} = ? ORDER BY lid", [$key['current_ref']]);
        if ($oldItems === [] || $this->itemSignature($oldItems) !== $this->itemSignature($currentItems)
            || strtolower(trim((string) ($old['ltax_type'] ?? ''))) !== strtolower(trim((string) ($current['ltax_type'] ?? '')))) {
            return ['reason' => 'items, quantities, prices, or tax differ'];
        }

        // Preserve documents with payments, returns, or freight references.
        foreach ([['tblcollection_item_transactions', 'ltransaction_refno'], ['tblcredit_return_item', 'ltransaction_item_id'], ['tbldebit_memo', 'ltrans_refno']] as [$dependency, $column]) {
            if ($read("SELECT * FROM {$dependency} WHERE {$column} = ?", [$key['lrefno']]) !== []) return ['reason' => 'document has dependent ' . $dependency . ' records'];
        }
        // Stock movement may be removed only when it is exactly this copy's own stock-out.
        $inventory = $read('SELECT * FROM tblinventory_logs WHERE lrefno = ? ORDER BY lid', [$key['lrefno']]);
        if ($inventory !== [] && !$this->inventoryMirrorsItems($inventory, $oldItems, $label)) {
            return ['reason' => 'stock movement does not mirror the document items'];
        }
        $ledger = $read('SELECT * FROM tblledger WHERE lrefno = ?', [$key['lrefno']]);
        if ($ledger !== []) {
            $canonicalLedger = $read('SELECT * FROM tblledger WHERE lrefno = ? AND lmainid = ?', [$key['current_ref'], $key['lmain_id']]);
            if (count($ledger) !== 1 || count($canonicalLedger) !== 1) return ['reason' => 'ledger postings are ambiguous'];
            foreach ([$ledger[0], $canonicalLedger[0]] as $row) {
                if ((int) $row['lmainid'] !== (int) $key['lmain_id'] || $row['lcustomerid'] !== $old['lcustomerid']
                    || $row['ltype'] !== 'Debit' || $row['lref_name'] !== $label || (float) $row['lcredit'] !== 0.0
                    || (float) $row['lpdc'] !== 0.0 || !empty($row['lcollection_id'])
                    || (float) $row['ldebit'] <= 0 || round((float) $row['lamt'], 2) !== round((float) $row['ldebit'], 2)
                    || round((float) $row['ldebit'], 2) !== round((float) $canonicalLedger[0]['ldebit'], 2)) return ['reason' => 'ledger values differ or include other charges'];
            }
        }
        return ['type' => $type, 'current_ref' => $key['current_ref'], 'document' => $old, 'items' => $oldItems, 'ledger' => $ledger, 'inventory' => $inventory];
    }

    private function inventoryMirrorsItems(array $logs, array $items, string $label): bool
    {
        if (count($logs) !== count($items)) return false;
        $logSignature = [];
        foreach ($logs as $log) {
            if ((string) ($log['ltransaction_type'] ?? '') !== $label || (float) ($log['lin'] ?? 0) !== 0.0
                || (float) ($log['lout'] ?? 0) <= 0 || trim((string) ($log['lstatus_logs'] ?? '')) !== '-') return false;
            $logSignature[] = json_encode([round((float) $log['lout'], 4), round((float) $log['lprice'], 2)], JSON_THROW_ON_ERROR);
        }
        $itemSignature = array_map(static fn (array $r): string => json_encode([round((float) $r['lqty'], 4), round((float) $r['lprice'], 2)], JSON_THROW_ON_ERROR), $items);
        sort($logSignature);
        sort($itemSignature);
        return $logSignature === $itemSignature;
    }

    private function itemSignature(array $rows): array
    {
        $signatures = array_map(static fn (array $r): string => json_encode([
            $r['litemcode'], $r['lpartno'], $r['ldesc'], $r['lbrand'],
            (float) $r['lqty'], (float) $r['lprice'], trim((string) ($r['lremark'] ?? '')),
        ], JSON_THROW_ON_ERROR), $rows);
        sort($signatures);
        return $signatures;
    }

    private function archive(string $path, array $repairs): void
    {
        $json = json_encode(['database' => $this->db->pdo()->query('SELECT DATABASE()')->fetchColumn(), 'archived_at' => date(DATE_ATOM), 'repairs' => $repairs], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
        $handle = @fopen($path, 'x');
        if ($handle === false) throw new RuntimeException('Archive must be a new writable file');
        try {
            chmod($path, 0600);
            if (fwrite($handle, $json) !== strlen($json) || !fflush($handle)) throw new RuntimeException('Could not fully write duplicate archive');
        } finally {
            fclose($handle);
        }
    }
}
