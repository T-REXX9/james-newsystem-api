<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Repositories\ProductRepository;
use App\Support\Exceptions\HttpException;

final class ProductController
{
    public function __construct(private readonly ProductRepository $repo)
    {
    }

    public function list(array $params = [], array $query = [], array $body = []): array
    {
        $mainId = (int) ($query['main_id'] ?? 0);
        if ($mainId <= 0) {
            throw new HttpException(422, 'main_id is required');
        }

        $search = trim((string) ($query['search'] ?? ''));
        $fieldFilters = [
            'part_no' => trim((string) ($query['part_no'] ?? '')),
            'item_code' => trim((string) ($query['item_code'] ?? '')),
            'description' => trim((string) ($query['description'] ?? '')),
            'application' => trim((string) ($query['application'] ?? '')),
            'original_pn' => trim((string) ($query['original_pn'] ?? '')),
            'category' => trim((string) ($query['category'] ?? '')),
            'oem_no' => trim((string) ($query['oem_no'] ?? '')),
            'descriptive_inquiry' => trim((string) ($query['descriptive_inquiry'] ?? '')),
            'brand' => trim((string) ($query['brand'] ?? '')),
            'size' => trim((string) ($query['size'] ?? '')),
            'holes' => trim((string) ($query['holes'] ?? '')),
            'cylinder' => trim((string) ($query['cylinder'] ?? '')),
            'barcode' => trim((string) ($query['barcode'] ?? '')),
        ];
        $status = strtolower(trim((string) ($query['status'] ?? 'all')));
        if (!in_array($status, ['all', 'active', 'inactive'], true)) {
            throw new HttpException(422, 'status must be one of: all, active, inactive');
        }

        $page = max(1, (int) ($query['page'] ?? 1));
        $perPage = max(1, (int) ($query['per_page'] ?? 100));
        $reorderOnly = in_array(
            strtolower(trim((string) ($query['reorder_only'] ?? ''))),
            ['1', 'true', 'yes', 'on'],
            true
        );

        return $this->repo->listProducts($mainId, $search, $status, $page, $perPage, $fieldFilters, $reorderOnly);
    }

    /** Product fields needed by the Sales Inquiry picker, scoped by that workflow's view permission. */
    public function listForSalesInquiry(array $params = [], array $query = [], array $body = []): array
    {
        $result = $this->list($params, $query, $body);
        $allowedFields = [
            'id', 'part_no', 'oem_no', 'brand', 'barcode', 'no_of_pieces_per_box',
            'item_code', 'description', 'packing', 'size', 'reorder_quantity', 'status',
            'category', 'descriptive_inquiry', 'no_of_holes', 'original_pn_no',
            'application', 'location', 'no_of_cylinder', 'price_vip1', 'price_vip2',
            'price_vip3', 'price_vip1_old', 'price_vip2_old', 'price_vip3_old',
            'last_price_update', 'total_stock', 'stock_wh1', 'stock_wh2', 'stock_wh3',
            'stock_wh4', 'stock_wh5', 'stock_wh6', 'record_image',
            'record_image_position', 'is_deleted',
        ];

        $result['items'] = array_map(
            static fn (array $item): array => array_intersect_key($item, array_flip($allowedFields)),
            $result['items'] ?? []
        );
        unset($result['meta']['warehouse_labels']);
        return $result;
    }

    public function showForSalesInquiry(array $params = [], array $query = [], array $body = []): array
    {
        $mainId = (int) ($query['main_id'] ?? 0);
        if ($mainId <= 0) {
            throw new HttpException(422, 'main_id is required');
        }

        $product = $this->show($params, $query, $body);
        $allowedFields = [
            'id', 'part_no', 'oem_no', 'brand', 'barcode', 'no_of_pieces_per_box',
            'item_code', 'description', 'packing', 'size', 'reorder_quantity', 'status',
            'category', 'descriptive_inquiry', 'no_of_holes', 'original_pn_no',
            'application', 'location', 'no_of_cylinder', 'price_vip1', 'price_vip2',
            'price_vip3', 'price_vip1_old', 'price_vip2_old', 'price_vip3_old',
            'last_price_update', 'total_stock', 'stock_wh1', 'stock_wh2', 'stock_wh3',
            'stock_wh4', 'stock_wh5', 'stock_wh6', 'record_image',
            'record_image_position', 'is_deleted',
        ];
        return array_intersect_key($product, array_flip($allowedFields));
    }

    public function show(array $params = [], array $query = [], array $body = []): array
    {
        $mainId = (int) ($query['main_id'] ?? 0);
        if ($mainId <= 0) {
            throw new HttpException(422, 'main_id is required');
        }

        $session = trim((string) ($params['productSession'] ?? ''));
        if ($session === '') {
            throw new HttpException(422, 'productSession is required');
        }

        $item = $this->repo->getProductBySession($mainId, $session);
        if ($item === null) {
            throw new HttpException(404, 'Product not found');
        }

        return $item;
    }

    public function create(array $params = [], array $query = [], array $body = []): array
    {
        $mainId = (int) ($body['main_id'] ?? 0);
        if ($mainId <= 0) {
            throw new HttpException(422, 'main_id is required');
        }
        if (trim((string) ($body['product_code_prefix'] ?? $body['item_code'] ?? '')) === '') {
            throw new HttpException(422, 'product_code_prefix is required when creating a product');
        }
        $userId = (int) ($body['user_id'] ?? 0);

        try {
            return $this->repo->createProduct($mainId, $userId, $body);
        } catch (\InvalidArgumentException $e) {
            throw new HttpException(422, $e->getMessage());
        }
    }

    public function createOptions(array $params = [], array $query = [], array $body = []): array
    {
        $mainId = (int) ($query['main_id'] ?? 0);
        if ($mainId <= 0) {
            throw new HttpException(422, 'main_id is required');
        }

        return $this->repo->getProductCreateOptions($mainId);
    }

    public function update(array $params = [], array $query = [], array $body = []): array
    {
        $mainId = (int) ($body['main_id'] ?? 0);
        if ($mainId <= 0) {
            throw new HttpException(422, 'main_id is required');
        }
        $session = trim((string) ($params['productSession'] ?? ''));
        if ($session === '') {
            throw new HttpException(422, 'productSession is required');
        }

        try {
            $updated = $this->repo->updateProduct($mainId, $session, $body);
        } catch (\InvalidArgumentException $e) {
            throw new HttpException(422, $e->getMessage());
        }
        if ($updated === null) {
            throw new HttpException(404, 'Product not found');
        }
        return $updated;
    }

    public function regenerateItemCode(array $params = [], array $query = [], array $body = []): array
    {
        $mainId = (int) ($body['main_id'] ?? 0);
        if ($mainId <= 0) {
            throw new HttpException(422, 'main_id is required');
        }

        $session = trim((string) ($params['productSession'] ?? ''));
        if ($session === '') {
            throw new HttpException(422, 'productSession is required');
        }

        $prefix = trim((string) ($body['product_code_prefix'] ?? ''));
        if ($prefix === '') {
            throw new HttpException(422, 'product_code_prefix is required');
        }

        try {
            $result = $this->repo->regenerateProductItemCode(
                $mainId,
                $session,
                $prefix,
                (int) ($body['user_id'] ?? 0)
            );
        } catch (\InvalidArgumentException $e) {
            throw new HttpException(422, $e->getMessage());
        }
        if ($result === null) {
            throw new HttpException(404, 'Product not found');
        }
        return $result;
    }

    public function bulkUpdate(array $params = [], array $query = [], array $body = []): array
    {
        $mainId = (int) ($body['main_id'] ?? 0);
        if ($mainId <= 0) {
            throw new HttpException(422, 'main_id is required');
        }
        $ids = is_array($body['ids'] ?? null) ? $body['ids'] : [];
        if (count($ids) === 0) {
            throw new HttpException(422, 'ids is required');
        }
        $updates = is_array($body['updates'] ?? null) ? $body['updates'] : [];
        if (count($updates) === 0) {
            throw new HttpException(422, 'updates is required');
        }

        return $this->repo->bulkUpdateProducts($mainId, $ids, $updates);
    }

    public function delete(array $params = [], array $query = [], array $body = []): array
    {
        $mainId = (int) ($query['main_id'] ?? 0);
        if ($mainId <= 0) {
            throw new HttpException(422, 'main_id is required');
        }
        $session = trim((string) ($params['productSession'] ?? ''));
        if ($session === '') {
            throw new HttpException(422, 'productSession is required');
        }

        $ok = $this->repo->deleteProduct($mainId, $session);
        if (!$ok) {
            throw new HttpException(404, 'Product not found');
        }

        return [
            'deleted' => true,
            'product_session' => $session,
        ];
    }
}
