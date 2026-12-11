<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Turns a flat list of staff events into per-day summaries and timelines
 * for the Staff Activity report (case 193). Pure: no database access.
 *
 * Event: {at 'Y-m-d H:i:s', kind page|print|view|action|call|slot,
 *         page, action, refno, detail}. A call keeps its direction in
 * `action`, the number in `refno` and the duration (seconds) in `detail`.
 * `call_count`/`call_seconds` cover connected (inbound/outbound) calls only;
 * missed calls are counted in `missed_call_count`.
 */
final class StaffActivityBuilder
{
    public const IDLE_THRESHOLD_MINUTES = 45;
    public const SLOT_MINUTES = 5;
    public const MAX_IDLE_GAPS = 3;

    private const FORMAT = 'Y-m-d H:i:s';

    /**
     * @param list<array<string, mixed>> $events
     * @return list<array{date: string, summary: array<string, mixed>, events: list<array<string, mixed>>}>
     */
    public static function build(array $events): array
    {
        $byDate = [];
        foreach ($events as $event) {
            $at = (string) ($event['at'] ?? '');
            if (strtotime($at) === false || strlen($at) < 10) {
                continue;
            }
            $byDate[substr($at, 0, 10)][] = $event;
        }
        krsort($byDate);

        $days = [];
        foreach ($byDate as $date => $dayEvents) {
            $days[] = self::buildDay((string) $date, $dayEvents);
        }

        return $days;
    }

    /** Read markers (opening a chat or list), named as what the staff member did. */
    private const READ_LABELS = [
        'update customers incident reports read' => 'Read incident reports',
        'update incident reports read all' => 'Read all incident reports',
        'update sales report conversations read all' => 'Read all call reports',
        'call playbook subjects read' => 'Read playbook subject',
    ];

    public static function describeAction(string $page, string $action, string $refno): string
    {
        $action = trim($action);
        $page = trim($page);
        $readLabel = self::READ_LABELS[strtolower($action)] ?? null;
        if ($readLabel !== null) {
            return $readLabel;
        }
        $past = ['create' => 'Created', 'update' => 'Updated', 'delete' => 'Deleted'][strtolower($action)] ?? null;
        if ($past !== null) {
            return $page === '' ? "{$past} record" : "{$past} {$page} record";
        }

        return $action;
    }

    /**
     * @param list<array<string, mixed>> $dayEvents
     * @return array{date: string, summary: array<string, mixed>, events: list<array<string, mixed>>}
     */
    private static function buildDay(string $date, array $dayEvents): array
    {
        usort($dayEvents, static fn (array $a, array $b): int => strcmp((string) $a['at'], (string) $b['at']));

        $counts = ['page' => 0, 'view' => 0, 'action' => 0, 'call' => 0, 'print' => 0];
        $callSeconds = 0;
        $missedCalls = 0;
        // 5-minute blocks with any activity: keyboard/mouse slots or any recorded event.
        $activeBlocks = [];
        $points = [];
        $timeline = [];

        foreach ($dayEvents as $event) {
            $at = (string) $event['at'];
            $kind = (string) ($event['kind'] ?? '');
            if ($kind === 'slot') {
                $activeBlocks[intdiv(strtotime($at), self::SLOT_MINUTES * 60)] = true;
                $points[] = strtotime($at);
                $end = strtotime($at) + self::SLOT_MINUTES * 60;
                if (date('Y-m-d', $end) === $date) {
                    $points[] = $end;
                }
                continue;
            }

            $points[] = strtotime($at);
            $activeBlocks[intdiv(strtotime($at), self::SLOT_MINUTES * 60)] = true;
            if ($kind === 'view' && trim((string) ($event['refno'] ?? '')) === '' && trim((string) ($event['detail'] ?? '')) === '') {
                // Background page load (no record, no search): proves activity but is not shown or counted.
                continue;
            }
            if ($kind === 'call' && strtolower(trim((string) ($event['action'] ?? ''))) === 'missed') {
                $missedCalls++;
            } elseif (isset($counts[$kind])) {
                $counts[$kind]++;
                if ($kind === 'call') {
                    $callSeconds += (int) ($event['detail'] ?? 0);
                }
            }
            if ($kind === 'action') {
                $event['label'] = self::describeAction(
                    (string) ($event['page'] ?? ''),
                    (string) ($event['action'] ?? ''),
                    (string) ($event['refno'] ?? '')
                );
            }
            $timeline[] = $event;
        }

        sort($points);
        $activeByHour = array_fill(0, 24, 0);
        foreach (array_keys($activeBlocks) as $block) {
            $activeByHour[(int) date('G', $block * self::SLOT_MINUTES * 60)] += self::SLOT_MINUTES;
        }
        $gaps = [];
        $idleEvents = [];
        for ($i = 1, $n = count($points); $i < $n; $i++) {
            $seconds = $points[$i] - $points[$i - 1];
            if ($seconds >= self::IDLE_THRESHOLD_MINUTES * 60) {
                $from = date(self::FORMAT, $points[$i - 1]);
                $to = date(self::FORMAT, $points[$i]);
                $minutes = intdiv($seconds, 60);
                $gaps[] = ['from' => $from, 'to' => $to, 'minutes' => $minutes];
                $idleEvents[] = ['at' => $from, 'kind' => 'idle', 'minutes' => $minutes, 'to' => $to];
            }
        }

        // Stable merge: idle markers sit after real events sharing their start time.
        $merged = [];
        $ei = 0;
        $ii = 0;
        while ($ei < count($timeline) || $ii < count($idleEvents)) {
            $takeEvent = $ii >= count($idleEvents)
                || ($ei < count($timeline) && strcmp((string) $timeline[$ei]['at'], (string) $idleEvents[$ii]['at']) <= 0);
            $merged[] = $takeEvent ? $timeline[$ei++] : $idleEvents[$ii++];
        }

        usort($gaps, static fn (array $a, array $b): int => $b['minutes'] <=> $a['minutes']);

        return [
            'date' => $date,
            'summary' => [
                'first_at' => $points === [] ? null : date(self::FORMAT, $points[0]),
                'last_at' => $points === [] ? null : date(self::FORMAT, $points[count($points) - 1]),
                'active_minutes' => count($activeBlocks) * self::SLOT_MINUTES,
                // Active minutes in each hour 0-23 (5-minute blocks with any activity).
                'active_by_hour' => $activeByHour,
                'page_count' => $counts['page'],
                'view_count' => $counts['view'],
                'action_count' => $counts['action'],
                'call_count' => $counts['call'],
                'call_seconds' => $callSeconds,
                'missed_call_count' => $missedCalls,
                'print_count' => $counts['print'],
                'idle_gaps' => array_slice($gaps, 0, self::MAX_IDLE_GAPS),
            ],
            'events' => self::collapseViews($merged),
        ];
    }

    /**
     * @param list<array<string, mixed>> $events
     * @return list<array<string, mixed>>
     */
    private static function collapseViews(array $events): array
    {
        $out = [];
        foreach ($events as $event) {
            if (($event['kind'] ?? '') !== 'view') {
                $out[] = $event;
                continue;
            }
            $last = count($out) - 1;
            if ($last >= 0 && $out[$last]['kind'] === 'views' && $out[$last]['page'] === $event['page']) {
                $out[$last]['items'][] = $event;
                $out[$last]['count']++;
                $out[$last]['to'] = $event['at'];
                continue;
            }
            $out[] = [
                'at' => $event['at'],
                'kind' => 'views',
                'page' => $event['page'] ?? '',
                'to' => $event['at'],
                'count' => 1,
                'items' => [$event],
            ];
        }

        return $out;
    }
}
