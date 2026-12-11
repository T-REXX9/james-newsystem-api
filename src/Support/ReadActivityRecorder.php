<?php

declare(strict_types=1);

namespace App\Support;

use App\Http\AuthorizationHeader;
use App\Security\TokenService;
use PDO;
use PDOStatement;
use Throwable;

/**
 * Staff Activity (case 193): records every signed-in read (GET) request.
 *
 * Runs on every read request, so it does at most one lookup and one insert.
 * The Router calls it inside a try/catch, so a failure here never affects
 * the response.
 */
final class ReadActivityRecorder
{
    /**
     * Background polling, chat, device and self-referencing routes. A trailing
     * `*` matches any route that starts with the text before it.
     */
    private const SKIPPED_READ_ROUTES = [
        '/api/v1/notifications*',
        '/api/v1/internal-chat/*',
        '/api/v1/call-system/*',
        '/api/v1/sms-gateway/*',
        '/api/v1/staff-activity*',
        '/api/v1/page-visits*',
        '/api/v1/auth/*',
        '/api/v1/health*',
        '/api/v1/server-maintenance/status',
        // Polled by the frontend on a timer (setInterval).
        '/api/v1/activity-logs',
        '/api/v1/daily-call-monitoring/excel',
        '/api/v1/promotions',
        '/api/v1/promotions/stats/summary',
        '/api/v1/promotions/assigned/list',
        '/api/v1/promotions/{promotionId}/postings',
    ];

    private const COLLAPSE_SECONDS = 60;

    private ?PDOStatement $recentStmt = null;
    private ?PDOStatement $insertStmt = null;

    public function __construct(
        private readonly PDO $pdo,
        private readonly TokenService $tokenService
    ) {
    }

    /**
     * @param array<string,string> $params
     * @param array<string,mixed> $query
     */
    public function record(string $method, string $routePath, array $params, array $query): void
    {
        if (strtoupper($method) !== 'GET' || self::isSkipped($routePath)) {
            return;
        }

        $actor = $this->resolveActor();
        if ($actor === null) {
            return;
        }

        $ref = '';
        foreach ($params as $value) {
            $ref = self::clean(rawurldecode((string) $value), 120);
            break;
        }
        $summary = self::summarize($query);
        $route = self::clean($routePath, 200);

        $this->recentStmt ??= $this->pdo->prepare(
            'SELECT 1 FROM tblstaff_request_log
             WHERE main_id = :main_id AND user_id = :user_id
               AND `at` >= DATE_SUB(NOW(), INTERVAL ' . self::COLLAPSE_SECONDS . ' SECOND)
               AND route = :route AND record_ref = :ref AND query_summary = :summary
             LIMIT 1'
        );
        $this->recentStmt->execute([
            'main_id' => $actor['main_id'],
            'user_id' => $actor['user_id'],
            'route' => $route,
            'ref' => $ref,
            'summary' => $summary,
        ]);
        $alreadyLogged = $this->recentStmt->fetchColumn() !== false;
        $this->recentStmt->closeCursor();
        if ($alreadyLogged) {
            return;
        }

        $this->insertStmt ??= $this->pdo->prepare(
            'INSERT INTO tblstaff_request_log (main_id, user_id, `at`, route, page, record_ref, query_summary)
             VALUES (:main_id, :user_id, NOW(), :route, :page, :ref, :summary)'
        );
        $this->insertStmt->execute([
            'main_id' => $actor['main_id'],
            'user_id' => $actor['user_id'],
            'route' => $route,
            'page' => self::clean(ActivityAuditSafetyNet::pageNameForRoute($routePath), 120),
            'ref' => $ref,
            'summary' => $summary,
        ]);
    }

    public function purgeOlderThanMonths(int $months): int
    {
        $months = max(1, $months);
        $stmt = $this->pdo->prepare('DELETE FROM tblstaff_request_log WHERE `at` < DATE_SUB(NOW(), INTERVAL ' . $months . ' MONTH)');
        $stmt->execute();

        return $stmt->rowCount();
    }

    private static function isSkipped(string $routePath): bool
    {
        foreach (self::SKIPPED_READ_ROUTES as $skipped) {
            if (str_ends_with($skipped, '*')
                ? str_starts_with($routePath, substr($skipped, 0, -1))
                : $routePath === $skipped) {
                return true;
            }
        }

        return false;
    }

    /** @return array{user_id:int, main_id:int}|null */
    private function resolveActor(): ?array
    {
        $actor = ActivityAuditSafetyNet::actor();
        if ($actor !== null) {
            return $actor;
        }

        // Routes without an auth wrapper: identify the user from a valid token.
        $token = AuthorizationHeader::bearerToken();
        if ($token === null) {
            return null;
        }
        try {
            $claims = $this->tokenService->verify($token);
        } catch (Throwable) {
            return null;
        }
        $userId = (int) ($claims['sub'] ?? 0);
        $mainId = (int) ($claims['main_userid'] ?? 0);

        return $userId > 0 && $mainId > 0 ? ['user_id' => $userId, 'main_id' => $mainId] : null;
    }

    /** @param array<string,mixed> $query */
    private static function summarize(array $query): string
    {
        $parts = [];
        foreach (['search', 'q', 'query'] as $key) {
            $value = self::clean(self::scalar($query[$key] ?? null), 150);
            if ($value !== '') {
                $parts[] = "search: '" . $value . "'";
                break;
            }
        }

        $from = self::clean(self::scalar($query['date_from'] ?? null), 20);
        $to = self::clean(self::scalar($query['date_to'] ?? null), 20);
        if ($from !== '' || $to !== '') {
            $parts[] = $from . '–' . $to;
        }

        // Values are capped above (in bytes), so this stays within the column.
        return implode(' · ', $parts);
    }

    private static function scalar(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }

    /**
     * Valid UTF-8 kept (e.g. "Peñaflor"); invalid bytes dropped. Cut to $max
     * bytes without splitting a character. No mbstring on prod.
     */
    private static function clean(string $value, int $max): string
    {
        if (preg_match('//u', $value) !== 1) {
            $value = preg_replace('/[\x80-\xFF]+/', '', $value) ?? '';
        }
        $value = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value) ?? '';
        $value = substr(trim($value), 0, $max);
        // A cut inside a multibyte character leaves 1-3 dangling bytes.
        for ($i = 0; $i < 3 && $value !== '' && preg_match('//u', $value) !== 1; $i++) {
            $value = substr($value, 0, -1);
        }

        return trim($value);
    }
}
