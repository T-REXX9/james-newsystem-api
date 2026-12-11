<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Repositories\AuthRepository;
use App\Repositories\RolePermissionRepository;
use App\Repositories\StaffActivityRepository;
use App\Services\StaffActivityBuilder;
use App\Support\ActionPermissionPolicy;
use App\Support\Exceptions\HttpException;

final class StaffActivityController
{
    private const MODULE_ID = 'maintenance-profile-staff-activity';
    /** Access Control module that contains the page (legacy module-level grants). */
    private const PARENT_MODULE_ID = 'maintenance';
    /** Page label used by System Access Page Action Permissions. */
    private const PAGE_LABEL = 'Staff Activity';
    private const DAYS_PER_PAGE = 7;

    public function __construct(
        private readonly StaffActivityRepository $repo,
        private readonly AuthRepository $auth,
        private readonly RolePermissionRepository $permissions
    ) {
    }

    /**
     * Same rule as the page in System Access (App.tsx checkPermission): a Master
     * User, or an account granted the page (the page, its Maintenance module, or
     * '*') whose Page Action Permissions allow "view" on Staff Activity.
     */
    public static function userCanView(AuthRepository $auth, RolePermissionRepository $permissions, array $userRow): bool
    {
        if ((string) ($userRow['ltype'] ?? '') === '1') {
            return true;
        }
        $rights = $auth->getDerivedAccessRights($userRow);
        if (array_intersect([self::MODULE_ID, self::PARENT_MODULE_ID, '*'], $rights) === []) {
            return false;
        }
        $actions = $permissions->getActionPermissionsForAccount(
            $auth->resolveMainUserId($userRow),
            (int) ($userRow['lid'] ?? 0),
            (int) ($userRow['ltype'] ?? 0)
        );

        return ActionPermissionPolicy::allows($actions, 'view', false, self::PAGE_LABEL);
    }

    private static function isMaster(array $claims): bool
    {
        return (string) ($claims['user_type'] ?? '') === '1';
    }

    public function canView(array $claims): bool
    {
        if (self::isMaster($claims)) {
            return true;
        }
        $row = $this->auth->findUserById((int) ($claims['sub'] ?? 0));

        return $row !== null && self::userCanView($this->auth, $this->permissions, $row);
    }

    public function users(array $params = [], array $query = [], array $body = []): array
    {
        $claims = $this->claims($body);

        // Non-masters only see staff; Master User accounts stay hidden from them.
        return ['items' => $this->repo->staff((int) $claims['main_userid'], self::isMaster($claims))];
    }

    public function days(array $params = [], array $query = [], array $body = []): array
    {
        $claims = $this->claims($body);
        $userId = (int) ($query['user_id'] ?? 0);
        if ($userId <= 0) {
            throw new HttpException(422, 'user_id is required');
        }
        $visible = self::isMaster($claims)
            ? $this->repo->belongsToCompany($userId, (int) $claims['main_userid'])
            : $this->repo->isStaffMember($userId, (int) $claims['main_userid']);
        if (!$visible) {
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

    /**
     * One day at a glance for every active staff account (never Master User
     * accounts): its summary and the last thing it did. Staff with no activity
     * that day come back with summary null.
     */
    public function overview(array $params = [], array $query = [], array $body = []): array
    {
        $claims = $this->claims($body);
        $mainId = (int) $claims['main_userid'];
        $now = $this->repo->now();
        $date = trim((string) ($query['date'] ?? ''));
        $date = $date === '' ? substr($now, 0, 10) : $this->date($date, 'date');

        $items = [];
        foreach ($this->repo->staff($mainId, false) as $user) {
            $day = StaffActivityBuilder::build($this->repo->events($mainId, (int) $user['user_id'], $date, $date))[0] ?? null;
            $items[] = $user + [
                'summary' => $day['summary'] ?? null,
                'last_event' => $day === null ? null : self::lastEvent($day['events']),
            ];
        }

        return ['date' => $date, 'server_now' => $now, 'items' => $items];
    }

    /**
     * Newest timeline entry that is not an idle marker; a collapsed views group
     * yields its newest view.
     *
     * @param list<array<string, mixed>> $events
     * @return array<string, mixed>|null
     */
    private static function lastEvent(array $events): ?array
    {
        for ($i = count($events) - 1; $i >= 0; $i--) {
            $event = $events[$i];
            if (($event['kind'] ?? '') === 'idle') {
                continue;
            }
            if (($event['kind'] ?? '') === 'views') {
                $items = (array) ($event['items'] ?? []);
                $last = end($items);

                return is_array($last) ? ['kind' => 'view'] + $last : null;
            }

            return $event;
        }

        return null;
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
