<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\FacebookConnectionStore;
use App\Services\MessengerWebhookEventLog;
use Closure;
use Throwable;

/**
 * Public callback URL for the Facebook Messenger webhook.
 *
 * GET  — Meta's verification: hub.mode=subscribe + hub.verify_token must match the saved
 *        Webhook Verify Token; the reply body is exactly hub.challenge.
 * POST — Event notifications: X-Hub-Signature-256 must be the HMAC-SHA256 of the raw body
 *        with the saved App Secret. Verified events are kept and answered with 200 quickly
 *        (Meta requires 200 within 5 seconds, and unsubscribes the Page after 1 hour of failures).
 */
final class MessengerWebhookController
{
    private Closure $rawBody;
    private Closure $signature;
    private Closure $send;
    private ?Closure $ingest;

    public function __construct(
        private readonly FacebookConnectionStore $store,
        private readonly MessengerWebhookEventLog $eventLog,
        ?Closure $rawBody = null,
        ?Closure $signature = null,
        ?Closure $send = null,
        ?Closure $ingest = null
    ) {
        $this->ingest = $ingest;
        $this->rawBody = $rawBody ?? static fn (): string => (string) file_get_contents('php://input');
        $this->signature = $signature ?? static fn (): ?string => isset($_SERVER['HTTP_X_HUB_SIGNATURE_256'])
            ? (string) $_SERVER['HTTP_X_HUB_SIGNATURE_256']
            : null;
        $this->send = $send ?? static function (string $body, int $status): void {
            http_response_code($status);
            header('Content-Type: text/plain; charset=utf-8');
            header('Cache-Control: no-store');
            header('X-Content-Type-Options: nosniff');
            echo $body;
            \App\Http\Response::flush();
        };
    }

    public function verify(array $params = [], array $query = [], array $body = []): ?array
    {
        $mode = (string) ($query['hub_mode'] ?? $query['hub.mode'] ?? '');
        $token = (string) ($query['hub_verify_token'] ?? $query['hub.verify_token'] ?? '');
        $challenge = (string) ($query['hub_challenge'] ?? $query['hub.challenge'] ?? '');
        $saved = (string) ($this->store->load()['verify_token'] ?? '');

        if ($mode !== 'subscribe' || $saved === '' || !hash_equals($saved, $token)) {
            ($this->send)('Forbidden', 403);
            return null;
        }
        if (preg_match('/^[A-Za-z0-9_-]{1,256}$/', $challenge) !== 1) {
            ($this->send)('Bad Request', 400);
            return null;
        }

        ($this->send)($challenge, 200);
        return null;
    }

    public function receive(array $params = [], array $query = [], array $body = []): ?array
    {
        $raw = ($this->rawBody)();
        $header = trim((string) (($this->signature)() ?? ''));
        $secret = (string) ($this->store->load()['app_secret'] ?? '');

        if ($secret === '' || !str_starts_with(strtolower($header), 'sha256=')) {
            ($this->send)('Forbidden', 403);
            return null;
        }
        $expected = hash_hmac('sha256', $raw, $secret);
        if (!hash_equals($expected, strtolower(substr($header, 7)))) {
            ($this->send)('Forbidden', 403);
            return null;
        }

        try {
            $this->eventLog->append($raw);
        } catch (Throwable $error) {
            // Answer 500 so Meta retries instead of the event being lost.
            error_log('[Messenger webhook] ' . $error->getMessage());
            ($this->send)('Error', 500);
            return null;
        }

        if ($this->ingest !== null) {
            try {
                $payload = json_decode($raw, true);
                if (is_array($payload)) {
                    ($this->ingest)($payload);
                }
            } catch (Throwable $error) {
                // The raw event is already kept, so it can be imported again later.
                error_log('[Messenger webhook] inbox import failed: ' . $error->getMessage());
            }
        }

        ($this->send)('EVENT_RECEIVED', 200);
        return null;
    }
}
