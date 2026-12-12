<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Repositories\IncidentItemsReportRepository;
use App\Support\Exceptions\HttpException;

final class IncidentItemsReportController
{
    public function __construct(private readonly IncidentItemsReportRepository $repo)
    {
    }

    public function report(array $params = [], array $query = [], array $body = []): array
    {
        $claims = is_array($body['__auth_claims'] ?? null) ? $body['__auth_claims'] : [];
        $claimMainId = (int) ($claims['main_userid'] ?? 0);
        $requestedMainId = (int) ($query['main_id'] ?? 0);
        $mainId = $requestedMainId > 0 ? $requestedMainId : $claimMainId;
        if ($mainId <= 0) {
            throw new HttpException(422, 'main_id is required');
        }
        if ($claimMainId > 0 && $mainId !== $claimMainId) {
            throw new HttpException(403, 'main_id does not belong to the authenticated account');
        }

        $matchSource = strtolower(trim((string) ($query['match_source'] ?? 'all')));
        if (!in_array($matchSource, ['all', 'manual', 'related_transaction', 'description_match', 'imported'], true)) {
            throw new HttpException(422, 'match_source must be one of: all, manual, related_transaction, description_match, imported');
        }

        $filters = [
            'search' => trim((string) ($query['search'] ?? '')),
            'supplier' => trim((string) ($query['supplier'] ?? '')),
            'match_source' => $matchSource,
            'date_from' => trim((string) ($query['date_from'] ?? '')),
            'date_to' => trim((string) ($query['date_to'] ?? '')),
            'min_count' => max(1, (int) ($query['min_count'] ?? 1)),
        ];

        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = max(1, min(300, (int) ($query['per_page'] ?? 100)));

        return $this->repo->report($mainId, $filters, $page, $perPage);
    }

    public function listItemIncidents(array $params = [], array $query = [], array $body = []): array
    {
        $mainId = $this->resolveMainId($query, $body);
        $matchSource = strtolower(trim((string) ($query['match_source'] ?? 'all')));
        if (!in_array($matchSource, ['all', 'manual', 'related_transaction', 'description_match', 'imported'], true)) {
            throw new HttpException(422, 'match_source must be one of: all, manual, related_transaction, description_match, imported');
        }

        $filters = [
            'search' => trim((string) ($query['search'] ?? '')),
            'supplier' => trim((string) ($query['supplier'] ?? '')),
            'match_source' => $matchSource,
            'date_from' => trim((string) ($query['date_from'] ?? '')),
            'date_to' => trim((string) ($query['date_to'] ?? '')),
            'supplier_id' => trim((string) ($query['supplier_id'] ?? '')),
            'supplier_name' => trim((string) ($query['supplier_name'] ?? '')),
            'product_id' => trim((string) ($query['product_id'] ?? '')),
            'item_code' => trim((string) ($query['item_code'] ?? '')),
            'part_no' => trim((string) ($query['part_no'] ?? '')),
            'description' => trim((string) ($query['description'] ?? '')),
        ];

        return $this->repo->listItemIncidents($mainId, $filters);
    }

    /** Case 189: every customer's Incident Reports for the Warehouse monitoring page. */
    public function listIncidentReports(array $params = [], array $query = [], array $body = []): array
    {
        $mainId = $this->resolveMainId($query, $body);
        $status = strtolower(trim((string) ($query['status'] ?? 'all')));
        if (!in_array($status, ['all', 'pending', 'approved', 'rejected'], true)) {
            throw new HttpException(422, 'status must be one of: all, pending, approved, rejected');
        }

        $filters = [
            'status' => $status,
            'search' => trim((string) ($query['search'] ?? '')),
            'date_from' => trim((string) ($query['date_from'] ?? '')),
            'date_to' => trim((string) ($query['date_to'] ?? '')),
        ];
        foreach (['date_from', 'date_to'] as $key) {
            if ($filters[$key] !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $filters[$key]) !== 1) {
                throw new HttpException(422, $key . ' must be YYYY-MM-DD');
            }
        }

        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = max(1, min(200, (int) ($query['per_page'] ?? 50)));

        return $this->repo->listIncidentReports($mainId, $filters, $page, $perPage);
    }

    public function showIncident(array $params = [], array $query = [], array $body = []): array
    {
        $mainId = $this->resolveMainId($query, $body);
        $reportId = trim((string) ($params['reportId'] ?? ''));
        if ($reportId === '') {
            throw new HttpException(422, 'reportId is required');
        }

        $report = $this->repo->getIncidentReport($mainId, $reportId);
        if ($report === null) {
            throw new HttpException(404, 'Incident Report not found');
        }

        return $report;
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $body
     */
    private function resolveMainId(array $query, array $body): int
    {
        $claims = is_array($body['__auth_claims'] ?? null) ? $body['__auth_claims'] : [];
        $claimMainId = (int) ($claims['main_userid'] ?? 0);
        $requestedMainId = (int) ($query['main_id'] ?? 0);
        $mainId = $requestedMainId > 0 ? $requestedMainId : $claimMainId;
        if ($mainId <= 0) {
            throw new HttpException(422, 'main_id is required');
        }
        if ($claimMainId > 0 && $mainId !== $claimMainId) {
            throw new HttpException(403, 'main_id does not belong to the authenticated account');
        }

        return $mainId;
    }

    public function create(array $params = [], array $query = [], array $body = []): array
    {
        $claims = is_array($body['__auth_claims'] ?? null) ? $body['__auth_claims'] : [];
        $claimMainId = (int) ($claims['main_userid'] ?? 0);
        $mainId = (int) ($body['main_id'] ?? 0);
        if ($mainId <= 0) {
            throw new HttpException(422, 'main_id is required');
        }
        if ($claimMainId > 0 && $mainId !== $claimMainId) {
            throw new HttpException(403, 'main_id does not belong to the authenticated account');
        }

        $incidentReportId = trim((string) ($body['incident_report_id'] ?? ''));
        $description = trim((string) ($body['description'] ?? ''));
        $issueType = strtolower(trim((string) ($body['issue_type'] ?? 'other')));
        if ($incidentReportId === '' || $description === '') {
            throw new HttpException(422, 'incident_report_id and description are required');
        }
        if (!in_array($issueType, ['product_quality', 'service_quality', 'delivery', 'lbc_rto', 'other'], true)) {
            throw new HttpException(422, 'issue_type must be one of: product_quality, service_quality, delivery, lbc_rto, other');
        }
        if (strlen($incidentReportId) > 64) {
            throw new HttpException(422, 'incident_report_id is too long');
        }

        $quantity = $body['quantity'] ?? null;
        if ($quantity !== null && (!is_numeric($quantity) || (float) $quantity <= 0)) {
            throw new HttpException(422, 'quantity must be greater than zero');
        }

        $userId = (int) ($claims['sub'] ?? 0);
        try {
            return $this->repo->create($mainId, $userId > 0 ? $userId : null, $body);
        } catch (\RuntimeException $e) {
            throw new HttpException(422, $e->getMessage());
        }
    }
}
