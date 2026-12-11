<?php

declare(strict_types=1);

require __DIR__ . '/../src/Support/ActivityAuditSafetyNet.php';

use App\Support\ActivityAuditSafetyNet;

$cases = [
    'special price edit' => [
        ActivityAuditSafetyNet::describe('PATCH', '/api/v1/special-prices/{refno}', ['refno' => 'SP-1'], ['name' => 'Fleet deal']),
        ['page' => 'Special Prices', 'action' => 'Update', 'refno' => 'SP-1', 'reason' => 'Fleet deal - ID: SP-1'],
    ],
    'sales order approval uses the action param' => [
        ActivityAuditSafetyNet::describe('POST', '/api/v1/sales-orders/{salesRefno}/actions/{action}', ['salesRefno' => 'R1', 'action' => 'approve']),
        ['page' => 'Sales Order', 'action' => 'Approve', 'refno' => 'R1', 'reason' => 'ID: R1'],
    ],
    'sales order unpost' => [
        ActivityAuditSafetyNet::describe('POST', '/api/v1/sales-orders/{salesRefno}/actions/unpost', ['salesRefno' => 'R1']),
        ['page' => 'Sales Order', 'action' => 'Unpost', 'refno' => 'R1', 'reason' => 'ID: R1'],
    ],
    'line item delete' => [
        ActivityAuditSafetyNet::describe('DELETE', '/api/v1/invoice-items/{itemId}', ['itemId' => '55']),
        ['page' => 'Invoice', 'action' => 'Delete Item', 'refno' => '55', 'reason' => 'ID: 55'],
    ],
    'adding items to a document' => [
        ActivityAuditSafetyNet::describe('POST', '/api/v1/purchase-orders/{purchaseRefno}/items', ['purchaseRefno' => 'P9']),
        ['page' => 'Purchase Order', 'action' => 'Add Items', 'refno' => 'P9', 'reason' => 'ID: P9'],
    ],
    'removing a linked record' => [
        ActivityAuditSafetyNet::describe('DELETE', '/api/v1/special-prices/{refno}/customers/{patientRefno}', ['refno' => 'SP-1', 'patientRefno' => 'C-7']),
        ['page' => 'Special Prices', 'action' => 'Remove Customers', 'refno' => 'SP-1', 'reason' => 'ID: SP-1'],
    ],
    'verb routes keep their verb' => [
        ActivityAuditSafetyNet::describe('POST', '/api/v1/profiles/{id}/deactivate', ['id' => '12']),
        ['page' => 'User Profile', 'action' => 'Deactivate', 'refno' => '12', 'reason' => 'ID: 12'],
    ],
    'convert keeps the target document' => [
        ActivityAuditSafetyNet::describe('POST', '/api/v1/sales-orders/{salesRefno}/convert/{documentType}', ['salesRefno' => 'R1', 'documentType' => 'invoice']),
        ['page' => 'Sales Order', 'action' => 'Convert to Invoice', 'refno' => 'R1', 'reason' => 'ID: R1'],
    ],
    'create without id' => [
        ActivityAuditSafetyNet::describe('POST', '/api/v1/categories', [], ['name' => 'Brakes']),
        ['page' => 'Category', 'action' => 'Create', 'refno' => '', 'reason' => 'Brakes'],
    ],
    'own settings route drops "me"' => [
        ActivityAuditSafetyNet::describe('PATCH', '/api/v1/staff/me/sales-quota', []),
        ['page' => 'Staff Records', 'action' => 'Update Sales Quota', 'refno' => '', 'reason' => ''],
    ],
    'password values are never copied into the log' => [
        ActivityAuditSafetyNet::describe('POST', '/api/v1/staff/{staffId}/password', ['staffId' => '4'], ['password' => 'secret123']),
        ['page' => 'Staff Records', 'action' => 'Change Password', 'refno' => '4', 'reason' => 'ID: 4'],
    ],
    'creates take the new record ID from the response' => [
        ActivityAuditSafetyNet::describe('POST', '/api/v1/remark-templates', [], ['name' => 'Rush'], ['id' => 21, 'name' => 'Rush']),
        ['page' => 'Remark Templates', 'action' => 'Create', 'refno' => '21', 'reason' => 'Rush - ID: 21'],
    ],
    'unknown modules still get a readable page' => [
        ActivityAuditSafetyNet::describe('POST', '/api/v1/brand-new-things', []),
        ['page' => 'Brand New Things', 'action' => 'Create', 'refno' => '', 'reason' => ''],
    ],
];

$failed = 0;
foreach ($cases as $label => [$actual, $expected]) {
    if ($actual !== $expected) {
        $failed++;
        fwrite(STDERR, "FAIL: {$label}\n  expected " . json_encode($expected) . "\n  actual   " . json_encode($actual) . "\n");
    }
}

$router = (string) file_get_contents(__DIR__ . '/../src/Http/Router.php');
$bootstrap = (string) file_get_contents(__DIR__ . '/../src/bootstrap.php');
$messageRefs = ActivityAuditSafetyNet::targetRefs(
    ['contactId' => 'C-77'],
    ['main_id' => 1, 'body' => 'secret text', 'contact_id' => 'C-77'],
    ['data' => ['id' => 'msg-9', 'body' => 'secret text']]
);
$incidentRefs = ActivityAuditSafetyNet::targetRefs([], ['contact_id' => 'C-1', 'description' => 'x'], ['id' => 'IR-5']);
$routerSource = (string) file_get_contents(__DIR__ . '/../src/Support/ActivityAuditSafetyNet.php');
$contracts = [
    'target refs keep route params and the created ID' => ($messageRefs['contactId'] ?? '') === 'C-77' && ($messageRefs['created'] ?? '') === 'msg-9',
    'target refs keep ID fields from the body' => ($incidentRefs['contact_id'] ?? '') === 'C-1' && ($incidentRefs['created'] ?? '') === 'IR-5',
    'target refs never keep content' => !in_array('secret text', $messageRefs, true) && !isset($incidentRefs['description']),
    'targets are recorded even when the endpoint logged itself' => strpos($routerSource, 'recordTargets($snapshot') !== false
        && strpos($routerSource, 'if (!$this->requestAlreadyLogged(') !== false,

    'router runs the safety net after a successful handler' => preg_match('/\$result = \(\$route\[\'handler\'\]\).*?\$auditNet\?->complete\(/s', $router) === 1,
    'router clears the previous actor per request' => str_contains($router, 'ActivityAuditSafetyNet::resetActor();'),
    'bootstrap installs the safety net' => str_contains($bootstrap, 'setAuditSafetyNet(new App\\Support\\ActivityAuditSafetyNet('),
    'both bearer wrappers record the actor' => substr_count($bootstrap, 'ActivityAuditSafetyNet::setActor(') >= 2,
];
foreach ($contracts as $label => $passed) {
    if (!$passed) {
        $failed++;
        fwrite(STDERR, "FAIL: {$label}\n");
    }
}

$total = count($cases) + count($contracts);
if ($failed > 0) {
    fwrite(STDERR, "Activity audit safety net: {$failed}/{$total} failed\n");
    exit(1);
}
echo "Activity audit safety net: {$total}/{$total} passed\n";
