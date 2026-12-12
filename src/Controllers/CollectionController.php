<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Repositories\CollectionRepository;
use App\Support\CustomerMergeRedirectResolver;
use App\Support\Exceptions\HttpException;
use DateTimeImmutable;

final class CollectionController
{
    public function __construct(
        private readonly CollectionRepository $repo,
        private readonly ?CustomerMergeRedirectResolver $redirects = null
    )
    {
    }

    public function list(array $params = [], array $query = [], array $body = []): array
    {
        $mainId = (int) ($query['main_id'] ?? 0);
        if ($mainId <= 0) {
            throw new HttpException(422, 'main_id is required');
        }

        return $this->repo->listCollections(
            $mainId,
            (string) ($query['search'] ?? ''),
            (string) ($query['status'] ?? ''),
            (string) ($query['date_from'] ?? ''),
            (string) ($query['date_to'] ?? '')
        );
    }

    public function summary(array $params = [], array $query = [], array $body = []): array
    {
        $mainId = (int) ($query['main_id'] ?? 0);
        if ($mainId <= 0) {
            throw new HttpException(422, 'main_id is required');
        }

        $dateType = strtolower(trim((string) ($query['date_type'] ?? 'today')));
        [$dateFrom, $dateTo] = $this->resolveDateRange(
            $dateType,
            (string) ($query['date_from'] ?? ''),
            (string) ($query['date_to'] ?? '')
        );
        $limit = (int) ($query['limit'] ?? 200);
        if ($limit <= 0) {
            $limit = 200;
        }
        $limit = min($limit, 1000);

        return $this->repo->collectionSummary(
            $mainId,
            $dateFrom,
            $dateTo,
            (string) ($query['bank'] ?? ''),
            (string) ($query['check_status'] ?? ''),
            $this->redirects?->resolve($mainId, (string) ($query['customer_id'] ?? ''))['session_id'] ?? (string) ($query['customer_id'] ?? ''),
            (string) ($query['collection_type'] ?? ''),
            $limit
        );
    }

    public function create(array $params = [], array $query = [], array $body = []): array
    {
        $mainId = (int) ($body['main_id'] ?? 0);
        $userId = (int) ($body['user_id'] ?? 0);
        if ($mainId <= 0 || $userId <= 0) {
            throw new HttpException(422, 'main_id and user_id are required');
        }

        return $this->repo->createCollection($mainId, $userId);
    }

    public function show(array $params, array $query = [], array $body = []): array
    {
        $refno = (string) ($params['collectionRefno'] ?? '');
        if ($refno === '') {
            throw new HttpException(422, 'collectionRefno is required');
        }

        $record = $this->repo->getCollection($refno);
        if ($record === null) {
            throw new HttpException(404, 'Collection record not found');
        }

        return $record;
    }

    public function updateHeader(array $params, array $query = [], array $body = []): array
    {
        $refno = (string) ($params['collectionRefno'] ?? '');
        $mainId = (int) ($body['main_id'] ?? 0);
        $userId = (int) ($body['user_id'] ?? 0);
        $collectionNo = trim((string) ($body['collection_no'] ?? ''));
        $date = (string) ($body['date'] ?? '');
        if ($refno === '' || $mainId <= 0 || $userId <= 0 || $collectionNo === '' || $date === '') {
            throw new HttpException(422, 'collectionRefno, main_id, user_id, collection_no and date are required');
        }

        return $this->repo->updateCollectionHeader($refno, $mainId, $userId, $collectionNo, $date);
    }

    public function items(array $params, array $query = [], array $body = []): array
    {
        $refno = (string) ($params['collectionRefno'] ?? '');
        if ($refno === '') {
            throw new HttpException(422, 'collectionRefno is required');
        }

        return [
            'collection_refno' => $refno,
            'items' => $this->repo->getCollectionItems($refno),
        ];
    }

    public function unpaid(array $params = [], array $query = [], array $body = []): array
    {
        $mainId = (int) ($query['main_id'] ?? 0);
        $customerId = (string) ($query['customer_id'] ?? '');
        if ($mainId <= 0 || $customerId === '') {
            throw new HttpException(422, 'main_id and customer_id are required');
        }

        $customerId = $this->redirects?->resolve($mainId, $customerId)['session_id'] ?? $customerId;
        return $this->repo->getUnpaidInvoicesAndOrderSlips($mainId, $customerId);
    }

    public function addPayment(array $params, array $query = [], array $body = []): array
    {
        $refno = (string) ($params['collectionRefno'] ?? '');
        if ($refno === '') {
            throw new HttpException(422, 'collectionRefno is required');
        }

        $required = ['main_id', 'user_id', 'customer_id', 'type', 'amount', 'status', 'collect_date'];
        foreach ($required as $field) {
            if (!isset($body[$field]) || $body[$field] === '') {
                throw new HttpException(422, $field . ' is required');
            }
        }

        $rawType = (string) ($body['type'] ?? '');
        $normalizedType = $this->normalizeCollectionType($rawType);
        $normalizedCheckNo = (string) ($body['check_no'] ?? '');
        if ($this->isLegacyTransferType($rawType)) {
            // Old system records transfer-like collections as Check with empty check no (counted as TT in reports).
            $normalizedCheckNo = '';
        }

        $body['customer_id'] = $this->redirects?->resolve((int) $body['main_id'], (string) $body['customer_id'])['session_id'] ?? (string) $body['customer_id'];
        $itemId = $this->repo->addCollectionPayment($refno, [
            'main_id' => (int) $body['main_id'],
            'user_id' => (int) $body['user_id'],
            'customer_id' => (string) $body['customer_id'],
            'type' => $normalizedType,
            'bank' => (string) ($body['bank'] ?? ''),
            'check_no' => $normalizedCheckNo,
            'check_date' => (string) ($body['check_date'] ?? ''),
            'amount' => (float) $body['amount'],
            'status' => (string) $body['status'],
            'remarks' => (string) ($body['remarks'] ?? ''),
            'collect_date' => (string) $body['collect_date'],
            'transactions' => is_array($body['transactions'] ?? null) ? $body['transactions'] : [],
        ]);

        return [
            'collection_refno' => $refno,
            'collection_item_id' => $itemId,
        ];
    }

    public function action(array $params, array $query = [], array $body = []): array
    {
        $refno = (string) ($params['collectionRefno'] ?? '');
        $action = strtolower((string) ($params['action'] ?? ''));
        if ($refno === '' || $action === '') {
            throw new HttpException(422, 'collectionRefno and action are required');
        }

        $mainId = (int) ($body['main_id'] ?? 0);
        $userId = (int) ($body['user_id'] ?? 0);
        if (in_array($action, ['postrecord', 'posttoledger'], true) && ($mainId <= 0 || $userId <= 0)) {
            throw new HttpException(422, 'Authenticated account details are required');
        }

        return match ($action) {
            'submitrecord' => $this->submitRecord($refno, $body),
            'approverecord' => $this->approveRecord($refno, $body),
            'disapproverecord' => $this->disapproveRecord($refno, $body),
            'cancelrecord' => $this->repo->setCollectionStatus($refno, 'Cancelled'),
            'postrecord' => $this->repo->postCollection($refno, $mainId, $userId),
            'posttoledger' => $this->repo->rebuildCollectionLedger($refno, $mainId, $userId),
            default => throw new HttpException(422, 'Unsupported action'),
        };
    }

    public function delete(array $params, array $query = [], array $body = []): array
    {
        $refno = (string) ($params['collectionRefno'] ?? '');
        $mainId = (int) ($body['main_id'] ?? 0);
        $userId = (int) ($body['user_id'] ?? 0);
        if ($refno === '') {
            throw new HttpException(422, 'collectionRefno is required');
        }
        if ($mainId <= 0 || $userId <= 0) {
            throw new HttpException(422, 'Authenticated account details are required');
        }

        $record = $this->repo->getCollection($refno);
        if ($record === null) {
            throw new HttpException(404, 'Collection record not found');
        }

        $this->repo->deleteCollection($refno, $mainId, $userId);
        return ['deleted' => true, 'collection_refno' => $refno];
    }

    public function deleteItem(array $params, array $query = [], array $body = []): array
    {
        $itemId = (int) ($params['itemId'] ?? 0);
        if ($itemId <= 0) {
            throw new HttpException(422, 'itemId is required');
        }

        $mainId = (int) ($body['main_id'] ?? 0);
        $userId = (int) ($body['user_id'] ?? 0);
        if ($mainId <= 0 || $userId <= 0) {
            throw new HttpException(422, 'Authenticated account details are required');
        }

        try {
            $this->repo->deleteCollectionItem($itemId, $mainId, $userId);
        } catch (\RuntimeException $e) {
            if ($e->getMessage() === 'Collection item not found') {
                throw new HttpException(404, $e->getMessage());
            }
            throw $e;
        }
        return ['deleted' => true, 'collection_item_id' => $itemId];
    }

    public function updateItem(array $params, array $query = [], array $body = []): array
    {
        $itemId = (int) ($params['itemId'] ?? 0);
        if ($itemId <= 0) {
            throw new HttpException(422, 'itemId is required');
        }

        if (isset($body['type'])) {
            $rawType = (string) $body['type'];
            $body['type'] = $this->normalizeCollectionType($rawType);
            if ($this->isLegacyTransferType($rawType)) {
                $body['check_no'] = '';
            }
        }

        return $this->repo->updateCollectionPaymentLine($itemId, $body);
    }

    public function postItems(array $params, array $query = [], array $body = []): array
    {
        $refno = (string) ($params['collectionRefno'] ?? '');
        $mainId = (int) ($body['main_id'] ?? 0);
        $userId = (int) ($body['user_id'] ?? 0);
        $itemIds = is_array($body['item_ids'] ?? null) ? $body['item_ids'] : [];

        if ($refno === '' || $mainId <= 0 || $userId <= 0 || count($itemIds) === 0) {
            throw new HttpException(422, 'collectionRefno, main_id, user_id and item_ids are required');
        }

        return $this->repo->postCollectionItems($refno, $itemIds, $mainId, $userId);
    }

    public function bookmark(array $params, array $query = [], array $body = []): array
    {
        [$refno, $mainId, $userId] = $this->bookmarkScope($params, $body);
        return [
            'collection_refno' => $refno,
            'item_id' => $this->repo->getCollectionBookmark($mainId, $userId, $refno),
        ];
    }

    public function setBookmark(array $params, array $query = [], array $body = []): array
    {
        [$refno, $mainId, $userId] = $this->bookmarkScope($params, $body);
        $rawItemId = $body['item_id'] ?? null;
        $itemId = $rawItemId === null || $rawItemId === '' ? null : (int) $rawItemId;
        if ($itemId !== null && $itemId <= 0) {
            throw new HttpException(422, 'item_id must be a payment line id or null');
        }

        try {
            $saved = $this->repo->setCollectionBookmark($mainId, $userId, $refno, $itemId);
        } catch (\RuntimeException $error) {
            throw new HttpException(404, $error->getMessage());
        }

        return ['collection_refno' => $refno, 'item_id' => $saved];
    }

    /** @return array{0: string, 1: int, 2: int} */
    private function bookmarkScope(array $params, array $body): array
    {
        $refno = trim((string) ($params['collectionRefno'] ?? ''));
        $claims = is_array($body['__auth_claims'] ?? null) ? $body['__auth_claims'] : [];
        $mainId = (int) ($claims['main_userid'] ?? 0);
        $userId = (int) ($claims['sub'] ?? 0);
        if ($refno === '' || $mainId <= 0 || $userId <= 0) {
            throw new HttpException(422, 'collectionRefno and an authenticated user are required');
        }
        return [$refno, $mainId, $userId];
    }

    public function approverLogs(array $params, array $query = [], array $body = []): array
    {
        $refno = (string) ($params['collectionRefno'] ?? '');
        if ($refno === '') {
            throw new HttpException(422, 'collectionRefno is required');
        }

        return [
            'collection_refno' => $refno,
            'logs' => $this->repo->getApproverLogs($refno),
        ];
    }

    private function submitRecord(string $refno, array $body): array
    {
        $mainId = (int) ($body['main_id'] ?? 0);
        if ($mainId <= 0) {
            throw new HttpException(422, 'main_id is required for submitrecord');
        }
        return $this->repo->submitCollection($refno, $mainId);
    }

    private function approveRecord(string $refno, array $body): array
    {
        $mainId = (int) ($body['main_id'] ?? 0);
        $staffId = (string) ($body['staff_id'] ?? '');
        if ($mainId <= 0 || $staffId === '') {
            throw new HttpException(422, 'main_id and staff_id are required for approverecord');
        }

        return $this->repo->approveOrDisapproveCollection(
            $refno,
            $mainId,
            $staffId,
            'Approve',
            isset($body['remarks']) ? (string) $body['remarks'] : null
        );
    }

    private function disapproveRecord(string $refno, array $body): array
    {
        $mainId = (int) ($body['main_id'] ?? 0);
        $staffId = (string) ($body['staff_id'] ?? '');
        if ($mainId <= 0 || $staffId === '') {
            throw new HttpException(422, 'main_id and staff_id are required for disapproverecord');
        }

        return $this->repo->approveOrDisapproveCollection(
            $refno,
            $mainId,
            $staffId,
            'Disapprove',
            isset($body['remarks']) ? (string) $body['remarks'] : null
        );
    }

    /**
     * @return array{0:string,1:string}
     */
    private function resolveDateRange(string $dateType, string $dateFrom, string $dateTo): array
    {
        $today = new DateTimeImmutable('today');

        return match ($dateType) {
            'all' => ['1900-01-01', $today->format('Y-m-d')],
            'today' => [$today->format('Y-m-d'), $today->format('Y-m-d')],
            'week' => [$today->modify('-1 week')->format('Y-m-d'), $today->format('Y-m-d')],
            'month' => [$today->modify('-1 month')->format('Y-m-d'), $today->format('Y-m-d')],
            'year' => [$today->modify('-1 year')->format('Y-m-d'), $today->format('Y-m-d')],
            'custom' => [
                $this->normalizeDateOrToday($dateFrom, $today),
                $this->normalizeDateOrToday($dateTo, $today),
            ],
            default => [$today->format('Y-m-d'), $today->format('Y-m-d')],
        };
    }

    private function normalizeDateOrToday(string $value, DateTimeImmutable $fallback): string
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            return $fallback->format('Y-m-d');
        }
        $ts = strtotime($trimmed);
        if ($ts === false) {
            return $fallback->format('Y-m-d');
        }
        return date('Y-m-d', $ts);
    }

    private function normalizeCollectionType(string $type): string
    {
        $normalized = strtoupper(trim($type));
        return match ($normalized) {
            'CASH' => 'Cash',
            'CHECK', 'CHEQUE', 'TT', 'T/T', 'ONLINE TRANSFER', 'CREDIT CARD' => 'Check',
            default => throw new HttpException(422, 'Unsupported collection payment type'),
        };
    }

    private function isLegacyTransferType(string $type): bool
    {
        $normalized = strtoupper(trim($type));
        return $normalized === 'TT'
            || $normalized === 'T/T'
            || $normalized === 'ONLINE TRANSFER'
            || $normalized === 'CREDIT CARD';
    }
}
