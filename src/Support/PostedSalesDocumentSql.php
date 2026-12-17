<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Canonical legacy Sales Report document rules.
 *
 * A posted sale is an uncancelled invoice or delivery receipt. Sales orders
 * are references for those documents, not posted sales in their own right.
 */
final class PostedSalesDocumentSql
{
    public static function invoiceIsPosted(string $alias = 'l'): string
    {
        // Posted invoices also carry a separate cancellation flag. Normalize
        // lcancel because posted documents commonly store it as 0 or blank.
        return sprintf(
            "(COALESCE(NULLIF(TRIM(%1\$s.lcancel), ''), '0') = '0' AND COALESCE(%1\$s.lcancel_invoice, 0) = 0 AND LOWER(COALESCE(%1\$s.lstatus, '')) <> 'cancelled')",
            $alias
        );
    }

    public static function deliveryReceiptIsPosted(string $alias = 'l'): string
    {
        return sprintf("COALESCE(NULLIF(TRIM(%s.lcancel), ''), '0') = '0'", $alias);
    }

    /**
     * One row per posted document, using the same amounts as the current-month
     * sales CTE. Filters are internal SQL; bind their values in the caller.
     * Required tenant parameters: :purchase_invoice_main_id, :purchase_receipt_main_id.
     *
     * With $beforeVipDiscount the invoice amounts keep any VIP discount, which
     * is the spend basis for VIP Silver/Gold thresholds: a VIP discount is a
     * customer benefit and must not lower next month's tier.
     */
    public static function customerPurchaseDocumentsSql(
        string $invoiceFilter,
        string $receiptFilter,
        bool $beforeVipDiscount = false
    ): string {
        $invoiceVipDeduction = $beforeVipDiscount
            ? '0'
            : '(CASE WHEN COALESCE(vip.lapplied, 0) = 1 THEN COALESCE(vip.ldiscount_amount, 0) ELSE 0 END + COALESCE(vip.lreferral_amount, 0))';
        $invoicePosted = self::invoiceIsPosted('l') . ' AND ' . AccountingReadGuard::document('invoice', 'l');
        $receiptPosted = self::deliveryReceiptIsPosted('l') . ' AND ' . AccountingReadGuard::document('order_slip', 'l');

        return <<<SQL
SELECT
    CONCAT('invoice:', l.lrefno) AS id,
    l.lcustomerid AS contact_id,
    l.ldate AS purchase_date,
    GREATEST(
        SUM(COALESCE(i.lqty, 0) * COALESCE(i.lprice, 0)
            * CASE WHEN LOWER(COALESCE(l.ltax_type, '')) = 'exclusive' THEN 1.12 ELSE 1 END)
        - {$invoiceVipDeduction},
        0
    ) AS total_amount
FROM tblinvoice_list l
INNER JOIN tblinvoice_itemrec i ON i.linvoice_refno = l.lrefno
LEFT JOIN tblvip_document_discount vip
  ON vip.lmain_id = l.lmain_id
 AND vip.ldocument_type = 'invoice'
 AND vip.ldocument_refno = l.lrefno
WHERE l.lmain_id = :purchase_invoice_main_id
  AND {$invoicePosted}
  AND COALESCE(l.lcustomerid, '') <> ''
  AND ({$invoiceFilter})
GROUP BY l.lrefno, l.lcustomerid, l.ldate, vip.lapplied, vip.ldiscount_amount, vip.lreferral_amount

UNION ALL

SELECT
    CONCAT('order_slip:', l.lrefno) AS id,
    l.lcustomerid AS contact_id,
    l.ldate AS purchase_date,
    SUM(COALESCE(i.lqty, 0) * COALESCE(i.lprice, 0)) AS total_amount
FROM tbldelivery_receipt l
INNER JOIN tbldelivery_receipt_items i ON i.lor_refno = l.lrefno
WHERE l.lmain_id = :purchase_receipt_main_id
  AND {$receiptPosted}
  AND COALESCE(l.lcustomerid, '') <> ''
  AND ({$receiptFilter})
GROUP BY l.lrefno, l.lcustomerid, l.ldate
SQL;
    }

    public static function lastMonthCustomerSalesCte(): string
    {
        $filter = "l.ldate >= DATE_SUB(DATE_FORMAT(CURDATE(), '%Y-%m-01'), INTERVAL 1 MONTH)
          AND l.ldate < DATE_FORMAT(CURDATE(), '%Y-%m-01')";
        // Last-month sales only feed VIP tiers, so they count spend before VIP discounts.
        $documents = self::customerPurchaseDocumentsSql($filter, $filter, true);
        return <<<SQL
sales_report_last_month AS (
    SELECT contact_id AS customer_id, SUM(total_amount) AS last_month_sales
    FROM ({$documents}) posted_documents
    GROUP BY contact_id
)
SQL;
    }

    /**
     * CTEs for current-month posted sales grouped by customer. The document
     * rules and invoice VAT calculation deliberately match SalesReportRepository.
     *
     * Required named parameters: :sales_report_invoice_main_id and
     * :sales_report_dr_main_id.
     */
    public static function currentMonthCustomerSalesCtes(): string
    {
        $invoicePosted = self::invoiceIsPosted('l') . ' AND ' . AccountingReadGuard::document('invoice', 'l');
        $receiptPosted = self::deliveryReceiptIsPosted('l') . ' AND ' . AccountingReadGuard::document('order_slip', 'l');

        return <<<SQL
posted_sales_current_month_documents AS (
    SELECT
        invoice_sales.customer_id,
        invoice_sales.customer_name,
        invoice_sales.sale_date,
        MAX(invoice_sales.sale_at) AS sale_at,
        SUM(invoice_sales.amount) AS amount,
        SUM(invoice_sales.vip_spend) AS vip_spend,
        COUNT(*) AS document_count
    FROM (
        SELECT
            l.lrefno,
            l.lcustomerid AS customer_id,
            NULLIF(TRIM(l.lcustomer_name), '') AS customer_name,
            DATE(l.ldate) AS sale_date,
            MAX(l.ldate) AS sale_at,
            SUM(COALESCE(i.lqty, 0) * COALESCE(i.lprice, 0)
                * CASE WHEN LOWER(COALESCE(l.ltax_type, '')) = 'exclusive' THEN 1.12 ELSE 1 END) AS vip_spend,
            GREATEST(
                SUM(COALESCE(i.lqty, 0) * COALESCE(i.lprice, 0)
                    * CASE WHEN LOWER(COALESCE(l.ltax_type, '')) = 'exclusive' THEN 1.12 ELSE 1 END)
                - (CASE WHEN COALESCE(vip.lapplied, 0) = 1 THEN COALESCE(vip.ldiscount_amount, 0) ELSE 0 END + COALESCE(vip.lreferral_amount, 0)),
                0
            ) AS amount
        FROM tblinvoice_list l
        INNER JOIN tblinvoice_itemrec i ON i.linvoice_refno = l.lrefno
        LEFT JOIN tblvip_document_discount vip
          ON vip.lmain_id = l.lmain_id
         AND vip.ldocument_type = 'invoice'
         AND vip.ldocument_refno = l.lrefno
        WHERE l.lmain_id = :sales_report_invoice_main_id
          AND {$invoicePosted}
          AND l.ldate >= DATE_FORMAT(CURDATE(), '%Y-%m-01')
          AND l.ldate < DATE_ADD(CURDATE(), INTERVAL 1 DAY)
          AND COALESCE(l.lcustomerid, '') <> ''
        GROUP BY l.lrefno, l.lcustomerid, l.lcustomer_name, DATE(l.ldate), vip.lapplied, vip.ldiscount_amount, vip.lreferral_amount
    ) invoice_sales
    GROUP BY invoice_sales.customer_id, invoice_sales.customer_name, invoice_sales.sale_date

    UNION ALL

    SELECT
        l.lcustomerid AS customer_id,
        NULLIF(TRIM(l.lcustomer_name), '') AS customer_name,
        DATE(l.ldate) AS sale_date,
        MAX(l.ldate) AS sale_at,
        SUM(COALESCE(i.lqty, 0) * COALESCE(i.lprice, 0)) AS amount,
        SUM(COALESCE(i.lqty, 0) * COALESCE(i.lprice, 0)) AS vip_spend,
        COUNT(DISTINCT l.lrefno) AS document_count
    FROM tbldelivery_receipt l
    INNER JOIN tbldelivery_receipt_items i ON i.lor_refno = l.lrefno
    WHERE l.lmain_id = :sales_report_dr_main_id
      AND {$receiptPosted}
      AND l.ldate >= DATE_FORMAT(CURDATE(), '%Y-%m-01')
      AND l.ldate < DATE_ADD(CURDATE(), INTERVAL 1 DAY)
      AND COALESCE(l.lcustomerid, '') <> ''
    GROUP BY l.lcustomerid, NULLIF(TRIM(l.lcustomer_name), ''), DATE(l.ldate)
),
sales_report_current_month AS (
    SELECT
        customer_id,
        MAX(customer_name) AS customer_name,
        MIN(sale_date) AS first_sale_date,
        MAX(sale_date) AS last_sale_date,
        MAX(sale_at) AS last_sale_at,
        SUM(amount) AS current_month_sales,
        -- VIP Silver/Gold progress counts spend before VIP discounts.
        SUM(vip_spend) AS current_month_vip_spend,
        SUM(document_count) AS document_count
    FROM posted_sales_current_month_documents
    GROUP BY customer_id
)
SQL;
    }

    /**
     * Current-month posted sales documents whose customer identifier is blank.
     * Kept separate from the customer-keyed CTE so existing consumers retain
     * their current customer grouping behavior while company totals can still
     * reconcile all posted documents.
     */
    public static function currentMonthBlankCustomerSalesCte(): string
    {
        $invoicePosted = self::invoiceIsPosted('l') . ' AND ' . AccountingReadGuard::document('invoice', 'l');
        $receiptPosted = self::deliveryReceiptIsPosted('l') . ' AND ' . AccountingReadGuard::document('order_slip', 'l');

        return <<<SQL
posted_sales_current_month_blank_customer AS (
    SELECT COALESCE(SUM(document_sales.amount), 0) AS amount
    FROM (
        SELECT invoice_sales.amount
        FROM (
            SELECT
                l.lrefno,
                GREATEST(
                    SUM(COALESCE(i.lqty, 0) * COALESCE(i.lprice, 0)
                        * CASE WHEN LOWER(COALESCE(l.ltax_type, '')) = 'exclusive' THEN 1.12 ELSE 1 END)
                    - (CASE WHEN COALESCE(vip.lapplied, 0) = 1 THEN COALESCE(vip.ldiscount_amount, 0) ELSE 0 END + COALESCE(vip.lreferral_amount, 0)),
                    0
                ) AS amount
            FROM tblinvoice_list l
            INNER JOIN tblinvoice_itemrec i ON i.linvoice_refno = l.lrefno
            LEFT JOIN tblvip_document_discount vip
              ON vip.lmain_id = l.lmain_id
             AND vip.ldocument_type = 'invoice'
             AND vip.ldocument_refno = l.lrefno
            WHERE l.lmain_id = :blank_sales_invoice_main_id
              AND {$invoicePosted}
              AND l.ldate >= DATE_FORMAT(CURDATE(), '%Y-%m-01')
              AND l.ldate < DATE_ADD(CURDATE(), INTERVAL 1 DAY)
              AND COALESCE(l.lcustomerid, '') = ''
            GROUP BY l.lrefno, vip.lapplied, vip.ldiscount_amount, vip.lreferral_amount
        ) invoice_sales

        UNION ALL

        SELECT SUM(COALESCE(i.lqty, 0) * COALESCE(i.lprice, 0)) AS amount
        FROM tbldelivery_receipt l
        INNER JOIN tbldelivery_receipt_items i ON i.lor_refno = l.lrefno
        WHERE l.lmain_id = :blank_sales_receipt_main_id
          AND {$receiptPosted}
          AND l.ldate >= DATE_FORMAT(CURDATE(), '%Y-%m-01')
          AND l.ldate < DATE_ADD(CURDATE(), INTERVAL 1 DAY)
          AND COALESCE(l.lcustomerid, '') = ''
    ) document_sales
)
SQL;
    }
}
