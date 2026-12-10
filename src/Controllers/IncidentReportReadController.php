<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Repositories\DailyCallMonitoringRepository;
use App\Support\CustomerMergeRedirectResolver;
use App\Support\Exceptions\HttpException;
use App\Support\IncidentReportReadStateStore;

/**
 * Case 192: "Unread Incident Reports" on the Daily Call master list. Every
 * read state is per signed-in user and limited to the customers they may see.
 */
final class IncidentReportReadController
{
    public function __construct(
        private readonly IncidentReportReadStateStore $store,
        private readonly DailyCallMonitoringRepository $dailyCallRepo,
        private readonly ?CustomerMergeRedirectResolver $redirects = null
    ) {
    }

    /** GET /daily-call-monitoring/incident-report-unread-summary (pending reports per customer) */
    public function summary(array $params = [], array $query = [], array $body = []): array
    {
        [$mainId, $viewerUserId] = $this->scope($query, $body);
        // Case 190/192 follow-up: the list is "Pending Incident Reports" now. A
        // report leaves it only when it is approved or rejected, not when read.
        $byContact = $this->viewableOnly($mainId, $viewerUserId, $this->store->pendingByContact($mainId));

        $totals = ['today' => 0, 'week' => 0, 'month' => 0, 'all' => 0];
        foreach ($byContact as $counts) {
            $totals['today'] += $counts['today'];
            $totals['week'] += $counts['week'];
            $totals['month'] += $counts['month'];
            $totals['all'] += $counts['total'];
        }

        return [
            'contacts' => $byContact,
            'totals' => $totals,
        ];
    }

    /** PATCH /daily-call-monitoring/customers/{contactId}/incident-reports/read */
    public function markContactRead(array $params = [], array $query = [], array $body = []): array
    {
        [$mainId, $viewerUserId] = $this->scope($query, $body);
        $contactId = trim((string) ($params['contactId'] ?? ''));
        if ($contactId === '') {
            throw new HttpException(422, 'contactId is required');
        }
        $contactId = $this->redirects?->resolve($mainId, $contactId)['session_id'] ?? $contactId;
        $this->dailyCallRepo->assertCustomerViewAccess($mainId, $contactId, $viewerUserId);

        return ['marked' => $this->store->markContactsRead($mainId, [$contactId], $viewerUserId)];
    }

    /** PATCH /daily-call-monitoring/incident-reports/read-all (optionally one period) */
    public function markAllRead(array $params = [], array $query = [], array $body = []): array
    {
        [$mainId, $viewerUserId] = $this->scope($query, $body);
        $period = IncidentReportReadStateStore::normalizePeriod((string) ($body['period'] ?? $query['period'] ?? 'all'));
        $contactIds = array_map('strval', array_keys($this->viewableUnread($mainId, $viewerUserId)));

        return ['marked' => $this->store->markContactsRead($mainId, $contactIds, $viewerUserId, $period)];
    }

    /**
     * @return array<string, array{total: int, today: int, week: int, month: int, latest_at: string}>
     */
    private function viewableUnread(int $mainId, int $viewerUserId): array
    {
        return $this->viewableOnly($mainId, $viewerUserId, $this->store->unreadByContact($mainId, $viewerUserId));
    }

    /**
     * @param array<string, array{total: int, today: int, week: int, month: int, latest_at: string}> $unread
     * @return array<string, array{total: int, today: int, week: int, month: int, latest_at: string}>
     */
    private function viewableOnly(int $mainId, int $viewerUserId, array $unread): array
    {
        if ($unread === []) {
            return [];
        }
        $viewable = array_flip($this->dailyCallRepo->filterViewableContactIds(
            $mainId,
            array_map('strval', array_keys($unread)),
            $viewerUserId
        ));

        $result = [];
        foreach ($unread as $contactId => $counts) {
            if (isset($viewable[(string) $contactId])) {
                $result[(string) $contactId] = $counts;
            }
        }
        return $result;
    }

    /** @return array{0: int, 1: int} */
    private function scope(array $query, array $body): array
    {
        $claims = (array) ($body['__auth_claims'] ?? []);
        $viewerUserId = (int) ($claims['sub'] ?? 0);
        $mainId = (int) ($query['main_id'] ?? $body['main_id'] ?? $claims['main_userid'] ?? 0);
        if ($viewerUserId <= 0 || $mainId <= 0) {
            throw new HttpException(422, 'main_id and authenticated account are required');
        }
        if ((int) ($claims['main_userid'] ?? $mainId) !== $mainId) {
            throw new HttpException(403, 'Invalid account scope');
        }
        return [$mainId, $viewerUserId];
    }
}
