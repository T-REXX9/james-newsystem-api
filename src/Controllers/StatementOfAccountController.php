<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Repositories\StatementOfAccountRepository;
use App\Support\CustomerMergeRedirectResolver;
use App\Support\Exceptions\HttpException;

final class StatementOfAccountController
{
    public function __construct(
        private readonly StatementOfAccountRepository $repo,
        private readonly ?CustomerMergeRedirectResolver $redirects = null
    )
    {
    }

    public function customers(array $params = [], array $query = [], array $body = []): array
    {
        $mainId = (int) ($query['main_id'] ?? 0);
        if ($mainId <= 0) {
            throw new HttpException(422, 'main_id is required');
        }

        $limit = array_key_exists('limit', $query) ? (int) $query['limit'] : 100;
        if ($limit < 0) {
            $limit = 100;
        }
        if ($limit > 0) {
            $limit = min($limit, 500);
        }

        return [
            'items' => $this->repo->listCustomers(
                $mainId,
                (string) ($query['search'] ?? ''),
                $limit,
                isset($query['user_type']) ? (string) $query['user_type'] : null
            ),
        ];
    }

    public function report(array $params = [], array $query = [], array $body = []): array
    {
        $customerId = trim((string) ($query['customer_id'] ?? ''));
        if ($customerId === '') {
            throw new HttpException(422, 'customer_id is required');
        }

        $reportType = (string) ($query['report_type'] ?? 'detailed');
        $dateType = (string) ($query['date_type'] ?? 'all');
        $dateFrom = isset($query['date_from']) ? (string) $query['date_from'] : null;
        $dateTo = isset($query['date_to']) ? (string) $query['date_to'] : null;

        $mainId = (int) ($query['main_id'] ?? 0);
        if ($mainId > 0) {
            $customerId = $this->redirects?->resolve($mainId, $customerId)['session_id'] ?? $customerId;
        }
        $year = isset($query['year']) && is_numeric($query['year']) ? (int) $query['year'] : null;
        return $this->repo->getStatementOfAccount($customerId, $reportType, $dateType, $dateFrom, $dateTo, $year);
    }
}
