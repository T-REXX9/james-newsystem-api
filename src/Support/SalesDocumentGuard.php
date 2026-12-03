<?php

declare(strict_types=1);

namespace App\Support;

use PDO;
use RuntimeException;

/** Serialize document creation and unposting on the source Sales Order. */
final class SalesDocumentGuard
{
    public static function lockOrder(PDO $pdo, int $mainId, string $salesRefno): bool
    {
        $lock = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE';
        $stmt = $pdo->prepare(
            'SELECT lid FROM tbltransaction WHERE lmain_id = :main_id AND lrefno = :refno' . $lock
        );
        $stmt->execute(['main_id' => $mainId, 'refno' => $salesRefno]);
        return $stmt->fetchColumn() !== false;
    }

    public static function assertCanActivate(PDO $pdo, int $mainId, string $salesRefno, string $existingType = '', string $existingRef = ''): void
    {
        if ($salesRefno === '') {
            return; // Standalone documents have no source order to serialize.
        }
        if (!self::lockOrder($pdo, $mainId, $salesRefno)) {
            throw new RuntimeException('Source sales order not found');
        }

        // Reposting the authoritative document is idempotent even when legacy
        // copies await reconciliation. Those copies must not block its workflow.
        if ($existingRef !== '' && in_array($existingType, ['invoice', 'order_slip'], true)) {
            $stmt = $pdo->prepare('SELECT invoice_refno, ldr_refno FROM tbltransaction WHERE lmain_id = :main_id AND lrefno = :refno');
            $stmt->execute(['main_id' => $mainId, 'refno' => $salesRefno]);
            $order = $stmt->fetch(PDO::FETCH_ASSOC);
            $link = $existingType === 'invoice' ? 'invoice_refno' : 'ldr_refno';
            $otherLink = $existingType === 'invoice' ? 'ldr_refno' : 'invoice_refno';
            if (($order[$link] ?? '') === $existingRef && trim((string) ($order[$otherLink] ?? '')) === '') return;
        }

        $invoice = PostedSalesDocumentSql::invoiceIsPosted('d');
        $receipt = PostedSalesDocumentSql::deliveryReceiptIsPosted('d');
        foreach ([['invoice', 'tblinvoice_list', $invoice], ['order_slip', 'tbldelivery_receipt', $receipt]] as [$type, $table, $active]) {
            $except = $type === $existingType ? ' AND d.lrefno <> :existing_ref' : '';
            $stmt = $pdo->prepare(
                "SELECT lrefno FROM {$table} d
                 WHERE d.lmain_id = :main_id AND d.lsales_refno = :sales_refno AND {$active}{$except} LIMIT 1"
            );
            $params = ['main_id' => $mainId, 'sales_refno' => $salesRefno];
            if ($except !== '') $params['existing_ref'] = $existingRef;
            $stmt->execute($params);
            if ($stmt->fetchColumn() !== false) {
                throw new RuntimeException('Sales order already has an invoice or order slip. Open the existing document or unpost it before converting again.');
            }
        }
    }
}
