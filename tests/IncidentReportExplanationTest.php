<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/bootstrap.php';

use App\Config;
use App\Controllers\DailyCallMonitoringController;
use App\Database;
use App\Repositories\CallReportRepository;
use App\Repositories\DailyCallMonitoringRepository;
use App\Support\Exceptions\HttpException;
use App\Support\IncidentReportExplanationStore;

// Case 189 owner follow-up (2026-12-14): incident report subject and the
// "Explain the incident" log (several explanations on one incident report #).

$passed = 0;
$failed = 0;
$errors = [];

function explanation_assert(bool $condition, string $message): void
{
    global $passed, $failed, $errors;
    if ($condition) {
        $passed++;
        echo "  PASS {$message}\n";
        return;
    }
    $failed++;
    $errors[] = $message;
    echo "  FAIL {$message}\n";
}

$vars = file_exists(__DIR__ . '/../.env') ? (parse_ini_file(__DIR__ . '/../.env') ?: []) : [];
$config = new Config(
    'test',
    true,
    '*',
    'secret',
    3600,
    (string) ($vars['DB_HOST'] ?? getenv('DB_HOST') ?: '127.0.0.1'),
    (int) ($vars['DB_PORT'] ?? getenv('DB_PORT') ?: 3306),
    (string) ($vars['DB_NAME'] ?? getenv('DB_NAME') ?: 'topnotch_migrate'),
    (string) ($vars['DB_USER'] ?? getenv('DB_USER') ?: 'root'),
    (string) ($vars['DB_PASS'] ?? getenv('DB_PASS') ?: '')
);
$db = new Database($config);
$pdo = $db->pdo();
$repo = new DailyCallMonitoringRepository($db);
$controller = new DailyCallMonitoringController(
    $repo,
    new CallReportRepository($db),
    new App\Repositories\CustomerDatabaseRepository($db),
    new App\Repositories\CustomerRepository($db)
);
$mainId = 998878;
$prefix = 'UT-incident-explain-';
$contactId = $prefix . 'client';

$cleanup = static function () use ($pdo, $mainId, $prefix): void {
    $pdo->prepare('DELETE FROM incident_report_explanations WHERE main_id = :main_id AND incident_report_id LIKE :prefix')
        ->execute(['main_id' => $mainId, 'prefix' => $prefix . '%']);
    $pdo->prepare('DELETE FROM incident_reports WHERE main_id = :main_id AND id LIKE :prefix')
        ->execute(['main_id' => $mainId, 'prefix' => $prefix . '%']);
};

$insertReport = static function (string $id, string $status, ?string $subject) use ($pdo, $mainId, $contactId): void {
    $pdo->prepare(
        'INSERT INTO incident_reports (
            id, main_id, contact_id, report_date, report_time, incident_date, incident_time, issue_type, subject,
            description, reported_by, done_by, approval_status
        ) VALUES (
            :id, :main_id, :contact_id, CURDATE(), CURTIME(), CURDATE(), CURTIME(), "product_quality", :subject,
            "First explanation.", "Unit Test", "Unit Test", :status
        )'
    )->execute(['id' => $id, 'main_id' => $mainId, 'contact_id' => $contactId, 'subject' => $subject, 'status' => $status]);
};

$writeBody = static fn (array $extra): array => $extra + [
    '__auth_claims' => ['sub' => 501, 'main_userid' => $mainId, 'user_type' => '2'],
    'main_id' => $mainId,
];

try {
    $cleanup();

    explanation_assert(IncidentReportExplanationStore::normalizeSubject(' Factory_Defect ') === 'factory_defect', 'subject keys are normalized');
    try {
        IncidentReportExplanationStore::normalizeSubject('broken');
        explanation_assert(false, 'unknown subject is rejected');
    } catch (InvalidArgumentException $error) {
        explanation_assert(str_contains($error->getMessage(), 'subject'), 'unknown subject is rejected');
    }

    try {
        $controller->createIncidentReport([], [], $writeBody([
            'id' => $prefix . 'no-subject', 'contact_id' => $contactId, 'report_date' => date('Y-m-d'),
            'report_time' => '10:00', 'incident_date' => date('Y-m-d'), 'incident_time' => '10:00',
            'issue_type' => 'other', 'description' => 'Missing subject.', 'reported_by' => 'UT', 'done_by' => 'UT',
            'order' => ['type' => 'invoice', 'refno' => 'x'],
        ]));
        explanation_assert(false, 'creating an incident report needs a subject');
    } catch (HttpException $error) {
        explanation_assert($error->statusCode() === 422 && str_contains($error->getMessage(), 'subject'), 'creating an incident report needs a subject');
    }

    $pendingId = $prefix . 'pending';
    $insertReport($pendingId, 'pending', 'others');
    $first = $controller->addIncidentReportExplanation(['reportId' => $pendingId], [], $writeBody([
        'explanation' => 'Customer sent a new video of the leak.',
        'attachments' => ['/x/incident-attachments/a.mp4', '/x/incident-attachments/a.mp4', ''],
    ]));
    $report = $controller->addIncidentReportExplanation(['reportId' => $pendingId], [], $writeBody([
        'explanation' => 'Checked on the bench: nozzle body cracked.',
    ]));
    $explanations = $report['explanations'] ?? [];
    explanation_assert(count($explanations) === 2, 'explanations are added to the same incident report');
    explanation_assert(($explanations[0]['explanation'] ?? '') === 'Customer sent a new video of the leak.', 'explanations keep their order');
    explanation_assert(($explanations[0]['attachments'] ?? []) === ['/x/incident-attachments/a.mp4'], 'evidence files are kept once and blanks dropped');
    explanation_assert(($report['description'] ?? '') === 'First explanation.', 'the first explanation (description) is unchanged');
    explanation_assert(($first['explanations'][0]['created_at'] ?? '') !== '', 'each explanation records its date/time');

    try {
        $controller->addIncidentReportExplanation(['reportId' => $pendingId], [], $writeBody(['explanation' => '   ']));
        explanation_assert(false, 'a blank explanation is rejected');
    } catch (HttpException $error) {
        explanation_assert($error->statusCode() === 422, 'a blank explanation is rejected');
    }
    try {
        $controller->addIncidentReportExplanation(['reportId' => $prefix . 'missing'], [], $writeBody(['explanation' => 'Hello']));
        explanation_assert(false, 'explaining a missing incident report returns 404');
    } catch (HttpException $error) {
        explanation_assert($error->statusCode() === 404, 'explaining a missing incident report returns 404');
    }

    $updated = $controller->setIncidentReportSubject(['reportId' => $pendingId], [], $writeBody(['subject' => 'factory_defect']));
    explanation_assert(($updated['subject'] ?? '') === 'factory_defect', 'a pending report subject can change');

    $approvedId = $prefix . 'approved';
    $insertReport($approvedId, 'approved', 'wrong_item');
    try {
        $controller->setIncidentReportSubject(['reportId' => $approvedId], [], $writeBody(['subject' => 'factory_defect']));
        explanation_assert(false, 'a reviewed report keeps its subject');
    } catch (HttpException $error) {
        explanation_assert($error->statusCode() === 409, 'a reviewed report keeps its subject');
    }
    $late = $controller->addIncidentReportExplanation(['reportId' => $approvedId], [], $writeBody(['explanation' => 'Late evidence after approval.']));
    explanation_assert(count($late['explanations'] ?? []) === 1, 'explanations can still be added after review');

    $oldId = $prefix . 'old';
    $insertReport($oldId, 'approved', null);
    $old = $controller->setIncidentReportSubject(['reportId' => $oldId], [], $writeBody(['subject' => 'factory_defect']));
    explanation_assert(($old['subject'] ?? '') === 'factory_defect', 'an older report with no subject can get one after review');

    // Owner rule (2026-12-15): staff change their own explanation within 24 hours; Master User any time.
    $editTarget = $explanations[1];
    $edited = $controller->updateIncidentReportExplanation(
        ['reportId' => $pendingId, 'explanationId' => $editTarget['id']], [],
        $writeBody(['explanation' => 'Bench check: nozzle body cracked near the seat.'])
    );
    explanation_assert(($edited['explanations'][1]['explanation'] ?? '') === 'Bench check: nozzle body cracked near the seat.', 'staff can edit their own explanation within 24 hours');
    explanation_assert(($edited['explanations'][1]['within_edit_window'] ?? null) === true, 'a fresh explanation is inside the edit window');
    explanation_assert(($edited['explanations'][1]['created_by_user_id'] ?? null) === 501, 'the author of each explanation is returned');

    $otherStaff = static fn (array $extra): array => $writeBody($extra + [
        '__auth_claims' => ['sub' => 502, 'main_userid' => $mainId, 'user_type' => '2'],
    ]);
    try {
        $controller->updateIncidentReportExplanation(['reportId' => $pendingId, 'explanationId' => $editTarget['id']], [], $otherStaff(['explanation' => 'Not mine.']));
        explanation_assert(false, 'staff cannot edit another staff member\'s explanation');
    } catch (HttpException $error) {
        explanation_assert($error->statusCode() === 403, 'staff cannot edit another staff member\'s explanation');
    }

    $pdo->prepare('UPDATE incident_report_explanations SET created_at = NOW() - INTERVAL 25 HOUR WHERE main_id = :main_id AND id = :id')
        ->execute(['main_id' => $mainId, 'id' => $editTarget['id']]);
    try {
        $controller->updateIncidentReportExplanation(['reportId' => $pendingId, 'explanationId' => $editTarget['id']], [], $writeBody(['explanation' => 'Too late.']));
        explanation_assert(false, 'staff cannot edit their explanation after 24 hours');
    } catch (HttpException $error) {
        explanation_assert($error->statusCode() === 403 && str_contains($error->getMessage(), '24 hours'), 'staff cannot edit their explanation after 24 hours');
    }

    $master = static fn (array $extra): array => $writeBody($extra + [
        '__auth_claims' => ['sub' => 1, 'main_userid' => $mainId, 'user_type' => '1'],
    ]);
    $byMaster = $controller->updateIncidentReportExplanation(['reportId' => $pendingId, 'explanationId' => $editTarget['id']], [], $master(['explanation' => 'Master corrected this entry.']));
    explanation_assert(($byMaster['explanations'][1]['explanation'] ?? '') === 'Master corrected this entry.', 'Master User can edit any explanation after 24 hours');
    explanation_assert(($byMaster['explanations'][1]['within_edit_window'] ?? null) === false, 'an old explanation is outside the staff edit window');

    try {
        $controller->updateIncidentReportExplanation(['reportId' => $pendingId, 'explanationId' => 999999999], [], $master(['explanation' => 'Missing.']));
        explanation_assert(false, 'editing a missing explanation is a 404');
    } catch (HttpException $error) {
        explanation_assert($error->statusCode() === 404, 'editing a missing explanation is a 404');
    }

    echo "\nIncident report explanation tests: {$passed} passed, {$failed} failed.\n";
} catch (Throwable $error) {
    $failed++;
    $errors[] = $error->getMessage();
    echo "  FAIL unexpected error: {$error->getMessage()}\n";
} finally {
    $cleanup();
}

if ($failed > 0) {
    echo "\nFailures:\n";
    foreach ($errors as $error) {
        echo " - {$error}\n";
    }
    exit(1);
}

exit(0);
