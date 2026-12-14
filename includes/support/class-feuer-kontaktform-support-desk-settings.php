<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Settings of the ticket desk: SLA targets, business hours, automation timers,
 * canned responses and rules. Stored in a separate option so the legacy
 * settings array does not change shape.
 *
 * All methods are static and free of side effects except get()/save(), which
 * read and write the option.
 */
final class Feuer_Kontaktform_Support_Desk_Settings
{
    public const OPTION = 'feuer_kontaktform_desk_settings';

    public const PRIORITIES = ['low', 'normal', 'high', 'urgent'];

    public const PRIORITY_LABELS = [
        'low' => 'Niedrig',
        'normal' => 'Normal',
        'high' => 'Hoch',
        'urgent' => 'Dringend',
    ];

    /** Rule triggers, condition fields and action types understood by the automation. */
    public const RULE_TRIGGERS = ['ticket_created', 'customer_reply'];
    public const RULE_FIELDS = ['subject', 'message', 'sender_email', 'department_id', 'topic_id', 'origin'];
    public const RULE_OPERATORS = ['contains', 'not_contains', 'equals', 'ends_with'];
    public const RULE_ACTIONS = ['set_priority', 'assign', 'add_tag', 'set_status'];

    public static function defaults(): array
    {
        return [
            'sla_hours' => ['urgent' => 2, 'high' => 8, 'normal' => 24, 'low' => 72],
            'business_hours' => [
                'enabled' => false,
                'days' => [1, 2, 3, 4, 5],
                'start' => '08:00',
                'end' => '16:00',
            ],
            'holidays' => [],
            'out_of_office' => [
                'enabled' => false,
                'subject' => 'Ihre Anfrage {ticket_code} ist eingegangen',
                'body' => "Guten Tag {name},\n\nvielen Dank für Ihre Nachricht. Sie erreicht uns außerhalb unserer Bürozeiten. Wir melden uns am nächsten Arbeitstag bei Ihnen.\n\nIhre Anfrage hat die Nummer {ticket_code}.\n\nMit freundlichen Grüßen\n{site_name}",
            ],
            'auto_close_pending_days' => 7,
            'auto_archive_resolved_days' => 30,
            'purge_trash_days' => 30,
            'auto_reply_limit_per_day' => 3,
            'canned_responses' => [],
            'rules' => [],
            'overdue_alerts' => true,
            'status_page' => [
                'enabled' => false,
                'page_id' => 0,
                'allow_reply' => true,
            ],
        ];
    }

    public static function get(): array
    {
        $stored = get_option(self::OPTION, []);
        return self::sanitize(is_array($stored) ? $stored : []);
    }

    public static function save(array $settings): array
    {
        $clean = self::sanitize($settings);
        update_option(self::OPTION, $clean, false);
        return $clean;
    }

    /** Normalises any input (stored option or REST payload) into the full settings shape. */
    public static function sanitize(array $input): array
    {
        $defaults = self::defaults();
        $out = $defaults;

        $sla = is_array($input['sla_hours'] ?? null) ? $input['sla_hours'] : [];
        foreach (self::PRIORITIES as $priority) {
            if (isset($sla[$priority])) {
                $out['sla_hours'][$priority] = max(0, min(2000, (int) $sla[$priority]));
            }
        }

        $hours = is_array($input['business_hours'] ?? null) ? $input['business_hours'] : [];
        $out['business_hours']['enabled'] = ! empty($hours['enabled']);
        if (isset($hours['days']) && is_array($hours['days'])) {
            $days = array_values(array_unique(array_filter(array_map('intval', $hours['days']), static fn (int $d): bool => $d >= 1 && $d <= 7)));
            sort($days);
            $out['business_hours']['days'] = $days;
        }
        foreach (['start', 'end'] as $key) {
            $value = (string) ($hours[$key] ?? '');
            if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value)) {
                $out['business_hours'][$key] = $value;
            }
        }
        if ($out['business_hours']['start'] >= $out['business_hours']['end'] || $out['business_hours']['days'] === []) {
            $out['business_hours']['enabled'] = false;
        }

        $holidays = is_array($input['holidays'] ?? null) ? $input['holidays'] : [];
        $out['holidays'] = array_values(array_unique(array_filter(
            array_map(static fn ($d): string => trim((string) $d), $holidays),
            static fn (string $d): bool => (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)
        )));
        sort($out['holidays']);
        $out['holidays'] = array_slice($out['holidays'], 0, 100);

        $ooo = is_array($input['out_of_office'] ?? null) ? $input['out_of_office'] : [];
        $out['out_of_office']['enabled'] = ! empty($ooo['enabled']);
        if (isset($ooo['subject']) && trim((string) $ooo['subject']) !== '') {
            $out['out_of_office']['subject'] = sanitize_text_field((string) $ooo['subject']);
        }
        if (isset($ooo['body']) && trim((string) $ooo['body']) !== '') {
            $out['out_of_office']['body'] = sanitize_textarea_field((string) $ooo['body']);
        }

        foreach (['auto_close_pending_days' => 365, 'auto_archive_resolved_days' => 3650, 'purge_trash_days' => 3650, 'auto_reply_limit_per_day' => 50] as $key => $max) {
            if (isset($input[$key])) {
                $out[$key] = max(0, min($max, (int) $input[$key]));
            }
        }

        $out['overdue_alerts'] = array_key_exists('overdue_alerts', $input) ? ! empty($input['overdue_alerts']) : $defaults['overdue_alerts'];

        $status = is_array($input['status_page'] ?? null) ? $input['status_page'] : [];
        $out['status_page'] = [
            'enabled' => ! empty($status['enabled']),
            'page_id' => max(0, (int) ($status['page_id'] ?? 0)),
            'allow_reply' => ! array_key_exists('allow_reply', $status) || ! empty($status['allow_reply']),
        ];

        $out['canned_responses'] = [];
        foreach (array_slice(is_array($input['canned_responses'] ?? null) ? $input['canned_responses'] : [], 0, 100) as $item) {
            if (! is_array($item)) {
                continue;
            }
            $title = sanitize_text_field((string) ($item['title'] ?? ''));
            $body = sanitize_textarea_field((string) ($item['body'] ?? ''));
            if ($title === '' || $body === '') {
                continue;
            }
            $out['canned_responses'][] = ['id' => self::item_id($item), 'title' => $title, 'body' => $body];
        }

        $out['rules'] = [];
        foreach (array_slice(is_array($input['rules'] ?? null) ? $input['rules'] : [], 0, 50) as $rule) {
            $clean = is_array($rule) ? self::sanitize_rule($rule) : null;
            if ($clean) {
                $out['rules'][] = $clean;
            }
        }

        return $out;
    }

    private static function sanitize_rule(array $rule): ?array
    {
        $trigger = (string) ($rule['trigger'] ?? '');
        if (! in_array($trigger, self::RULE_TRIGGERS, true)) {
            return null;
        }

        $conditions = [];
        foreach (array_slice(is_array($rule['conditions'] ?? null) ? $rule['conditions'] : [], 0, 10) as $c) {
            if (! is_array($c) || ! in_array($c['field'] ?? '', self::RULE_FIELDS, true) || ! in_array($c['operator'] ?? '', self::RULE_OPERATORS, true)) {
                continue;
            }
            $value = sanitize_text_field((string) ($c['value'] ?? ''));
            if ($value === '') {
                continue;
            }
            $conditions[] = ['field' => (string) $c['field'], 'operator' => (string) $c['operator'], 'value' => $value];
        }

        $actions = [];
        foreach (array_slice(is_array($rule['actions'] ?? null) ? $rule['actions'] : [], 0, 10) as $a) {
            if (! is_array($a) || ! in_array($a['type'] ?? '', self::RULE_ACTIONS, true)) {
                continue;
            }
            $value = sanitize_text_field((string) ($a['value'] ?? ''));
            $valid = match ((string) $a['type']) {
                'set_priority' => in_array($value, self::PRIORITIES, true),
                'assign' => ctype_digit($value),
                'add_tag' => self::normalize_tag($value) !== '',
                'set_status' => in_array($value, ['in_progress', 'resolved', 'spam'], true),
                default => false,
            };
            if ($valid) {
                $actions[] = ['type' => (string) $a['type'], 'value' => $value];
            }
        }
        if ($actions === []) {
            return null;
        }

        return [
            'id' => self::item_id($rule),
            'name' => sanitize_text_field((string) ($rule['name'] ?? '')) ?: 'Regel',
            'enabled' => ! array_key_exists('enabled', $rule) || ! empty($rule['enabled']),
            'trigger' => $trigger,
            'match' => ($rule['match'] ?? 'all') === 'any' ? 'any' : 'all',
            'conditions' => $conditions,
            'actions' => $actions,
            'stop' => ! empty($rule['stop']),
        ];
    }

    private static function item_id(array $item): string
    {
        $id = preg_replace('/[^a-z0-9_-]/', '', strtolower((string) ($item['id'] ?? '')));
        return $id !== '' ? substr($id, 0, 40) : substr(md5(wp_json_encode($item) . microtime()), 0, 12);
    }

    public static function normalize_priority(string $priority): string
    {
        return in_array($priority, self::PRIORITIES, true) ? $priority : 'normal';
    }

    /** Lower-case, trimmed, at most 40 characters of letters, digits, spaces and hyphens. */
    public static function normalize_tag(string $tag): string
    {
        $tag = trim(strip_tags($tag));
        $tag = function_exists('mb_strtolower') ? mb_strtolower($tag) : strtolower($tag);
        $tag = (string) preg_replace('/[^\p{L}\p{N} _-]+/u', '', $tag);
        $tag = trim((string) preg_replace('/\s+/', ' ', $tag));
        return function_exists('mb_substr') ? mb_substr($tag, 0, 40) : substr($tag, 0, 40);
    }

    /** @return string[] */
    public static function normalize_tags(array $tags): array
    {
        $out = [];
        foreach ($tags as $tag) {
            $clean = self::normalize_tag((string) $tag);
            if ($clean !== '' && ! in_array($clean, $out, true)) {
                $out[] = $clean;
            }
        }
        sort($out);
        return array_slice($out, 0, 12);
    }

    /** Whether the given moment lies inside business hours. Always true when business hours are off. */
    public static function is_business_time(DateTimeImmutable $moment, array $settings): bool
    {
        $hours = $settings['business_hours'] ?? [];
        if (empty($hours['enabled'])) {
            return true;
        }
        if (! self::is_business_day($moment, $settings)) {
            return false;
        }
        $time = $moment->format('H:i');
        return $time >= (string) $hours['start'] && $time < (string) $hours['end'];
    }

    private static function is_business_day(DateTimeImmutable $day, array $settings): bool
    {
        $days = $settings['business_hours']['days'] ?? [];
        return in_array((int) $day->format('N'), $days, true)
            && ! in_array($day->format('Y-m-d'), $settings['holidays'] ?? [], true);
    }

    /**
     * Due date for the first response. With business hours on, only time inside
     * business hours counts. Returns null when the SLA for the priority is 0 (off).
     */
    public static function due_at(string $priority, DateTimeImmutable $from, array $settings): ?DateTimeImmutable
    {
        $hours = (int) ($settings['sla_hours'][self::normalize_priority($priority)] ?? 0);
        if ($hours <= 0) {
            return null;
        }
        $business = $settings['business_hours'] ?? [];
        if (empty($business['enabled'])) {
            return $from->modify('+' . $hours . ' hours');
        }

        $remaining = $hours * 60;
        $cursor = $from;
        for ($guard = 0; $guard < 800 && $remaining > 0; $guard++) {
            $day_start = $cursor->setTime(...array_map('intval', explode(':', (string) $business['start'])));
            $day_end = $cursor->setTime(...array_map('intval', explode(':', (string) $business['end'])));
            if (! self::is_business_day($cursor, $settings) || $cursor >= $day_end) {
                $cursor = $cursor->modify('+1 day')->setTime(0, 0);
                continue;
            }
            if ($cursor < $day_start) {
                $cursor = $day_start;
            }
            $available = intdiv($day_end->getTimestamp() - $cursor->getTimestamp(), 60);
            if ($available >= $remaining) {
                return $cursor->modify('+' . $remaining . ' minutes');
            }
            $remaining -= $available;
            $cursor = $cursor->modify('+1 day')->setTime(0, 0);
        }

        return $cursor;
    }

    /** Replaces {macros} in out-of-office and canned texts. */
    public static function render(string $template, array $ticket): string
    {
        return strtr($template, [
            '{ticket_code}' => (string) ($ticket['ticket_code'] ?? ''),
            '{name}' => (string) ($ticket['sender_name'] ?? ''),
            '{email}' => (string) ($ticket['sender_email'] ?? ''),
            '{subject}' => (string) ($ticket['subject'] ?? ''),
            '{department}' => (string) ($ticket['department_name'] ?? ''),
            '{site_name}' => function_exists('get_bloginfo') ? (string) get_bloginfo('name') : '',
            '{status_url}' => (string) ($ticket['status_url'] ?? ''),
        ]);
    }
}
