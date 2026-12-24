<?php

declare(strict_types=1);

// Year detail must count every ledger entry once, including bounced or
// cancelled checks, which the ledger stores as negative credits (case 197).

require __DIR__ . '/../src/Repositories/StatementOfAccountRepository.php';

use App\Repositories\StatementOfAccountRepository;

$repository = (new ReflectionClass(StatementOfAccountRepository::class))->newInstanceWithoutConstructor();
$map = new ReflectionMethod(StatementOfAccountRepository::class, 'mapYearlyEntry');

$entry = static fn (array $row): array => $map->invoke($repository, $row + [
    'lid' => 1, 'lref_name' => 'DCR', 'reference' => 'CHECK', 'debit' => 0, 'credit' => 0,
    'ldatetime' => '2026-03-10 09:00:00', 'lcheckdate' => '', 'lcheck_no' => '', 'ldcr' => '', 'remarks' => '',
], 0);

$check = static function (bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
};

$payment = $entry(['credit' => 500, 'lcheckdate' => '2026-02-01', 'lcheck_no' => 'SBA 1', 'ldcr' => 'DCR-0537']);
$check($payment['bucket'] === 'payments' && $payment['date'] === '2026-02-01', 'payment is dated by its check date');

$bounced = $entry(['credit' => -500, 'lcheckdate' => '2026-02-01', 'lcheck_no' => 'SBA 1', 'remarks' => '1st Bounce - DAIF']);
$check($bounced['bucket'] === 'payments' && $bounced['credit'] === -500.0, 'bounced check is deducted from payments');
$check($bounced['date'] === '2026-03-10', 'bounced check keeps the date it was reversed');
$check($bounced['description'] === 'Payment bounced' && $bounced['detail']['check_detail'] === 'SBA 1 (bounced)', 'bounced check is labelled');

$cancelled = $entry(['credit' => -500, 'remarks' => 'CANCELLED - DOUBLE POSTING']);
$check($cancelled['description'] === 'Payment cancelled', 'cancelled payment is labelled');

$return = $entry(['lref_name' => 'Credit Memo', 'credit' => 300, 'remarks' => 'Sales Return:wrong discount given']);
$check($return['description'] === 'Sales return' && $return['bucket'] === 'other_credits', 'sales return is never a discount');

$discount = $entry(['lref_name' => 'Adjustment', 'credit' => 100, 'remarks' => 'Adjustment: 10%VIP GOLD DISCOUNT ORDER REF # N-D37898']);
$check($discount['bucket'] === 'discounts' && $discount['detail']['order_ref'] === 'N-D37898', 'discount keeps its order reference');

echo "StatementOfAccountYearDetailTest passed\n";
