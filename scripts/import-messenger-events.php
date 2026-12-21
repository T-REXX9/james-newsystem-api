<?php

declare(strict_types=1);

/**
 * Re-imports kept Messenger webhook events (storage/messenger-webhook-events/*.jsonl)
 * into the Messenger Inbox. Safe to run again: messages already stored are skipped.
 *
 * Usage: php scripts/import-messenger-events.php
 */

$root = dirname(__DIR__);
require $root . '/src/bootstrap.php';

$ingestor = new App\Services\MessengerEventIngestor(new App\Repositories\MessengerInboxRepository(new App\Database(app_config())));

$files = glob($root . '/storage/messenger-webhook-events/*.jsonl') ?: [];
sort($files);
$stored = 0;
$events = 0;
foreach ($files as $file) {
    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $entry = json_decode($line, true);
        $payload = is_array($entry) ? json_decode((string) ($entry['payload'] ?? ''), true) : null;
        if (!is_array($payload)) {
            continue;
        }
        $events++;
        $stored += $ingestor->ingest($payload);
    }
}
echo "Read {$events} events from " . count($files) . " file(s); stored {$stored} new message(s).\n";
