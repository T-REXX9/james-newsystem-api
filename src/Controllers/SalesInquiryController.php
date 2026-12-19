<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Repositories\SalesInquiryRepository;
use App\Support\Exceptions\HttpException;
use RuntimeException;

final class SalesInquiryController
{
    public function __construct(private readonly SalesInquiryRepository $repo)
    {
    }

    public function list(array $params = [], array $query = [], array $body = []): array
    {
        $mainId = (int) ($query['main_id'] ?? 0);
        if ($mainId <= 0) {
            throw new HttpException(422, 'main_id is required');
        }

        $search = trim((string) ($query['search'] ?? ''));
        $status = trim((string) ($query['status'] ?? 'active'));
        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = max(1, (int) ($query['per_page'] ?? 50));
        $dateFrom = $this->normalizeListDate($query['date_from'] ?? '');
        $dateTo = $this->normalizeListDate($query['date_to'] ?? '');
        $contactId = trim((string) ($query['contact_id'] ?? ''));

        return $this->repo->listInquiries($mainId, $search, $status, $page, $perPage, $contactId, $dateFrom, $dateTo);
    }

    private function normalizeListDate(mixed $value): string
    {
        $date = trim((string) $value);
        if ($date === '') {
            return '';
        }
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            throw new HttpException(422, 'date_from and date_to must use YYYY-MM-DD');
        }
        return $date;
    }

    public function show(array $params = [], array $query = [], array $body = []): array
    {
        $mainId = (int) ($query['main_id'] ?? 0);
        if ($mainId <= 0) {
            throw new HttpException(422, 'main_id is required');
        }

        $inquiryRefno = trim((string) ($params['inquiryRefno'] ?? ''));
        if ($inquiryRefno === '') {
            throw new HttpException(422, 'inquiryRefno is required');
        }

        $record = $this->repo->getInquiry($mainId, $inquiryRefno);
        if ($record === null) {
            throw new HttpException(404, 'Sales inquiry not found');
        }

        return $record;
    }

    public function recheckVipDiscount(array $params = [], array $query = [], array $body = []): array
    {
        $mainId = (int) ($body['main_id'] ?? 0);
        $inquiryRefno = trim((string) ($params['inquiryRefno'] ?? ''));
        if ($mainId <= 0 || $inquiryRefno === '') {
            throw new HttpException(422, 'main_id and inquiryRefno are required');
        }

        try {
            return $this->repo->recheckVipDiscount($mainId, $inquiryRefno);
        } catch (RuntimeException $e) {
            throw new HttpException(422, $e->getMessage());
        }
    }

    public function create(array $params = [], array $query = [], array $body = []): array
    {
        $mainId = (int) ($body['main_id'] ?? 0);
        $userId = (int) ($body['user_id'] ?? 0);
        if ($mainId <= 0 || $userId <= 0) {
            throw new HttpException(422, 'main_id and user_id are required');
        }

        try {
            return $this->repo->createInquiry($mainId, $userId, $body);
        } catch (RuntimeException $e) {
            throw new HttpException(422, $e->getMessage());
        }
    }

    public function replace(array $params = [], array $query = [], array $body = []): array
    {
        $mainId = (int) ($body['main_id'] ?? 0);
        $userId = (int) ($body['user_id'] ?? 0);
        $sourceRefno = trim((string) ($params['inquiryRefno'] ?? ''));
        if ($mainId <= 0 || $userId <= 0 || $sourceRefno === '') {
            throw new HttpException(422, 'main_id, user_id and inquiryRefno are required');
        }
        try {
            return $this->repo->replaceInquiry($mainId, $userId, $sourceRefno, $body);
        } catch (RuntimeException $e) {
            throw new HttpException(422, $e->getMessage());
        }
    }

    public function update(array $params = [], array $query = [], array $body = []): array
    {
        $mainId = (int) ($body['main_id'] ?? 0);
        if ($mainId <= 0) {
            throw new HttpException(422, 'main_id is required');
        }

        $inquiryRefno = trim((string) ($params['inquiryRefno'] ?? ''));
        if ($inquiryRefno === '') {
            throw new HttpException(422, 'inquiryRefno is required');
        }

        try {
            $claims = is_array($body['__auth_claims'] ?? null) ? $body['__auth_claims'] : [];
            $record = $this->repo->updateInquiry(
                $mainId,
                $inquiryRefno,
                $body,
                (int) ($body['user_id'] ?? 0),
                (string) ($claims['user_type'] ?? '') === '1'
            );
        } catch (HttpException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            throw new HttpException(422, $e->getMessage());
        }

        if ($record === null) {
            throw new HttpException(404, 'Sales inquiry not found');
        }

        return $record;
    }

    /** Case 183: save or clear why the inquiry did not push through. */
    public function setNoSaleReason(array $params = [], array $query = [], array $body = []): array
    {
        $mainId = (int) ($body['main_id'] ?? 0);
        $inquiryRefno = trim((string) ($params['inquiryRefno'] ?? ''));
        if ($mainId <= 0 || $inquiryRefno === '') {
            throw new HttpException(422, 'main_id and inquiryRefno are required');
        }

        try {
            $record = $this->repo->setNoSaleReason(
                $mainId,
                $inquiryRefno,
                (string) ($body['reason'] ?? ''),
                (string) ($body['note'] ?? ''),
                (int) ($body['user_id'] ?? 0)
            );
        } catch (RuntimeException $e) {
            throw new HttpException(422, $e->getMessage());
        }
        if ($record === null) {
            throw new HttpException(404, 'Sales inquiry not found');
        }

        return $record;
    }

    public function delete(array $params = [], array $query = [], array $body = []): array
    {
        $mainId = (int) ($query['main_id'] ?? 0);
        if ($mainId <= 0) {
            throw new HttpException(422, 'main_id is required');
        }

        $inquiryRefno = trim((string) ($params['inquiryRefno'] ?? ''));
        if ($inquiryRefno === '') {
            throw new HttpException(422, 'inquiryRefno is required');
        }

        $claims = is_array($body['__auth_claims'] ?? null) ? $body['__auth_claims'] : [];
        $deleted = $this->repo->cancelInquiry(
            $mainId,
            $inquiryRefno,
            (int) ($body['user_id'] ?? 0),
            (string) ($claims['user_type'] ?? '') === '1'
        );
        if (!$deleted) {
            throw new HttpException(404, 'Sales inquiry not found');
        }

        return [
            'deleted' => true,
            'mode' => 'soft_cancel',
            'inquiry_refno' => $inquiryRefno,
        ];
    }

    public function addItem(array $params = [], array $query = [], array $body = []): array
    {
        $mainId = (int) ($body['main_id'] ?? 0);
        if ($mainId <= 0) {
            throw new HttpException(422, 'main_id is required');
        }

        $inquiryRefno = trim((string) ($params['inquiryRefno'] ?? ''));
        if ($inquiryRefno === '') {
            throw new HttpException(422, 'inquiryRefno is required');
        }

        try {
            $claims = is_array($body['__auth_claims'] ?? null) ? $body['__auth_claims'] : [];
            return $this->repo->addItem($mainId, $inquiryRefno, $body, (int) ($body['user_id'] ?? 0), (string) ($claims['user_type'] ?? '') === '1');
        } catch (HttpException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            throw new HttpException(422, $e->getMessage());
        }
    }

    public function updateItem(array $params = [], array $query = [], array $body = []): array
    {
        $mainId = (int) ($body['main_id'] ?? 0);
        if ($mainId <= 0) {
            throw new HttpException(422, 'main_id is required');
        }

        $itemId = (int) ($params['itemId'] ?? 0);
        if ($itemId <= 0) {
            throw new HttpException(422, 'itemId is required');
        }

        try {
            $claims = is_array($body['__auth_claims'] ?? null) ? $body['__auth_claims'] : [];
            $item = $this->repo->updateItem($mainId, $itemId, $body, (int) ($body['user_id'] ?? 0), (string) ($claims['user_type'] ?? '') === '1');
        } catch (HttpException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            throw new HttpException(422, $e->getMessage());
        }

        if ($item === null) {
            throw new HttpException(404, 'Sales inquiry item not found');
        }

        return $item;
    }

    public function deleteItem(array $params = [], array $query = [], array $body = []): array
    {
        $mainId = (int) ($query['main_id'] ?? 0);
        if ($mainId <= 0) {
            throw new HttpException(422, 'main_id is required');
        }

        $itemId = (int) ($params['itemId'] ?? 0);
        if ($itemId <= 0) {
            throw new HttpException(422, 'itemId is required');
        }

        $claims = is_array($body['__auth_claims'] ?? null) ? $body['__auth_claims'] : [];
        $deleted = $this->repo->deleteItem($mainId, $itemId, (int) ($body['user_id'] ?? 0), (string) ($claims['user_type'] ?? '') === '1');
        if (!$deleted) {
            throw new HttpException(404, 'Sales inquiry item not found');
        }

        return [
            'deleted' => true,
            'item_id' => $itemId,
        ];
    }

    public function action(array $params = [], array $query = [], array $body = []): array
    {
        $mainId = (int) ($body['main_id'] ?? 0);
        $userId = (int) ($body['user_id'] ?? 0);
        if ($mainId <= 0 || $userId <= 0) {
            throw new HttpException(422, 'main_id and user_id are required');
        }

        $inquiryRefno = trim((string) ($params['inquiryRefno'] ?? ''));
        if ($inquiryRefno === '') {
            throw new HttpException(422, 'inquiryRefno is required');
        }

        $action = trim((string) ($params['action'] ?? ''));
        if ($action === '') {
            throw new HttpException(422, 'action is required');
        }

        try {
            $normalized = strtolower($action);
            if (in_array($normalized, ['approve', 'approved', 'approverecord', 'submitted'], true)) {
                $record = $this->repo->submitInquiryForConversion($mainId, $inquiryRefno, $userId);
                if ($record === null) {
                    throw new HttpException(404, 'Sales inquiry not found');
                }
                return $record;
            }
            if (in_array($normalized, ['convert', 'convert-to-order', 'convertsales'], true)) {
                return $this->repo->convertToSalesOrder($mainId, $userId, $inquiryRefno);
            }
        } catch (HttpException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            throw new HttpException(422, $e->getMessage());
        }

        throw new HttpException(422, 'Unsupported action: ' . $action);
    }
}
