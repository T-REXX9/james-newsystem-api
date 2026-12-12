<?php

declare(strict_types=1);

// Staff Activity (case 193): every timeline entry opens the exact place —
// page, record, tab and item. Uses disposable rows under main 999401 and
// removes them at the end.

require __DIR__ . '/../src/bootstrap.php';

use App\Database;
use App\Services\StaffActivityBuilder;
use App\Services\StaffActivityLinkResolver;

$db = new Database(app_config());
$pdo = $db->pdo();
$mainId = 999401;
$userId = 999402;
$contact = 'SALINKTEST-CONTACT-1';
$resolver = new StaffActivityLinkResolver($pdo);

$passed = 0;
$failed = 0;
$check = static function (string $name, bool $ok, mixed $got = null) use (&$passed, &$failed): void {
    $ok ? $passed++ : $failed++;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($ok ? '' : ' got ' . json_encode($got)) . PHP_EOL;
};
$cleanup = static function () use ($pdo, $mainId): void {
    $pdo->prepare('DELETE m FROM call_report_messages m JOIN call_report_threads t ON t.id = m.thread_id WHERE t.main_id = ?')->execute([$mainId]);
    $pdo->prepare('DELETE FROM call_report_threads WHERE main_id = ?')->execute([$mainId]);
    $pdo->prepare('DELETE FROM tblpatient WHERE lmain_id = ?')->execute([$mainId]);
    $pdo->prepare('DELETE FROM daily_call_qa_subjects WHERE main_id = ?')->execute([$mainId]);
    $pdo->prepare('DELETE FROM tbldelivery_receipt WHERE lmain_id = ?')->execute([$mainId]);
    $pdo->prepare('DELETE FROM tblterms WHERE lmainid = ?')->execute([$mainId]);
    $pdo->prepare('DELETE FROM tblcollection WHERE lmain_id = ?')->execute([$mainId]);
};
$link = static function (array $event) use ($resolver, $mainId, $userId): ?array {
    return $resolver->resolve($mainId, $userId, [$event])[0]['link'] ?? null;
};

$cleanup();
try {
    $pdo->prepare(
        "INSERT INTO call_report_threads (main_id, contact_id, call_log_refno, agent_user_id, agent_name, report_body, created_at)
         VALUES (?, ?, 'SALINKTEST', ?, 'Test Agent', 'Report', '2026-12-11 09:00:00')"
    )->execute([$mainId, $contact, $userId]);
    $threadId = (string) $pdo->lastInsertId();
    $insertMessage = $pdo->prepare(
        "INSERT INTO call_report_messages (thread_id, sender_user_id, sender_name, sender_role, body, created_at)
         VALUES (?, ?, 'Test Agent', 'agent', ?, ?)"
    );
    $insertMessage->execute([$threadId, $userId, 'first', '2026-12-11 09:07:10']);
    $firstMessage = (string) $pdo->lastInsertId();
    $insertMessage->execute([$threadId, $userId, 'second', '2026-12-11 09:07:40']);
    $secondMessage = (string) $pdo->lastInsertId();

    // New entries: recorded route and IDs.
    $got = $link(['kind' => 'action', 'at' => '2026-12-11 09:07:10', 'page' => 'Daily Call Monitoring Dashboard',
        'action' => 'Add Customers Sales Report Messages', 'refno' => $contact,
        'target_route' => '/api/v1/daily-call-monitoring/customers/{contactId}/sales-report-messages',
        'target_refs' => json_encode(['contactId' => $contact, 'created' => '777'])]);
    $check('call report message opens Call Report tab at that message',
        $got === ['tab' => 'home', 'payload' => ['contactId' => $contact, 'detailTab' => 'sales-report', 'activityRef' => '777']], $got);

    $got = $link(['kind' => 'action', 'at' => '2026-12-11 10:00:00', 'page' => 'Daily Collection Entry', 'action' => 'Add Collection Payment',
        'refno' => 'R1', 'target_route' => '/api/v1/collections/{collectionRefno}/payments',
        'target_refs' => json_encode(['collectionRefno' => 'R1', 'created' => '555'])]);
    $check('added payment opens its collection at that payment line',
        $got === ['tab' => 'accounting-transactions-daily-collection-entry', 'payload' => ['collectionRefNo' => 'R1', 'focusId' => '555']], $got);

    $got = $link(['kind' => 'action', 'at' => '2026-12-11 10:00:00', 'page' => 'Daily Call Monitoring Dashboard', 'action' => 'Add Incident Reports',
        'refno' => 'IR-9', 'target_route' => '/api/v1/daily-call-monitoring/incident-reports',
        'target_refs' => json_encode(['contact_id' => $contact, 'created' => 'IR-9'])]);
    $check('new incident report opens Incident Reports tab at that report',
        $got === ['tab' => 'home', 'payload' => ['contactId' => $contact, 'detailTab' => 'incident', 'focusId' => 'IR-9']], $got);

    $insertSubject = $pdo->prepare(
        "INSERT INTO daily_call_qa_subjects (main_id, folder_id, question, answer, sort_order, version, created_by, updated_by, deleted_at)
         VALUES (?, 0, 'Q', 'A', 0, 1, ?, ?, ?)"
    );
    $insertSubject->execute([$mainId, $userId, $userId, null]);
    $subjectId = (string) $pdo->lastInsertId();
    $insertSubject->execute([$mainId, $userId, $userId, '2026-12-11 10:30:00']);
    $deletedSubjectId = (string) $pdo->lastInsertId();
    $subjectLink = static fn (string $id) => $link(['kind' => 'action', 'at' => '2026-12-11 10:00:00', 'page' => 'Daily Call Monitoring Dashboard',
        'action' => 'Update Call Playbook Subjects', 'refno' => $id,
        'target_route' => '/api/v1/daily-call-monitoring/call-playbook/subjects/{subjectId}',
        'target_refs' => json_encode(['subjectId' => $id])]);
    $got = $subjectLink($subjectId);
    $check('playbook subject opens Q&A Training at that subject',
        $got === ['tab' => 'home', 'payload' => ['workspace' => 'training', 'subjectId' => $subjectId]], $got);
    $got = $subjectLink($deletedSubjectId);
    $check('deleted playbook subject has no link', $got === null, $got);

    $pdo->prepare("INSERT INTO tblterms (lmainid, lterms, lrefno) VALUES (?, 'SALINK TERM', 'SALINK-TERM')")->execute([$mainId]);
    $termId = (string) $pdo->lastInsertId();
    $termLink = static fn (string $action, string $id) => $link(['kind' => 'action', 'at' => '2026-12-11 10:00:00', 'page' => 'Payment Terms',
        'action' => $action, 'refno' => $id, 'target_route' => '/api/v1/payment-terms/{termId}', 'target_refs' => json_encode(['termId' => $id])]);
    $got = $termLink('Update', $termId);
    $check('payment term opens Payment Terms at that term',
        $got === ['tab' => 'maintenance-customer-payment-terms', 'payload' => ['focusId' => $termId]], $got);
    $got = $termLink('Update', '999999999');
    $check('deleted payment term has no link', $got === null, $got);
    $got = $termLink('Delete', $termId);
    $check('deleting a payment term has no link', $got === null, $got);

    // Older entries: matched by staff member and minute.
    $legacy = ['kind' => 'action', 'at' => '2026-12-11 09:07:10', 'page' => 'Daily Call Monitoring Dashboard',
        'action' => 'Add Customers Sales Report Messages', 'refno' => $contact, 'detail' => 'ID: ' . $contact];
    $both = $resolver->resolve($mainId, $userId, [$legacy, array_merge($legacy, ['at' => '2026-12-11 09:07:40'])]);
    $check('older message entry finds the message sent that minute',
        ($both[0]['link']['payload']['activityRef'] ?? '') === $firstMessage, $both[0]['link'] ?? null);
    $check('two messages in the same minute each open their own message',
        ($both[1]['link']['payload']['activityRef'] ?? '') === $secondMessage, $both[1]['link'] ?? null);

    $got = $link(['kind' => 'action', 'at' => '2026-12-11 10:00:00', 'page' => 'Daily Collection Entry', 'action' => 'Edit Collection Payment',
        'refno' => 'R2', 'detail' => 'Payment line 40709']);
    $check('older payment edit opens that payment line',
        $got === ['tab' => 'accounting-transactions-daily-collection-entry', 'payload' => ['collectionRefNo' => 'R2', 'focusId' => '40709']], $got);

    $pdo->prepare(
        "INSERT INTO tblcollection (lmain_id, luserid, ldatetime, lstatus, lrefno, lcolection_no, lamt, lcustomer, lcustomer_fname,
                                    lcustomer_lname, ltype, lbank, lchk_no, lnotes, created_at)
         VALUES (?, ?, '2026-12-11', 'Posted', 'SALINK-DCR-REF', 'DCR-SALINK', 0, '', '', '', '', '', '', '', NOW())"
    )->execute([$mainId, $userId]);
    $got = $link(['kind' => 'action', 'at' => '2026-12-11 10:00:00', 'page' => 'Daily Collection Entry', 'action' => 'Delete Collection Payment',
        'refno' => 'DCR-SALINK', 'detail' => 'Payment line 999999991 (ACME, 1,250.00)',
        'target_route' => '/api/v1/collection-items/{itemId}', 'target_refs' => json_encode(['itemId' => '999999991'])]);
    $check('deleted payment line opens its report',
        $got === ['tab' => 'accounting-transactions-daily-collection-entry', 'payload' => ['collectionRefNo' => 'SALINK-DCR-REF']], $got);

    $got = $link(['kind' => 'action', 'at' => '2026-12-11 10:00:00', 'page' => 'Daily Call Monitoring Dashboard',
        'action' => 'Update Customers Incident Reports Read', 'refno' => $contact]);
    $check('read marker opens what was read',
        $got === ['tab' => 'home', 'payload' => ['contactId' => $contact, 'detailTab' => 'incident']], $got);

    // Views and calls.
    $got = $link(['kind' => 'view', 'at' => '2026-12-11 10:00:00', 'page' => 'Daily Call Monitoring Dashboard', 'refno' => $contact,
        'target_route' => '/api/v1/daily-call-monitoring/customers/{contactId}/sales-report-conversation']);
    $check('viewing a Call Report opens that Call Report',
        $got === ['tab' => 'home', 'payload' => ['contactId' => $contact, 'detailTab' => 'sales-report']], $got);

    $got = $link(['kind' => 'call', 'at' => '2026-12-11 09:00:30', 'action' => 'outbound', 'refno' => '0917',
        'target_refs' => json_encode(['customer' => $contact])]);
    $check('a call opens the report filed for it',
        $got === ['tab' => 'home', 'payload' => ['contactId' => $contact, 'detailTab' => 'sales-report', 'activityRef' => 'report:' . $threadId]], $got);

    // Older Customer Database rows keep the company name, not the customer's ID.
    $insertCustomer = $pdo->prepare(
        'INSERT INTO tblpatient (lmain_id, lsessionid, lcompany, lencoded_by, ldatetime, ldeleted) VALUES (?, ?, ?, ?, ?, ?)'
    );
    $insertCustomer->execute([$mainId, 'SALINK-C1', 'Salink Unique Co', 5, '2026-11-01 08:00:00', 0]);
    $insertCustomer->execute([$mainId, 'SALINK-C2', 'Salink Twin Co', 5, '2026-11-01 08:00:00', 0]);
    $insertCustomer->execute([$mainId, 'SALINK-C3', 'Salink Twin Co', $userId, '2026-12-11 11:00:20', 0]);
    $insertCustomer->execute([$mainId, 'SALINK-C4', 'Salink Gone Co', $userId, '2026-12-11 11:00:20', 1]);
    $customerLink = static fn (string $action, string $name) => $link(['kind' => 'action', 'at' => '2026-12-11 11:00:00',
        'page' => 'Customer Database', 'action' => $action, 'refno' => $name]);
    $toCustomer = static fn (string $id) => ['tab' => 'sales-database-customer-database', 'payload' => ['contactId' => $id, 'detailTab' => 'profile']];
    $got = $customerLink('Update', 'Salink Unique Co');
    $check('older customer entry opens the customer by its name', $got === $toCustomer('SALINK-C1'), $got);
    $got = $customerLink('Create - Duplicate Override', 'Salink Twin Co');
    $check('shared name opens the customer this staff member created', $got === $toCustomer('SALINK-C3'), $got);
    $got = $customerLink('Update', 'Salink Twin Co');
    $check('shared name on an update has no link rather than a guess', $got === null, $got);
    $got = $customerLink('Create', 'Salink Gone Co');
    $check('deleted customer has no link', $got === null, $got);

    // Documents open by their internal ID; repeated numbers pick the one saved at that moment.
    $insertSlip = $pdo->prepare('INSERT INTO tbldelivery_receipt (lmain_id, lrefno, linvoice_no, ldatetime) VALUES (?, ?, ?, ?)');
    $insertSlip->execute([$mainId, 'SALINK-OS-OLD', 'N-SALINK1', '2021-07-29 10:00:00']);
    $insertSlip->execute([$mainId, 'SALINK-OS-NEW', 'N-SALINK1', '2026-12-11 09:30:05']);
    $slipLink = static fn (string $action, string $ref, string $at) => $resolver->resolve($mainId, $userId, [[
        'kind' => 'action', 'at' => $at, 'page' => 'Order Slip', 'action' => $action, 'refno' => $ref, 'detail' => '',
    ]])[0]['link'] ?? null;
    $toSlip = static fn (string $id) => ['tab' => 'sales-transaction-order-slip', 'payload' => ['orderSlipId' => $id]];
    $got = $slipLink('Create', 'N-SALINK1', '2026-12-11 09:30:00');
    $check('repeated order slip number opens the slip saved at that moment', $got === $toSlip('SALINK-OS-NEW'), $got);
    $got = $slipLink('Post', 'N-SALINK1', '2022-01-01 08:00:00');
    $check('repeated number on a later action opens the latest slip saved before it', $got === $toSlip('SALINK-OS-OLD'), $got);
    $got = $slipLink('Update', 'SALINK-OS-OLD', '2026-12-11 10:00:00');
    $check('entry that kept the internal ID opens that slip', $got === $toSlip('SALINK-OS-OLD'), $got);
    $got = $slipLink('Delete', 'N-SALINK1', '2026-12-11 10:00:00');
    $check('a deletion has no link, and the browser is told not to guess', $got === false, $got);
    $got = $slipLink('Create', 'N-SALINK-GONE', '2026-12-11 10:00:00');
    $check('a slip that no longer exists has no link', $got === false, $got);

    $check('deleted record has no link', $link(['kind' => 'action', 'at' => '2026-12-11 10:00:00', 'page' => 'Daily Call Monitoring Dashboard',
        'action' => 'Update Incident Reports Decision', 'refno' => 'NO-SUCH-REPORT']) === null);
    $resolved = $resolver->resolve($mainId, $userId, [$legacy])[0];
    $check('internal target fields are not sent to the browser', !array_key_exists('target_refs', $resolved) && !array_key_exists('target_route', $resolved));
    $check('read markers are named as reading', StaffActivityBuilder::describeAction('Daily Call Monitoring Dashboard',
        'Update Sales Report Conversations Read All', '') === 'Read all call reports');
} finally {
    $cleanup();
}

echo "StaffActivityLinkResolverIntegrationTest: $passed passed, $failed failed" . PHP_EOL;
exit($failed > 0 ? 1 : 0);
