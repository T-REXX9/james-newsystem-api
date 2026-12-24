<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\Exceptions\HttpException;
use Closure;

/**
 * Calls Meta's Graph API with the saved Page Access Token (plus appsecret_proof).
 */
final class MessengerGraphClient
{
    public const GRAPH_VERSION = 'v25.0';

    /** Meta error subcode for a reply sent outside the 24-hour window. */
    private const OUTSIDE_WINDOW_SUBCODE = 2018278;

    private Closure $http;

    /**
     * @param Closure(string $method, string $url, ?string $jsonBody, int $timeout): array{status:int, body:string}|null $http
     */
    public function __construct(private readonly FacebookConnectionStore $store, ?Closure $http = null)
    {
        $this->http = $http ?? self::defaultHttp();
    }

    /**
     * Plain HTTPS client for Graph API calls (no curl dependency).
     *
     * @return Closure(string $method, string $url, ?string $jsonBody, int $timeout): array{status:int, body:string}
     */
    public static function defaultHttp(): Closure
    {
        return static function (string $method, string $url, ?string $jsonBody, int $timeout): array {
            $headers = ['Accept: application/json'];
            if ($jsonBody !== null) {
                $headers[] = 'Content-Type: application/json';
            }
            $context = stream_context_create(['http' => [
                'method' => $method,
                'header' => implode("\r\n", $headers),
                'content' => $jsonBody ?? '',
                'ignore_errors' => true,
                'timeout' => $timeout,
            ]]);
            $http_response_header = [];
            $body = @file_get_contents($url, false, $context);
            $rawHeaders = function_exists('http_get_last_response_headers')
                ? (http_get_last_response_headers() ?? [])
                : $http_response_header;
            $status = 0;
            foreach ($rawHeaders as $line) {
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string) $line, $m) === 1) {
                    $status = (int) $m[1];
                }
            }
            return ['status' => $status, 'body' => $body === false ? '' : $body];
        };
    }

    public function isConfigured(): bool
    {
        $config = $this->store->load();
        return ($config['page_access_token'] ?? '') !== '' && ($config['page_id'] ?? '') !== '';
    }

    /** Sends a text reply. Returns Meta's message id. */
    public function sendText(string $psid, string $text): string
    {
        $response = $this->call('POST', 'me/messages', [
            'recipient' => ['id' => $psid],
            'messaging_type' => 'RESPONSE',
            'message' => ['text' => $text],
        ], 15);

        $messageId = (string) ($response['json']['message_id'] ?? '');
        if ($response['status'] === 200 && $messageId !== '') {
            return $messageId;
        }

        $error = is_array($response['json']['error'] ?? null) ? $response['json']['error'] : [];
        if ((int) ($error['error_subcode'] ?? 0) === self::OUTSIDE_WINDOW_SUBCODE) {
            throw new HttpException(422, 'Facebook only allows replies within 24 hours of the customer\'s last message.');
        }
        $detail = trim((string) ($error['message'] ?? ''));
        throw new HttpException(502, 'Facebook did not send the message' . ($detail !== '' ? ': ' . $detail : '.'));
    }

    /** @return array{name:?string, profile_pic:?string}|null null when Meta does not return a profile */
    public function fetchProfile(string $psid): ?array
    {
        if (preg_match('/^\d{1,40}$/', $psid) !== 1) {
            return null;
        }
        $response = $this->call('GET', $psid . '?fields=name,first_name,last_name,profile_pic', null, 4);
        if ($response['status'] !== 200 || !is_array($response['json'])) {
            return null;
        }
        // A one-name account gets the same first and last name from Meta; "name" is the one shown on Facebook.
        $name = trim((string) ($response['json']['name'] ?? ''));
        if ($name === '') {
            $name = trim((string) ($response['json']['first_name'] ?? '') . ' ' . (string) ($response['json']['last_name'] ?? ''));
        }
        $pic = (string) ($response['json']['profile_pic'] ?? '');
        return ['name' => $name !== '' ? $name : null, 'profile_pic' => $pic !== '' ? $pic : null];
    }

    public function pageId(): string
    {
        return (string) ($this->store->load()['page_id'] ?? '');
    }

    /**
     * One page of the Page's past conversations, newest first. Read-only.
     * Meta returns message details for the 20 newest messages of a conversation only.
     *
     * @return array{status:int, json:mixed}
     */
    public function fetchConversationsPage(int $limit, ?string $after): array
    {
        $params = [
            'platform' => 'messenger',
            'fields' => 'id,updated_time,participants,messages.limit(20){id,created_time,from,message,attachments}',
            'limit' => $limit,
        ];
        if ($after !== null && $after !== '') {
            $params['after'] = $after;
        }
        return $this->call('GET', $this->pageId() . '/conversations?' . http_build_query($params), null, 25);
    }

    /** @return array{status:int, json:mixed} */
    private function call(string $method, string $path, ?array $body, int $timeout): array
    {
        $config = $this->store->load();
        $token = (string) ($config['page_access_token'] ?? '');
        if ($token === '') {
            throw new HttpException(409, 'Facebook is not connected yet. Ask the Master User to save the Page Access Token on the Facebook Connection page.');
        }
        $query = ['access_token' => $token];
        $secret = (string) ($config['app_secret'] ?? '');
        if ($secret !== '') {
            $query['appsecret_proof'] = hash_hmac('sha256', $token, $secret);
        }
        $url = 'https://graph.facebook.com/' . self::GRAPH_VERSION . '/' . $path
            . (str_contains($path, '?') ? '&' : '?') . http_build_query($query);

        $result = ($this->http)($method, $url, $body === null ? null : (string) json_encode($body, JSON_UNESCAPED_UNICODE), $timeout);
        if (!is_array($result) || (int) ($result['status'] ?? 0) === 0) {
            throw new HttpException(502, 'Unable to reach Facebook. Check the internet connection and try again.');
        }
        return ['status' => (int) $result['status'], 'json' => json_decode((string) ($result['body'] ?? ''), true)];
    }
}
