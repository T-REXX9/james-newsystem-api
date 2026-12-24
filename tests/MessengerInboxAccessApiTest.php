<?php

declare(strict_types=1);

// Messenger Inbox opens only for accounts that management granted the page to.
// Rows are created inside a transaction that is always rolled back.
require __DIR__ . '/../src/bootstrap.php';

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException("FAIL: {$message}");
    }
    echo "  PASS {$message}\n";
};

$bootstrap = (string) file_get_contents(__DIR__ . '/../src/bootstrap.php');
$assert(substr_count($bootstrap, '$requireMessengerAuth([$messengerInboxController') === 4, 'all four inbox routes check the page grant');

$assert(substr_count($bootstrap, '$requireFacebookProfileAuth([$messengerInboxController') === 3, 'all three Facebook profile routes check the inbox grant and the customer right');
$assert(preg_match_all('#/api/v1/messenger/import[^\n]*\$requireMasterUser\(#', $bootstrap) === 2, 'both import routes are Master User only');

$config = app_config();
$db = new App\Database($config);
$pdo = $db->pdo();
$repo = new App\Repositories\AuthRepository($db);
$id = (int) $pdo->query("SELECT lid FROM tblaccount WHERE ltype <> '1' AND lstatus = 1 ORDER BY lid LIMIT 1")->fetchColumn();
$granted = static fn (): bool => $repo->hasPageGrant($id, 'communication-messenger-inbox', 'communication');

$pdo->beginTransaction();
try {
    $set = $pdo->prepare('UPDATE tblaccount SET laccess_rights = ? WHERE lid = ?');
    foreach ([
        ['["home"]', false, 'staff without the page is refused'],
        ['[]', false, 'staff with no pages is refused'],
        ['["home","communication-messenger-inbox"]', true, 'staff granted the page is allowed'],
        ['["communication"]', true, 'staff granted the whole module is allowed'],
        ['["*"]', true, 'staff granted every page is allowed'],
    ] as [$rights, $expected, $label]) {
        $set->execute([$rights, $id]);
        $assert($granted() === $expected, $label);
    }
    $assert(!$repo->hasPageGrant(0, 'communication-messenger-inbox', 'communication'), 'unknown account is refused');
} finally {
    $pdo->rollBack();
}
