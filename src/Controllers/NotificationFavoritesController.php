<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Repositories\NotificationFavoritesRepository;
use App\Support\Exceptions\HttpException;

/**
 * The signed-in user's saved bell searches (favourite chips). A favourite is
 * {id, name, filter: {types: string[], staff: [{id, name}], text, date}} where
 * date is null, {preset: today|yesterday|last7|thisMonth} or {from, to}.
 */
final class NotificationFavoritesController
{
    public const MAX_FAVORITES = 5;
    private const DATE_PRESETS = ['today', 'yesterday', 'last7', 'thisMonth'];

    public function __construct(private readonly NotificationFavoritesRepository $repo)
    {
    }

    public function index(array $params = [], array $query = [], array $body = []): array
    {
        [$mainId, $userId] = self::identity($body);

        return ['data' => $this->repo->get($mainId, $userId)];
    }

    /** Company accounts the bell can search by (staff suggestions). */
    public function people(array $params = [], array $query = [], array $body = []): array
    {
        [$mainId] = self::identity($body);

        return ['data' => $this->repo->people($mainId)];
    }

    public function update(array $params = [], array $query = [], array $body = []): array
    {
        [$mainId, $userId] = self::identity($body);
        $favorites = self::validate($body['favorites'] ?? null);
        $this->repo->save($mainId, $userId, $favorites);

        return ['data' => $favorites];
    }

    /** @return list<array<string, mixed>> */
    public static function validate(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new HttpException(422, 'favorites must be a list');
        }
        if (count($value) > self::MAX_FAVORITES) {
            throw new HttpException(422, 'You can keep up to ' . self::MAX_FAVORITES . ' favourites.');
        }

        $out = [];
        $ids = [];
        foreach ($value as $favorite) {
            if (!is_array($favorite) || !is_array($favorite['filter'] ?? null)) {
                throw new HttpException(422, 'Each favourite needs a filter');
            }
            $id = self::text($favorite['id'] ?? '', 40);
            $name = self::text($favorite['name'] ?? '', 80);
            if ($id === '' || $name === '' || isset($ids[$id])) {
                throw new HttpException(422, 'Each favourite needs a unique id and a name');
            }
            $ids[$id] = true;
            $filter = $favorite['filter'];

            $types = [];
            foreach (array_slice(array_values((array) ($filter['types'] ?? [])), 0, 20) as $type) {
                $type = trim((string) $type);
                if (preg_match('/^[a-z0-9_]{1,64}$/', $type) === 1) {
                    $types[] = $type;
                }
            }
            $staff = [];
            foreach (array_slice(array_values((array) ($filter['staff'] ?? [])), 0, 20) as $person) {
                $personId = self::text(is_array($person) ? ($person['id'] ?? '') : '', 20);
                $personName = self::text(is_array($person) ? ($person['name'] ?? '') : '', 80);
                if ($personId !== '' && $personName !== '') {
                    $staff[] = ['id' => $personId, 'name' => $personName];
                }
            }
            $text = self::text($filter['text'] ?? '', 100);
            $date = self::date($filter['date'] ?? null);
            if ($types === [] && $staff === [] && $text === '' && $date === null) {
                throw new HttpException(422, 'A favourite needs at least one filter');
            }

            $out[] = [
                'id' => $id,
                'name' => $name,
                'filter' => ['types' => array_values(array_unique($types)), 'staff' => $staff, 'text' => $text, 'date' => $date],
            ];
        }

        return $out;
    }

    /** @return array{preset: string}|array{from: string, to: string}|null */
    private static function date(mixed $value): ?array
    {
        if ($value === null || $value === '' || $value === []) {
            return null;
        }
        if (!is_array($value)) {
            throw new HttpException(422, 'Invalid favourite date');
        }
        if (isset($value['preset'])) {
            if (!in_array($value['preset'], self::DATE_PRESETS, true)) {
                throw new HttpException(422, 'Invalid favourite date');
            }

            return ['preset' => (string) $value['preset']];
        }
        $from = (string) ($value['from'] ?? '');
        $to = (string) ($value['to'] ?? '');
        foreach ([$from, $to] as $day) {
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);
            if ($parsed === false || $parsed->format('Y-m-d') !== $day) {
                throw new HttpException(422, 'Invalid favourite date');
            }
        }

        return $from <= $to ? ['from' => $from, 'to' => $to] : ['from' => $to, 'to' => $from];
    }

    private static function text(mixed $value, int $max): string
    {
        $value = trim(preg_replace('/\s+/u', ' ', (string) $value) ?? '');

        return self::utf8Cut($value, $max);
    }

    /** Prod has no mbstring: cut by characters with preg. */
    private static function utf8Cut(string $value, int $max): string
    {
        return preg_match('/^.{0,' . $max . '}/su', $value, $match) === 1 ? $match[0] : substr($value, 0, $max);
    }

    /** @return array{0: int, 1: int} */
    private static function identity(array $body): array
    {
        $claims = (array) ($body['__auth_claims'] ?? []);
        $mainId = (int) ($claims['main_userid'] ?? 0);
        $userId = (int) ($claims['sub'] ?? 0);
        if ($mainId <= 0 || $userId <= 0) {
            throw new HttpException(401, 'Invalid session');
        }

        return [$mainId, $userId];
    }
}
