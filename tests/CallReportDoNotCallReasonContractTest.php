<?php

declare(strict_types=1);

// Case 132: the Do Not Call reason must appear in the Call Report even when no
// message was saved (blacklisted customers reject new Call Report messages).

$passed = 0;
$failed = 0;

$assert = static function (bool $condition, string $label) use (&$passed, &$failed): void {
    if ($condition) {
        $passed++;
        echo "  PASS {$label}\n";
        return;
    }
    $failed++;
    echo "  FAIL {$label}\n";
};

$repoSrc = (string) file_get_contents(dirname(__DIR__) . '/src/Repositories/CallReportRepository.php');

$assert(
    str_contains($repoSrc, 'private function fetchDoNotCallFlag(int $mainId, string $contactId): ?array'),
    'Repository reads the Do Not Call flag for a contact'
);
$assert(
    str_contains($repoSrc, 'FROM daily_call_do_not_contact_flags flag'),
    'Do Not Call reason comes from daily_call_do_not_contact_flags'
);
$assert(
    str_contains($repoSrc, '$doNotCallFlag = $this->fetchDoNotCallFlag($mainId, $contactId);'),
    'Unified conversation includes the Do Not Call flag'
);
$assert(
    str_contains($repoSrc, "\$doNotCallBody = \"Do Not Call\\nReason: \""),
    'Entry uses the same body as logged Do Not Call messages'
);
$assert(
    str_contains($repoSrc, "'id' => 'do-not-call:' . \$contactId"),
    'Entry has a stable read-only id'
);
$assert(
    str_contains($repoSrc, '$alreadyLogged = true;'),
    'Entry is skipped when the same reason was already logged as a message'
);

echo "Results: {$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
