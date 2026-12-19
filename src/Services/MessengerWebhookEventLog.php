<?php

declare(strict_types=1);

namespace App\Services;

use RuntimeException;

/**
 * Keeps every verified Messenger webhook payload exactly as Meta sent it, one JSON
 * line per event, in a private daily file. Nothing is lost before the Messenger inbox
 * is built, and the raw payloads can be replayed into it later.
 */
final class MessengerWebhookEventLog
{
    public function __construct(private readonly string $dir)
    {
    }

    public function append(string $rawPayload): void
    {
        if (!is_dir($this->dir) && !mkdir($this->dir, 0700, true) && !is_dir($this->dir)) {
            throw new RuntimeException('Unable to create Messenger webhook event directory');
        }
        $path = $this->dir . '/' . gmdate('Y-m-d') . '.jsonl';
        $line = json_encode([
            'received_at' => gmdate('c'),
            'payload' => $rawPayload,
        ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($line === false) {
            throw new RuntimeException('Unable to encode Messenger webhook event');
        }
        $isNew = !is_file($path);
        if (file_put_contents($path, $line . "\n", FILE_APPEND | LOCK_EX) === false) {
            throw new RuntimeException('Unable to store Messenger webhook event');
        }
        if ($isNew) {
            @chmod($path, 0600);
        }
    }
}
