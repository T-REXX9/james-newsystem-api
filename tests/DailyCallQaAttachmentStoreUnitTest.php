<?php

declare(strict_types=1);

require __DIR__ . '/../src/Support/Exceptions/HttpException.php';
require __DIR__ . '/../src/Support/DailyCallQaAttachmentStore.php';

use App\Support\DailyCallQaAttachmentStore;
use App\Support\Exceptions\HttpException;

$dir = sys_get_temp_dir() . '/qa-attachment-test-' . bin2hex(random_bytes(4));
$store = new DailyCallQaAttachmentStore($dir);
$failures = 0;
$check = static function (bool $ok, string $label) use (&$failures): void {
    echo ($ok ? 'PASS' : 'FAIL') . ": {$label}\n";
    if (!$ok) $failures++;
};
$expectError = static function (callable $fn, string $label) use ($check): void {
    try {
        $fn();
        $check(false, $label);
    } catch (HttpException) {
        $check(true, $label);
    }
};

// A PDF split across two chunks finishes with an account-scoped name and its original name.
$pdf = "%PDF-1.7\n" . str_repeat('B', 1500);
$session = $store->createSession(7, 'Price list (2026).pdf', 'application/pdf', strlen($pdf));
$first = $store->appendChunk(7, $session['upload_id'], substr($pdf, 0, 1000));
$check($first['complete'] === false, 'partial upload is not complete');
$done = $store->appendChunk(7, $session['upload_id'], substr($pdf, 1000));
$check($done['complete'] === true && $done['mime'] === 'application/pdf', 'last chunk completes the PDF');
$check(str_starts_with((string) $done['filename'], 'qa7_'), 'file name is scoped to the account');
$check($done['name'] === 'Price list (2026).pdf', 'original name is kept for display');
$check($done['url'] === '/api/v1/daily-call-monitoring/call-playbook/attachments/' . $done['filename'], 'url points at the Q&A download route');
$check(file_get_contents($store->resolveForDownload(7, (string) $done['filename'])['path']) === $pdf, 'stored bytes match');
$expectError(fn () => $store->resolveForDownload(8, (string) $done['filename']), 'another account cannot read the file');
$expectError(fn () => $store->appendChunk(8, $store->createSession(7, 'a.pdf', 'application/pdf', 9)['upload_id'], '%PDF-1.7'), 'another account cannot write to an upload');

$described = $store->describe(7, (string) $done['filename'], "../../evil\nname.pdf");
$check($described['name'] === 'evilname.pdf' && $described['bytes'] === strlen($pdf), 'describe cleans the name and reads the real size');
$expectError(fn () => $store->describe(7, 'qa7_missing.pdf', 'x'), 'describe rejects a file that was never uploaded');
$expectError(fn () => $store->describe(7, '../qa7_x.pdf', 'x'), 'describe rejects path tricks');

// Pictures and videos are accepted too.
$png = "\x89PNG\r\n\x1A\n" . str_repeat('A', 30);
$pngDone = $store->appendChunk(7, $store->createSession(7, 'shot.png', 'image/png', strlen($png))['upload_id'], $png);
$check($pngDone['mime'] === 'image/png', 'PNG accepted');
$mov = "\x00\x00\x00\x14ftypqt  " . str_repeat("\0", 20);
$movDone = $store->appendChunk(7, $store->createSession(7, 'clip.MOV', '', strlen($mov))['upload_id'], $mov);
$check($movDone['mime'] === 'video/quicktime', 'MOV accepted from extension');

$expectError(fn () => $store->createSession(7, 'notes.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 10), 'Word file is rejected');
$expectError(fn () => $store->createSession(7, 'big.mp4', 'video/mp4', DailyCallQaAttachmentStore::MAX_BYTES + 1), 'over 100 MB is rejected');

// A renamed non-PDF is rejected when it completes.
$fake = 'not really a pdf at all';
$fakeSession = $store->createSession(7, 'fake.pdf', 'application/pdf', strlen($fake));
$expectError(fn () => $store->appendChunk(7, $fakeSession['upload_id'], $fake), 'renamed non-PDF is rejected');

foreach (glob($dir . '/{,.}*', GLOB_BRACE) ?: [] as $path) { if (is_file($path)) unlink($path); }
@rmdir($dir);
echo $failures === 0 ? "All passed\n" : "{$failures} failed\n";
exit($failures === 0 ? 0 : 1);
