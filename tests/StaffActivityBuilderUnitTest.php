<?php

declare(strict_types=1);

require __DIR__ . '/../src/Services/StaffActivityBuilder.php';

use App\Services\StaffActivityBuilder;

function ev(string $at, string $kind, string $page = '', string $action = '', string $refno = '', string $detail = ''): array
{
    return ['at' => $at, 'kind' => $kind, 'page' => $page, 'action' => $action, 'refno' => $refno, 'detail' => $detail];
}

$tests = [
    'active_by_hour_counts_unique_slots' => static function (): bool {
        $s = StaffActivityBuilder::build([
            ev('2026-12-10 08:55:00', 'slot'),
            ev('2026-12-10 09:00:00', 'slot'),
            ev('2026-12-10 09:00:00', 'slot'),
            ev('2026-12-10 09:05:00', 'slot'),
            ev('2026-12-10 14:30:00', 'action', 'Invoice', 'Create', 'R1'),
        ])[0]['summary'];
        return count($s['active_by_hour']) === 24 && $s['active_by_hour'][8] === 5
            && $s['active_by_hour'][9] === 10 && $s['active_by_hour'][14] === 5
            && array_sum($s['active_by_hour']) === $s['active_minutes'];
    },
    'actions_without_slots_count_as_active' => static function (): bool {
        $s = StaffActivityBuilder::build([
            ev('2026-12-10 09:01:00', 'action', 'Invoice', 'Create', 'R1'),
            ev('2026-12-10 09:03:00', 'action', 'Invoice', 'Update', 'R1'),
            ev('2026-12-10 09:07:00', 'call', '', 'outbound', '0917', '60'),
            ev('2026-12-10 13:20:00', 'view', 'Customers', '', 'C-1'),
        ])[0]['summary'];
        return $s['active_minutes'] === 15 && $s['active_by_hour'][9] === 10 && $s['active_by_hour'][13] === 5;
    },
    'empty_input_returns_no_days' => static fn (): bool => StaffActivityBuilder::build([]) === [],
    'gap_of_50_min_is_idle' => static function (): bool {
        $days = StaffActivityBuilder::build([
            ev('2026-12-10 09:00:00', 'page', 'Invoice'),
            ev('2026-12-10 09:50:00', 'action', 'Invoice', 'Create', 'R1'),
        ]);
        return count($days) === 1 && ($days[0]['summary']['idle_gaps'][0]['minutes'] ?? null) === 50;
    },
    'slots_fill_gap' => static function (): bool {
        $events = [ev('2026-12-10 09:00:00', 'page', 'Invoice')];
        for ($m = 5; $m <= 45; $m += 5) {
            $events[] = ev(sprintf('2026-12-10 09:%02d:00', $m), 'slot');
        }
        $events[] = ev('2026-12-10 09:50:00', 'action', 'Invoice', 'Create', 'R1');
        $s = StaffActivityBuilder::build($events)[0]['summary'];
        return $s['idle_gaps'] === [] && $s['active_minutes'] === 55;
    },
    'gap_of_44_min_not_idle' => static function (): bool {
        $days = StaffActivityBuilder::build([
            ev('2026-12-10 09:00:00', 'page', 'Invoice'),
            ev('2026-12-10 09:44:00', 'page', 'Invoice'),
        ]);
        return $days[0]['summary']['idle_gaps'] === [];
    },
    'gap_does_not_cross_midnight' => static function (): bool {
        $days = StaffActivityBuilder::build([
            ev('2026-12-10 23:30:00', 'page', 'Invoice'),
            ev('2026-12-11 00:40:00', 'page', 'Invoice'),
        ]);
        return count($days) === 2
            && $days[0]['date'] === '2026-12-11'
            && $days[0]['summary']['idle_gaps'] === []
            && $days[1]['summary']['idle_gaps'] === [];
    },
    'counts_split' => static function (): bool {
        $s = StaffActivityBuilder::build([
            ev('2026-12-10 09:00:00', 'page', 'A'),
            ev('2026-12-10 09:01:00', 'page', 'B'),
            ev('2026-12-10 09:02:00', 'page', 'C'),
            ev('2026-12-10 09:03:00', 'action', 'A', 'Update', 'R1'),
            ev('2026-12-10 09:04:00', 'action', 'A', 'Delete', 'R2'),
        ])[0]['summary'];
        return $s['page_count'] === 3 && $s['action_count'] === 2;
    },
    'describe_generic' => static fn (): bool => StaffActivityBuilder::describeAction('Invoice', 'Create', '') === 'Created Invoice record'
        && StaffActivityBuilder::describeAction('Invoice', ' update ', 'R1') === 'Updated Invoice record'
        && StaffActivityBuilder::describeAction('Invoice', ' Approve ', 'R1') === 'Approve',
    'views_collapse_per_page' => static function (): bool {
        $events = StaffActivityBuilder::build([
            ev('2026-12-10 09:00:00', 'view', 'Customer Database', '', 'C1', 'q1'),
            ev('2026-12-10 09:01:00', 'view', 'Customer Database', '', 'C2', 'q2'),
            ev('2026-12-10 09:02:00', 'view', 'Customer Database', '', 'C3', 'q3'),
            ev('2026-12-10 09:03:00', 'action', 'Customer Database', 'Update', 'C3'),
        ])[0]['events'];
        return count($events) === 2
            && $events[0]['kind'] === 'views' && $events[0]['count'] === 3
            && $events[0]['to'] === '2026-12-10 09:02:00' && count($events[0]['items']) === 3
            && $events[1]['kind'] === 'action' && $events[1]['label'] === 'Updated Customer Database record';
    },
    'call_counts' => static function (): bool {
        $s = StaffActivityBuilder::build([
            ev('2026-12-10 09:00:00', 'call', '', 'outbound', '0917', '60'),
            ev('2026-12-10 09:10:00', 'call', '', 'inbound', '0918', '70'),
        ])[0]['summary'];
        return $s['call_count'] === 2 && $s['call_seconds'] === 130 && $s['missed_call_count'] === 0;
    },
    'missed_calls_counted_separately' => static function (): bool {
        $day = StaffActivityBuilder::build([
            ev('2026-12-10 09:00:00', 'call', '', 'outbound', '0917', '60'),
            ev('2026-12-10 09:05:00', 'call', '', 'missed', '0918', '15'),
            ev('2026-12-10 09:06:00', 'call', '', 'MISSED', '0919', '0'),
        ])[0];
        $s = $day['summary'];
        return $s['call_count'] === 1 && $s['call_seconds'] === 60 && $s['missed_call_count'] === 2
            && count(array_filter($day['events'], static fn (array $e): bool => $e['kind'] === 'call')) === 3;
    },
    'bare_views_dropped' => static function (): bool {
        $day = StaffActivityBuilder::build([
            ev('2026-12-10 09:00:00', 'view', 'Team'),
            ev('2026-12-10 09:00:01', 'view', 'Team', '', '  ', ' '),
            ev('2026-12-10 09:00:02', 'view', 'Team'),
            ev('2026-12-10 09:00:03', 'view', 'Team', '', 'C-1'),
        ])[0];
        return $day['summary']['view_count'] === 1
            && count($day['events']) === 1
            && $day['events'][0]['kind'] === 'views'
            && $day['events'][0]['count'] === 1;
    },
    'bare_views_still_cover_idle' => static function (): bool {
        $days = StaffActivityBuilder::build([
            ev('2026-12-10 09:00:00', 'page', 'Invoice'),
            ev('2026-12-10 09:40:00', 'view', 'Team'),
            ev('2026-12-10 10:20:00', 'action', 'Invoice', 'Create', 'R1'),
        ]);
        return $days[0]['summary']['idle_gaps'] === [] && $days[0]['summary']['view_count'] === 0;
    },
];

$failed = 0;
foreach ($tests as $name => $test) {
    if (!$test()) {
        $failed++;
        fwrite(STDERR, "FAIL: {$name}\n");
    }
}
$total = count($tests);
if ($failed > 0) {
    fwrite(STDERR, "Staff activity builder: " . ($total - $failed) . "/{$total} passed\n");
    exit(1);
}
echo "Staff activity builder: {$total}/{$total} passed\n";
