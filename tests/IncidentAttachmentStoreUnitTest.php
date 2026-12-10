<?php

declare(strict_types=1);

require __DIR__ . '/../src/Support/Exceptions/HttpException.php';
require __DIR__ . '/../src/Support/IncidentAttachmentStore.php';

use App\Support\Exceptions\HttpException;
use App\Support\IncidentAttachmentStore;

$dir = sys_get_temp_dir() . '/incident-attachment-test-' . bin2hex(random_bytes(4));
$store = new IncidentAttachmentStore($dir);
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

// A PNG split across two chunks finishes with a contact-scoped API path.
$png = "\x89PNG\r\n\x1A\n" . str_repeat('A', 1500);
$session = $store->createSession(1, 'C-100', 'photo.png', 'image/png', strlen($png));
$first = $store->appendChunk(1, $session['upload_id'], substr($png, 0, 1000));
$check($first['complete'] === false, 'partial upload is not complete');
$done = $store->appendChunk(1, $session['upload_id'], substr($png, 1000));
$check($done['complete'] === true && ($done['mime'] ?? '') === 'image/png', 'last chunk completes the PNG');
$check(str_starts_with((string) ($done['url'] ?? ''), '/api/v1/daily-call-monitoring/customers/C-100/incident-attachments/C-100_'), 'url is scoped to the customer');
$resolved = $store->resolveForDownload('C-100', (string) $done['filename']);
$check(file_get_contents($resolved['path']) === $png, 'stored bytes match');
$expectError(fn () => $store->resolveForDownload('C-999', (string) $done['filename']), 'another customer cannot read the file');

// MOV with an empty browser MIME type falls back to the extension.
$mov = "\x00\x00\x00\x14ftypqt  " . str_repeat("\0", 20);
$movSession = $store->createSession(1, 'C-100', 'clip.MOV', '', strlen($mov));
$movDone = $store->appendChunk(1, $movSession['upload_id'], $mov);
$check(($movDone['mime'] ?? '') === 'video/quicktime', 'MOV accepted from extension');

$expectError(fn () => $store->createSession(1, 'C-100', 'notes.pdf', 'application/pdf', 10), 'PDF is rejected');
$expectError(fn () => $store->createSession(1, 'C-100', 'big.mp4', 'video/mp4', IncidentAttachmentStore::MAX_BYTES + 1), 'over 100 MB is rejected');

// A renamed non-image is rejected when it completes.
$fake = 'not really a jpeg';
$fakeSession = $store->createSession(1, 'C-100', 'fake.jpg', 'image/jpeg', strlen($fake));
$expectError(fn () => $store->appendChunk(1, $fakeSession['upload_id'], $fake), 'content signature mismatch is rejected');

$otherSession = $store->createSession(1, 'C-100', 'a.png', 'image/png', strlen($png));
$expectError(fn () => $store->appendChunk(2, $otherSession['upload_id'], $png), 'another account cannot append');
$store->discard($otherSession['upload_id']);

array_map('unlink', array_filter(glob($dir . '/{,.}*', GLOB_BRACE) ?: [], 'is_file'));
@rmdir($dir);

if ($failures > 0) {
    exit(1);
}
echo "All incident attachment store tests passed\n";
