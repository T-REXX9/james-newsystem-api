<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Repositories\PaymentTermRepository;
use App\Support\Exceptions\HttpException;
use RuntimeException;

final class PaymentTermController
{
    private const MAX_NAME_LENGTH = 225;

    public function __construct(private readonly PaymentTermRepository $repo)
    {
    }

    public function list(array $params = [], array $query = [], array $body = []): array
    {
        return $this->repo->listTerms($this->mainId($query), trim((string) ($query['search'] ?? '')));
    }

    public function create(array $params = [], array $query = [], array $body = []): array
    {
        $mainId = $this->mainId($body);
        $name = $this->name($body);
        try {
            return $this->repo->createTerm($mainId, $name);
        } catch (RuntimeException $e) {
            throw new HttpException(422, $e->getMessage());
        }
    }

    public function update(array $params = [], array $query = [], array $body = []): array
    {
        $mainId = $this->mainId($body);
        $termId = $this->termId($params);
        $name = $this->name($body);
        try {
            $updated = $this->repo->updateTerm($mainId, $termId, $name);
        } catch (RuntimeException $e) {
            throw new HttpException(422, $e->getMessage());
        }
        if ($updated === null) {
            throw new HttpException(404, 'Payment term not found');
        }

        return $updated;
    }

    public function delete(array $params = [], array $query = [], array $body = []): array
    {
        $termId = $this->termId($params);
        if (!$this->repo->deleteTerm($this->mainId($query), $termId)) {
            throw new HttpException(404, 'Payment term not found');
        }

        return ['deleted' => true, 'term_id' => $termId];
    }

    private function mainId(array $source): int
    {
        $mainId = (int) ($source['main_id'] ?? 0);
        if ($mainId <= 0) {
            throw new HttpException(422, 'main_id is required');
        }

        return $mainId;
    }

    private function termId(array $params): int
    {
        $termId = (int) ($params['termId'] ?? 0);
        if ($termId <= 0) {
            throw new HttpException(422, 'termId is required');
        }

        return $termId;
    }

    private function name(array $body): string
    {
        $name = trim(preg_replace('/\s+/', ' ', (string) ($body['name'] ?? '')) ?? '');
        if ($name === '') {
            throw new HttpException(422, 'Payment term name is required');
        }
        if (strlen($name) > self::MAX_NAME_LENGTH) {
            throw new HttpException(422, 'Payment term name is too long');
        }

        return $name;
    }
}
