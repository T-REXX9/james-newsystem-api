<?php

declare(strict_types=1);

namespace App\Support;

/** Read-time safeguards. Originals remain in storage for audit/reconciliation. */
final class AccountingReadGuard
{
    public static function document(string $type, string $alias): string
    {
        $invoice = $type === 'invoice';
        $table = $invoice ? 'tblinvoice_list' : 'tbldelivery_receipt';
        $otherTable = $invoice ? 'tbldelivery_receipt' : 'tblinvoice_list';
        $link = $invoice ? 'invoice_refno' : 'ldr_refno';
        $otherLink = $invoice ? 'ldr_refno' : 'invoice_refno';
        $active = self::activeDocument($invoice, 'read_guard_header');
        $current = self::activeDocument($invoice, 'read_guard_current');
        $other = self::activeDocument(!$invoice, 'read_guard_other');

        // A valid order link is stronger evidence than date/amount/product
        // similarity. An edited/reposted copy may have different item values.
        return <<<SQL
(
    (COALESCE({$alias}.lrefno, '') = '' OR NOT EXISTS (
        SELECT 1 FROM {$table} read_guard_header
        WHERE read_guard_header.lmain_id = {$alias}.lmain_id
          AND read_guard_header.lcustomerid = {$alias}.lcustomerid
          AND read_guard_header.lrefno = {$alias}.lrefno
          AND read_guard_header.lid < {$alias}.lid
          AND {$active}
    ))
    AND NOT EXISTS (
        SELECT 1 FROM tbltransaction read_guard_order
        WHERE read_guard_order.lmain_id = {$alias}.lmain_id
          AND read_guard_order.lcustomerid = {$alias}.lcustomerid
          AND read_guard_order.lrefno = {$alias}.lsales_refno
          AND (
              EXISTS (
                  SELECT 1 FROM {$table} read_guard_current
                  WHERE read_guard_current.lmain_id = read_guard_order.lmain_id
                    AND read_guard_current.lcustomerid = read_guard_order.lcustomerid
                    AND read_guard_current.lsales_refno = read_guard_order.lrefno
                    AND read_guard_current.lrefno = read_guard_order.{$link}
                    AND read_guard_current.lrefno <> {$alias}.lrefno
                    AND {$current}
              )
              OR (
                  NOT EXISTS (
                      SELECT 1 FROM {$table} read_guard_current
                      WHERE read_guard_current.lmain_id = read_guard_order.lmain_id
                        AND read_guard_current.lcustomerid = read_guard_order.lcustomerid
                        AND read_guard_current.lsales_refno = read_guard_order.lrefno
                        AND read_guard_current.lrefno = read_guard_order.{$link}
                        AND {$current}
                  )
                  AND EXISTS (
                      SELECT 1 FROM {$otherTable} read_guard_other
                      WHERE read_guard_other.lmain_id = read_guard_order.lmain_id
                        AND read_guard_other.lcustomerid = read_guard_order.lcustomerid
                        AND read_guard_other.lsales_refno = read_guard_order.lrefno
                        AND read_guard_other.lrefno = read_guard_order.{$otherLink}
                        AND {$other}
                  )
              )
          )
    )
)
SQL;
    }

    public static function ledger(string $alias = 'l'): string
    {
        $invoice = self::document('invoice', 'read_guard_invoice');
        $receipt = self::document('order_slip', 'read_guard_receipt');
        $sales = "LOWER(TRIM(COALESCE({$alias}.lref_name, '')))";
        $direction = "LOWER(TRIM(COALESCE({$alias}.ltype, '')))";
        // DCR references cover many separate payment allocations. Only a
        // stable collection item identity can prove a duplicated credit.
        $identity = "(({$direction} = 'debit' AND {$sales} IN ('invoice', 'order slip', 'order_slip', 'freight charges', 'debit memo'))"
            . " OR ({$direction} = 'credit' AND COALESCE({$alias}.lcollection_id, 0) > 0))";
        return <<<SQL
(
    NOT (
        {$direction} = 'debit'
        AND (
            ({$sales} = 'invoice'
             AND EXISTS (SELECT 1 FROM tblinvoice_list source_invoice WHERE source_invoice.lmain_id = {$alias}.lmainid AND source_invoice.lcustomerid = {$alias}.lcustomerid AND source_invoice.lrefno = {$alias}.lrefno)
             AND NOT EXISTS (SELECT 1 FROM tblinvoice_list read_guard_invoice WHERE read_guard_invoice.lmain_id = {$alias}.lmainid AND read_guard_invoice.lcustomerid = {$alias}.lcustomerid AND read_guard_invoice.lrefno = {$alias}.lrefno AND {$invoice}))
            OR ({$sales} IN ('order slip', 'order_slip')
             AND EXISTS (SELECT 1 FROM tbldelivery_receipt source_receipt WHERE source_receipt.lmain_id = {$alias}.lmainid AND source_receipt.lcustomerid = {$alias}.lcustomerid AND source_receipt.lrefno = {$alias}.lrefno)
             AND NOT EXISTS (SELECT 1 FROM tbldelivery_receipt read_guard_receipt WHERE read_guard_receipt.lmain_id = {$alias}.lmainid AND read_guard_receipt.lcustomerid = {$alias}.lcustomerid AND read_guard_receipt.lrefno = {$alias}.lrefno AND {$receipt}))
        )
    )
    AND NOT (
        COALESCE({$alias}.lrefno, '') <> '' AND {$identity}
        AND EXISTS (
            SELECT 1 FROM tblledger read_guard_prior
            WHERE read_guard_prior.lrefno = {$alias}.lrefno
              AND read_guard_prior.lmainid = {$alias}.lmainid
              AND read_guard_prior.lcustomerid = {$alias}.lcustomerid
              AND read_guard_prior.lid < {$alias}.lid
              AND LOWER(TRIM(COALESCE(read_guard_prior.ltype, ''))) = {$direction}
              AND REPLACE(LOWER(TRIM(COALESCE(read_guard_prior.lref_name, ''))), '_', ' ') = REPLACE({$sales}, '_', ' ')
              AND ROUND(COALESCE(read_guard_prior.ldebit, 0), 2) = ROUND(COALESCE({$alias}.ldebit, 0), 2)
              AND ROUND(COALESCE(read_guard_prior.lcredit, 0), 2) = ROUND(COALESCE({$alias}.lcredit, 0), 2)
              AND ROUND(COALESCE(read_guard_prior.lpdc, 0), 2) = ROUND(COALESCE({$alias}.lpdc, 0), 2)
              AND COALESCE(read_guard_prior.lcollection_id, 0) = COALESCE({$alias}.lcollection_id, 0)
              AND COALESCE(TRIM(read_guard_prior.lremarks), '') = COALESCE(TRIM({$alias}.lremarks), '')
              AND COALESCE(read_guard_prior.lcheck_no, '') = COALESCE({$alias}.lcheck_no, '')
              AND COALESCE(read_guard_prior.lcheckdate, '') = COALESCE({$alias}.lcheckdate, '')
              AND COALESCE(read_guard_prior.ldcr, '') = COALESCE({$alias}.ldcr, '')
        )
    )
)
SQL;
    }

    private static function activeDocument(bool $invoice, string $alias): string
    {
        $condition = "COALESCE(NULLIF(TRIM({$alias}.lcancel), ''), '0') = '0'";
        if ($invoice) $condition .= " AND COALESCE({$alias}.lcancel_invoice, 0) = 0 AND LOWER(COALESCE({$alias}.lstatus, '')) <> 'cancelled'";
        return '(' . $condition . ')';
    }
}
