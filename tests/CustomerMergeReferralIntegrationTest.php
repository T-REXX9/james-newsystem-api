<?php

declare(strict_types=1);

/**
 * Live MySQL check: merging customers keeps their referrals (case 195).
 *
 * Run with: php tests/CustomerMergeReferralIntegrationTest.php
 */

require __DIR__ . '/../src/bootstrap.php';

use App\Database;
use App\Repositories\ReferralDiscountRepository;
use App\Repositories\VipDocumentDiscountRepository;
use App\Services\CustomerMergeService;
use App\Support\Exceptions\HttpException;

$db = new Database(app_config());
$pdo = $db->pdo();
$referrals = new ReferralDiscountRepository($db);
$referrals->ensureTables();
$service = new CustomerMergeService($db);
$mainId = 1;
$stamp = 'MREF' . date('YmdHis') . random_int(1000, 9999);
$failures = 0;

$check = static function (bool $condition, string $label) use (&$failures): void {
    echo ($condition ? 'PASS' : 'FAIL') . ": {$label}\n";
    $failures += $condition ? 0 : 1;
};
$customer = static function (string $name) use ($pdo, $mainId, $stamp): string {
    $id = "{$stamp}-{$name}";
    $pdo->prepare(
        'INSERT INTO tblpatient (lmain_id, lsessionid, lcompany, lstatus, lprofile_type, lverification, lvat_type, lterms, lprice_group, lsales_person, ldeleted)
         VALUES (:main_id, :id, :company, 1, \'Old\', \'Verified\', \'VAT\', \'30 days\', \'Retail\', \'1\', 0)'
    )->execute(['main_id' => $mainId, 'id' => $id, 'company' => $id]);
    return $id;
};
$refer = static fn(string $referrer, string $referred): int => (int) $referrals->addReferral($mainId, 1, $referrer, $referred)['id'];
/** Posts an invoice of $customerId that used the referral. */
$use = static function (string $customerId, int $referralId) use ($pdo, $mainId, $stamp): string {
    $refno = "{$stamp}-INV{$referralId}";
    $pdo->prepare('INSERT INTO tblinvoice_list (linvoice_no, lmain_id, lrefno, lstatus, lcustomerid) VALUES (:no, :main_id, :refno, \'Posted\', :customer)')
        ->execute(['no' => $refno, 'main_id' => (string) $mainId, 'refno' => $refno, 'customer' => $customerId]);
    $pdo->prepare(
        'INSERT INTO tblvip_document_discount
            (lmain_id, ldocument_type, ldocument_refno, lcustomerid, lsales_date, lapplied, ltier, lpercentage, ldiscount_amount, ltotal_to_pay,
             lreferral_id, lreferral_name, lreferral_percentage, lreferral_amount)
         VALUES (:main_id, \'invoice\', :refno, :customer, \'2026-01-01\', 0, \'\', 0, 0, 90, :referral, \'Referral Discount\', 10, 10)'
    )->execute(['main_id' => $mainId, 'refno' => $refno, 'customer' => $customerId, 'referral' => $referralId]);
    return $refno;
};
$row = static function (int $id) use ($pdo): ?array {
    $stmt = $pdo->prepare('SELECT referrer_customer_id, referred_customer_id FROM customer_referrals WHERE id = :id');
    $stmt->execute(['id' => $id]);
    return $stmt->fetch(PDO::FETCH_NUM) ?: null;
};
$merge = static function (string $keep, string $gone) use ($service, $mainId): string {
    try {
        $result = $service->mergeGroup($mainId, $keep, [$gone], 'Referral merge test', 1);
        return $result['failed'][0]['message'] ?? '';
    } catch (HttpException $e) {
        return $e->getMessage();
    }
};

try {
    $a = $customer('A-keep');
    $aDup = $customer('A-dup');
    $b = $customer('B');
    $made = $refer($aDup, $b);
    $message = $merge($a, $aDup);
    $check($message === '', 'a customer who referred someone can be merged ' . $message);
    $check($row($made) === [$a, $b], 'the referral they made moves to the kept customer');

    $c = $customer('C-keep');
    $cDup = $customer('C-dup');
    $d = $customer('D');
    $received = $refer($d, $cDup);
    $message = $merge($c, $cDup);
    $check($message === '', 'a customer who was referred can be merged ' . $message);
    $check($row($received) === [$d, $c], 'the referral they came from points to the kept customer');

    $e = $customer('E-keep');
    $eDup = $customer('E-dup');
    $selfReferral = $refer($e, $eDup);
    $message = $merge($e, $eDup);
    $check($message === '', 'two records that referred each other can be merged ' . $message);
    $check($row($selfReferral) === null, 'an unused referral of the customer to themselves is removed');

    $f = $customer('F-keep');
    $fDup = $customer('F-dup');
    $g = $customer('G');
    $h = $customer('H');
    $first = $refer($g, $fDup);
    $second = $refer($h, $f);
    $message = $merge($f, $fDup);
    $check($message === '', 'two records that were both referred can be merged ' . $message);
    $check($row($first) === [$g, $f] && $row($second) === null, 'the first noted referral is kept, once');

    $i = $customer('I-keep');
    $iDup = $customer('I-dup');
    $unused = $refer($g, $i);
    $used = $refer($h, $iDup);
    $use($h, $used);
    $message = $merge($i, $iDup);
    $check($message === '', 'merging works when one of two referrals was used ' . $message);
    $check($row($used) === [$h, $i] && $row($unused) === null, 'the referral already used on an invoice is the one kept');

    $j = $customer('J-keep');
    $jDup = $customer('J-dup');
    $usedOne = $refer($g, $j);
    $usedTwo = $refer($h, $jDup);
    $use($g, $usedOne);
    $use($h, $usedTwo);
    $message = $merge($j, $jDup);
    $check(str_contains($message, 'both referral discounts were already used'), 'two used referrals stop the merge with a clear reason: ' . $message);
    $check($row($usedOne) === [$g, $j] && $row($usedTwo) === [$h, $jDup], 'a stopped merge leaves both referrals unchanged');

    $k = $customer('K-keep');
    $kDup = $customer('K-dup');
    $l = $customer('L');
    $billed = $refer($kDup, $l);
    $invoice = $use($kDup, $billed);
    $message = $merge($k, $kDup);
    $check($message === '', 'a customer with a used referral discount can be merged ' . $message);
    $listed = $referrals->listForReferrer($mainId, $k);
    $check(count($listed) === 1 && $listed[0]['status'] === 'used', 'the used discount cannot be used again after the merge');
    $check($referrals->stillUsableBy($mainId, $k, $billed, [['invoice', $invoice]]), 'the invoice keeps its referral discount when saved again');
    $saved = (new VipDocumentDiscountRepository($db))->get('invoice', $invoice);
    $check(abs((float) ($saved['referral_amount'] ?? $saved['referral_discount_amount'] ?? $saved['lreferral_amount'] ?? 0) - 10.0) < 0.001, 'the billed discount amount is unchanged');
} finally {
    $like = $stamp . '%';
    $ids = $pdo->prepare('SELECT id FROM customer_merge_requests WHERE main_id = :main_id AND survivor_session_id LIKE :s');
    $ids->execute(['main_id' => $mainId, 's' => $like]);
    foreach ($ids->fetchAll(PDO::FETCH_COLUMN) as $mergeId) {
        $pdo->prepare('DELETE FROM tblaudit_trail WHERE lmain_id = :main_id AND lrefno = :refno')->execute(['main_id' => $mainId, 'refno' => 'merge:' . $mergeId]);
        foreach (['customer_merge_transfer_log' => 'merge_id', 'customer_merge_redirects' => 'merge_id', 'customer_merge_requests' => 'id'] as $table => $column) {
            $pdo->prepare("DELETE FROM {$table} WHERE {$column} = :id")->execute(['id' => $mergeId]);
        }
    }
    $pdo->prepare('DELETE FROM tblaudit_trail WHERE lmain_id = :main_id AND lrefno LIKE :s')->execute(['main_id' => $mainId, 's' => $like]);
    $pdo->prepare('DELETE FROM customer_referrals WHERE main_id = :main_id AND (referrer_customer_id LIKE :s OR referred_customer_id LIKE :s2)')->execute(['main_id' => $mainId, 's' => $like, 's2' => $like]);
    $pdo->prepare('DELETE FROM tblvip_document_discount WHERE lmain_id = :main_id AND ldocument_refno LIKE :s')->execute(['main_id' => $mainId, 's' => $like]);
    $pdo->prepare('DELETE FROM tblinvoice_list WHERE lrefno LIKE :s')->execute(['s' => $like]);
    $pdo->prepare('DELETE FROM tblpatient WHERE lmain_id = :main_id AND lsessionid LIKE :s')->execute(['main_id' => $mainId, 's' => $like]);
}

if ($failures > 0) {
    echo "{$failures} referral merge check(s) failed.\n";
    exit(1);
}
echo "All referral merge checks passed.\n";
