<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Repositories\AuthRepository;
use App\Repositories\StaffActivityRepository;
use App\Services\StaffActivityBuilder;
use App\Support\Exceptions\HttpException;

final class StaffActivityController
{
    private const MODULE_ID = 'maintenance-profile-staff-activity';
    private const DAYS_PER_PAGE = 7;

    public function __construct(
        private readonly StaffActivityRepository $repo,
        private readonly AuthRepository $auth
    ) {
    }

    /** Master account, or an account whose access rights include the Staff Activity module. */
    public static function userCanView(AuthRepository $auth, array $userRow): bool
    {
        if ((string) ($userRow['ltype'] ?? '') === '1') {
            return true;
        }
        $rights = $auth->getDerivedAccessRights($userRow);

        return in_array(self::MODULE_ID, $rights, true) || in_array('*', $rights, true);
    }

    public function canView(array $claims): bool
    {
        if ((string) ($claims['user_type'] ?? '') === '1') {
            return true;
        }
        $row = $this->auth->findUserById((int) ($claims['sub'] ?? 0));

        return $row !== null && self::userCanView($this->auth, $row);
    }

    public function users(array $params = [], array $query = [], array $body = []): array
    {
        $claims = $this->claims($body);

        return ['items' => $this->repo->staff((int) $claims['main_userid'])];
    }

    public function days(array $params = [], array $query = [], array $body = []): array
    {
        $claims = $this->claims($body);
        $userId = (int) ($query['user_id'] ?? 0);
        if ($userId <= 0) {
            throw new HttpException(422, 'user_id is required');
        }
        if (!$this->repo->belongsToCompany($userId, (int) $claims['main_userid'])) {
            throw new HttpException(404, 'Staff account not found');
        }
        $from = $this->date($query['date_from'] ?? '', 'date_from');
        $to = $this->date($query['date_to'] ?? '', 'date_to');
        if ($from > $to) {
            throw new HttpException(422, 'date_from must not be after date_to');
        }
        $before = trim((string) ($query['before'] ?? ''));
        if ($before !== '') {
            $before = $this->date($before, 'before');
            $dayBefore = date('Y-m-d', strtotime($before . ' -1 day'));
            if ($dayBefore < $to) {
                $to = $dayBefore;
            }
        }

        $mainId = (int) $claims['main_userid'];
        $dates = $from > $to ? [] : $this->repo->activeDates($mainId, $userId, $from, $to, self::DAYS_PER_PAGE + 1);
        $hasMore = count($dates) > self::DAYS_PER_PAGE;
        $dates = array_slice($dates, 0, self::DAYS_PER_PAGE);
        if ($dates === []) {
            return ['days' => [], 'next_before' => null];
        }
        $oldest = $dates[count($dates) - 1];
        $days = StaffActivityBuilder::build($this->repo->events($mainId, $userId, $oldest, $to));

        return ['days' => $days, 'next_before' => $hasMore ? $oldest : null];
    }

    /** @return array<string, mixed> */
    private function claims(array $body): array
    {
        $claims = (array) ($body['__auth_claims'] ?? []);
        if ((int) ($claims['main_userid'] ?? 0) <= 0 || (int) ($claims['sub'] ?? 0) <= 0) {
            throw new HttpException(401, 'Invalid session');
        }
        if (!$this->canView($claims)) {
            throw new HttpException(403, 'You do not have access to Staff Activity');
        }

        return $claims;
    }

    private function date(mixed $value, string $field): string
    {
        $value = trim((string) $value);
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($parsed === false || $parsed->format('Y-m-d') !== $value) {
            throw new HttpException(422, "$field must be a date (YYYY-MM-DD)");
        }

        return $value;
    }
}
