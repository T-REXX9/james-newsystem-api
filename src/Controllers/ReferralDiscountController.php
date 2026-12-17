<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Repositories\ReferralDiscountRepository;
use App\Support\Exceptions\HttpException;
use RuntimeException;

/** Case 195: referral discount settings (owner) and customer referrals (Sales Inquiry). */
final class ReferralDiscountController
{
    public function __construct(private readonly ReferralDiscountRepository $repo)
    {
    }

    public function settings(array $params = [], array $query = [], array $body = []): array
    {
        return $this->repo->getSettings($this->mainId($query, $body));
    }

    public function updateSettings(array $params = [], array $query = [], array $body = []): array
    {
        $claims = is_array($body['__auth_claims'] ?? null) ? $body['__auth_claims'] : [];
        try {
            return $this->repo->saveSettings($this->mainId($query, $body), (int) ($claims['sub'] ?? 0), $body);
        } catch (RuntimeException $error) {
            throw new HttpException(422, $error->getMessage());
        }
    }

    /** Referrals noted for a customer, plus the settings the Sales Inquiry needs. */
    public function listReferrals(array $params = [], array $query = [], array $body = []): array
    {
        $mainId = $this->mainId($query, $body);
        $customerId = trim((string) ($query['customer_id'] ?? ''));
        if ($customerId === '') {
            throw new HttpException(422, 'customer_id is required');
        }
        $inquiryRefno = trim((string) ($query['inquiry_refno'] ?? ''));
        $ignored = $inquiryRefno !== '' ? $this->repo->dealDocuments($mainId, 'sales_inquiry', $inquiryRefno) : [];

        return [
            'settings' => $this->repo->getSettings($mainId),
            'referrals' => $this->repo->listForReferrer($mainId, $customerId, $ignored),
        ];
    }

    public function addReferral(array $params = [], array $query = [], array $body = []): array
    {
        try {
            return $this->repo->addReferral(
                $this->mainId($query, $body),
                (int) ($body['user_id'] ?? 0),
                (string) ($body['referrer_customer_id'] ?? ''),
                (string) ($body['referred_customer_id'] ?? '')
            );
        } catch (RuntimeException $error) {
            throw new HttpException(422, $error->getMessage());
        }
    }

    public function deleteReferral(array $params = [], array $query = [], array $body = []): array
    {
        $referralId = (int) ($params['referralId'] ?? 0);
        if ($referralId <= 0) {
            throw new HttpException(422, 'referralId is required');
        }
        try {
            $this->repo->deleteReferral($this->mainId($query, $body), $referralId);
        } catch (RuntimeException $error) {
            throw new HttpException(422, $error->getMessage());
        }
        return ['deleted' => true];
    }

    private function mainId(array $query, array $body): int
    {
        $mainId = (int) ($body['main_id'] ?? $query['main_id'] ?? 0);
        if ($mainId <= 0) {
            throw new HttpException(422, 'main_id is required');
        }
        return $mainId;
    }
}
