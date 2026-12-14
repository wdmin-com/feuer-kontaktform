<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Figures for the "Übersicht" dashboard, computed from plain ticket rows so the
 * logic is testable without a database.
 */
final class Feuer_Kontaktform_Support_Reports
{
    public const ORIGIN_LABELS = [
        'web_form' => 'Kontaktformular',
        'email' => 'E-Mail',
        'direct_email' => 'E-Mail',
        'inbound_email' => 'E-Mail',
        'telegram' => 'Telegram',
        'admin' => 'Manuell',
    ];

    /**
     * @param array<int,array> $rows Rows from report_rows(): created or solved in the range.
     * @return array{kpis:array,series:array,by_department:array,by_assignee:array,by_origin:array,by_priority:array}
     */
    public static function build(array $rows, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $from_s = $from->format('Y-m-d H:i:s');
        $to_s = $to->format('Y-m-d H:i:s');
        $in = static fn (?string $date): bool => $date !== null && $date !== '' && $date >= $from_s && $date <= $to_s;

        $series = [];
        for ($day = $from->setTime(0, 0); $day <= $to; $day = $day->modify('+1 day')) {
            $series[$day->format('Y-m-d')] = ['date' => $day->format('Y-m-d'), 'created' => 0, 'resolved' => 0];
        }

        $created = 0;
        $resolved = 0;
        $response_minutes = [];
        $sla_total = 0;
        $sla_met = 0;
        $departments = [];
        $assignees = [];
        $origins = [];
        $priorities = [];

        foreach ($rows as $row) {
            $created_at = (string) ($row['created_at'] ?? '');
            $resolved_at = (string) ($row['resolved_at'] ?? '');
            $first = (string) ($row['first_response_at'] ?? '');
            $due = (string) ($row['due_at'] ?? '');

            if ($in($resolved_at)) {
                $resolved++;
                $key = substr($resolved_at, 0, 10);
                if (isset($series[$key])) {
                    $series[$key]['resolved']++;
                }
                $name = trim((string) ($row['assigned_user_name'] ?? ''));
                $assignee = $name !== '' ? $name : 'Nicht zugewiesen';
                $assignees[$assignee] ??= ['name' => $assignee, 'created' => 0, 'resolved' => 0];
                $assignees[$assignee]['resolved']++;
            }

            if (! $in($created_at)) {
                continue;
            }
            $created++;
            $key = substr($created_at, 0, 10);
            if (isset($series[$key])) {
                $series[$key]['created']++;
            }

            $department = trim((string) ($row['department_name'] ?? '')) ?: 'Ohne Abteilung';
            $departments[$department] ??= ['name' => $department, 'created' => 0, 'open' => 0];
            $departments[$department]['created']++;
            if (in_array((string) ($row['status'] ?? ''), ['open', 'in_progress', 'pending', 'quarantined'], true)) {
                $departments[$department]['open']++;
            }

            $name = trim((string) ($row['assigned_user_name'] ?? ''));
            $assignee = $name !== '' ? $name : 'Nicht zugewiesen';
            $assignees[$assignee] ??= ['name' => $assignee, 'created' => 0, 'resolved' => 0];
            $assignees[$assignee]['created']++;

            $origin = self::ORIGIN_LABELS[(string) ($row['origin'] ?? '')] ?? 'Sonstige';
            $origins[$origin] = ($origins[$origin] ?? 0) + 1;

            $priority = Feuer_Kontaktform_Support_Desk_Settings::normalize_priority((string) ($row['priority'] ?? 'normal'));
            $priorities[$priority] = ($priorities[$priority] ?? 0) + 1;

            if ($first !== '') {
                $minutes = (int) round((strtotime($first) - strtotime($created_at)) / 60);
                $response_minutes[] = max(0, $minutes);
            }
            // A deadline counts once it is met or over: an open request whose
            // deadline is still ahead is neither kept nor missed yet.
            if ($due !== '' && ($first !== '' || $due <= $to_s)) {
                $sla_total++;
                if ($first !== '' && $first <= $due) {
                    $sla_met++;
                }
            }
        }

        $sort = static function (array $items, string $by): array {
            $items = array_values($items);
            usort($items, static fn (array $a, array $b): int => [$b[$by], $a['name']] <=> [$a[$by], $b['name']]);
            return $items;
        };
        arsort($origins);

        return [
            'kpis' => [
                'created' => $created,
                'resolved' => $resolved,
                'first_response_median_minutes' => self::median($response_minutes),
                'answered' => count($response_minutes),
                'sla_total' => $sla_total,
                'sla_met' => $sla_met,
                'sla_percent' => $sla_total > 0 ? (int) round($sla_met * 100 / $sla_total) : null,
            ],
            'series' => array_values($series),
            'by_department' => $sort($departments, 'created'),
            'by_assignee' => $sort($assignees, 'resolved'),
            'by_origin' => array_map(static fn (string $name, int $count): array => ['name' => $name, 'count' => $count], array_keys($origins), array_values($origins)),
            'by_priority' => array_map(
                static fn (string $key): array => ['key' => $key, 'name' => Feuer_Kontaktform_Support_Desk_Settings::PRIORITY_LABELS[$key], 'count' => (int) ($priorities[$key] ?? 0)],
                array_reverse(Feuer_Kontaktform_Support_Desk_Settings::PRIORITIES)
            ),
        ];
    }

    /** @param int[] $values */
    public static function median(array $values): ?int
    {
        if ($values === []) {
            return null;
        }
        sort($values);
        $count = count($values);
        $middle = intdiv($count, 2);
        return $count % 2 === 1 ? $values[$middle] : (int) round(($values[$middle - 1] + $values[$middle]) / 2);
    }
}
