<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Automation of the ticket desk: rules, out-of-office auto-replies and the
 * hourly timers (close waiting tickets, archive solved ones, empty the trash,
 * report overdue tickets).
 *
 * Settings come from Feuer_Kontaktform_Support_Desk_Settings. Every step is
 * recorded as a ticket event, so the desk shows what the automation did.
 */
final class Feuer_Kontaktform_Support_Automation
{
    public const CRON_HOOK = 'feuer_kontaktform_desk_automation';

    /** Event type in the ticket history for everything a rule changed. */
    public const EVENT_RULE = 'rule';

    /** Statuses whose tickets the automation never touches. */
    private const FROZEN_STATUSES = ['spam', 'trash'];

    private ?array $settings;

    /** @var callable(string,string,string):bool Sends a plain-text e-mail (to, subject, body). */
    private $send_mail;

    public function __construct(
        private Feuer_Kontaktform_Support_Ticket_Store $store,
        private Feuer_Kontaktform_Support_Ticket_Service $tickets,
        ?callable $send_mail = null,
        ?array $settings = null
    ) {
        $this->settings = $settings;
        $this->send_mail = $send_mail ?? static fn (string $to, string $subject, string $body): bool => (bool) wp_mail($to, $subject, $body);
    }

    public function register(): void
    {
        // Rules run before the notifications (priority 10), so a rule that assigns
        // or re-prioritises a ticket is already visible in the first notice.
        add_action('feuer_kontaktform_ticket_created', [$this, 'on_ticket_created'], 5);
        add_action('feuer_kontaktform_message_added', [$this, 'on_message_added'], 5, 4);
        add_action(self::CRON_HOOK, [$this, 'run_cron']);
    }

    private function settings(): array
    {
        return $this->settings ??= Feuer_Kontaktform_Support_Desk_Settings::get();
    }

    public function on_ticket_created(int $ticket_id): void
    {
        try {
            $this->apply_rules($ticket_id, 'ticket_created');
            $this->maybe_out_of_office($ticket_id, new DateTimeImmutable(current_time('mysql'), wp_timezone()));
        } catch (Throwable $exception) {
            $this->store->log('automation_failed', 'ticket', $ticket_id, ['message' => $exception->getMessage()]);
        }
    }

    public function on_message_added(int $ticket_id, string $direction, int $message_id = 0, array $raw = []): void
    {
        if ($direction !== 'inbound' || ! self::is_follow_up($this->store->get_ticket_messages($ticket_id))) {
            return;
        }
        try {
            $this->apply_rules($ticket_id, 'customer_reply');
        } catch (Throwable $exception) {
            $this->store->log('automation_failed', 'ticket', $ticket_id, ['message' => $exception->getMessage()]);
        }
    }

    /** True when the conversation already had an inbound message before the newest one. */
    public static function is_follow_up(array $messages): bool
    {
        $inbound = array_filter($messages, static fn (array $m): bool => (string) ($m['direction'] ?? '') === 'inbound');
        return count($inbound) > 1;
    }

    /* ------------------------------------------------------------------ */
    /* Rules                                                              */
    /* ------------------------------------------------------------------ */

    /** Text of a ticket field that a rule condition looks at. */
    public static function field_value(array $ticket, string $field): string
    {
        return match ($field) {
            'subject' => (string) ($ticket['subject'] ?? ''),
            'message' => (string) ($ticket['message'] ?? ''),
            'sender_email' => (string) ($ticket['sender_email'] ?? ''),
            'department_id' => (string) (int) ($ticket['department_id'] ?? 0),
            'topic_id' => (string) (int) ($ticket['topic_id'] ?? 0),
            'origin' => (string) ($ticket['origin'] ?? ''),
            default => '',
        };
    }

    public static function condition_matches(array $condition, array $ticket): bool
    {
        $haystack = self::lower(self::field_value($ticket, (string) ($condition['field'] ?? '')));
        $needle = self::lower(trim((string) ($condition['value'] ?? '')));
        if ($needle === '') {
            return false;
        }

        return match ((string) ($condition['operator'] ?? '')) {
            'contains' => str_contains($haystack, $needle),
            'not_contains' => ! str_contains($haystack, $needle),
            'equals' => $haystack === $needle,
            'ends_with' => str_ends_with($haystack, $needle),
            default => false,
        };
    }

    /** Whether a (sanitised) rule applies to a ticket for the given trigger. A rule without conditions always applies. */
    public static function rule_matches(array $rule, array $ticket, string $trigger): bool
    {
        if (empty($rule['enabled']) || (string) ($rule['trigger'] ?? '') !== $trigger) {
            return false;
        }
        $conditions = is_array($rule['conditions'] ?? null) ? $rule['conditions'] : [];
        if ($conditions === []) {
            return true;
        }
        $results = array_map(static fn (array $c): bool => self::condition_matches($c, $ticket), $conditions);

        return ($rule['match'] ?? 'all') === 'any' ? in_array(true, $results, true) : ! in_array(false, $results, true);
    }

    /**
     * Runs the enabled rules for a trigger in their order.
     *
     * @return string[] Names of the rules that were applied.
     */
    public function apply_rules(int $ticket_id, string $trigger): array
    {
        $ticket = $this->store->get_ticket($ticket_id);
        if (! $ticket || in_array((string) ($ticket['status'] ?? ''), self::FROZEN_STATUSES, true)) {
            return [];
        }

        $applied = [];
        foreach ((array) ($this->settings()['rules'] ?? []) as $rule) {
            if (! is_array($rule) || ! self::rule_matches($rule, $ticket, $trigger)) {
                continue;
            }
            $changes = [];
            foreach ((array) $rule['actions'] as $action) {
                $change = $this->apply_action($ticket_id, (array) $action);
                if ($change !== '') {
                    $changes[] = $change;
                }
            }
            $applied[] = (string) $rule['name'];
            $this->store->add_event($ticket_id, 0, self::EVENT_RULE, ['name' => (string) $rule['name'], 'changes' => $changes]);
            $ticket = $this->store->get_ticket($ticket_id) ?? $ticket;
            if (! empty($rule['stop']) || in_array((string) ($ticket['status'] ?? ''), self::FROZEN_STATUSES, true)) {
                break;
            }
        }

        return $applied;
    }

    /** @return string Short German description of the change, or '' when nothing changed. */
    private function apply_action(int $ticket_id, array $action): string
    {
        $value = (string) ($action['value'] ?? '');
        switch ((string) ($action['type'] ?? '')) {
            case 'set_priority':
                return $this->tickets->set_priority($ticket_id, $value, 0)
                    ? 'Priorität: ' . (Feuer_Kontaktform_Support_Desk_Settings::PRIORITY_LABELS[$value] ?? $value)
                    : '';
            case 'assign':
                return $this->store->assign_ticket($ticket_id, (int) $value, 0) ? 'Zugewiesen' : '';
            case 'add_tag':
                $tags = $this->store->get_tags($ticket_id);
                $tags[] = $value;
                return $this->tickets->set_tags($ticket_id, $tags, 0) !== null ? 'Schlagwort: ' . Feuer_Kontaktform_Support_Desk_Settings::normalize_tag($value) : '';
            case 'set_status':
                return in_array($value, ['in_progress', 'resolved', 'spam'], true) && $this->store->update_ticket_workflow($ticket_id, $value, 0, 'automation_rule')
                    ? 'Status: ' . $value
                    : '';
        }

        return '';
    }

    /* ------------------------------------------------------------------ */
    /* Out-of-office auto-reply                                           */
    /* ------------------------------------------------------------------ */

    /**
     * Sends the out-of-office reply when a ticket arrives outside business
     * hours. At most auto_reply_limit_per_day replies per address and day, so
     * two auto-responders can never answer each other endlessly.
     */
    public function maybe_out_of_office(int $ticket_id, DateTimeImmutable $now): bool
    {
        $settings = $this->settings();
        $ooo = (array) ($settings['out_of_office'] ?? []);
        if (empty($ooo['enabled']) || Feuer_Kontaktform_Support_Desk_Settings::is_business_time($now, $settings)) {
            return false;
        }
        $ticket = $this->store->get_ticket($ticket_id);
        $email = sanitize_email((string) ($ticket['sender_email'] ?? ''));
        if (Feuer_Kontaktform_Support_Blocklist::is_blocked($email)) {
            return false;
        }
        if (! $ticket || $email === '' || ! in_array((string) $ticket['status'], ['open', 'in_progress'], true)) {
            return false;
        }

        $limit = (int) ($settings['auto_reply_limit_per_day'] ?? 3);
        $key = 'feuer_kf_ooo_' . md5(strtolower($email) . '|' . $now->format('Y-m-d'));
        $sent = (int) get_transient($key);
        if ($limit <= 0 || $sent >= $limit) {
            $this->store->add_event($ticket_id, 0, 'auto_reply', ['kind' => 'out_of_office', 'skipped' => 'limit']);
            return false;
        }

        $ticket['status_url'] = Feuer_Kontaktform_Support_Status_Page::url($ticket, $settings);
        $subject = Feuer_Kontaktform_Support_Desk_Settings::render((string) $ooo['subject'], $ticket);
        $body = Feuer_Kontaktform_Support_Desk_Settings::render((string) $ooo['body'], $ticket);
        if (! ($this->send_mail)($email, $subject, $body)) {
            $this->store->log('out_of_office_failed', 'ticket', $ticket_id, []);
            return false;
        }

        set_transient($key, $sent + 1, DAY_IN_SECONDS);
        $from = (string) ($this->store->get_settings()['from_email'] ?? '');
        $this->store->add_message($ticket_id, 'outbound', $from, $email, $body, ['source' => 'out_of_office']);
        $this->store->add_event($ticket_id, 0, 'auto_reply', ['kind' => 'out_of_office']);

        return true;
    }

    /* ------------------------------------------------------------------ */
    /* Timers                                                             */
    /* ------------------------------------------------------------------ */

    public function run_cron(): void
    {
        try {
            $result = $this->run_timers(new DateTimeImmutable(current_time('mysql'), wp_timezone()));
            if (array_sum($result) > 0) {
                $this->store->log('automation_timers', 'desk', 0, $result);
            }
        } catch (Throwable $exception) {
            $this->store->log('automation_failed', 'desk', 0, ['message' => $exception->getMessage()]);
        }
    }

    /**
     * @return array{closed:int,archived:int,purged:int,overdue:int} Number of tickets changed per timer.
     */
    public function run_timers(DateTimeImmutable $now): array
    {
        $settings = $this->settings();
        $result = ['closed' => 0, 'archived' => 0, 'purged' => 0, 'overdue' => 0];

        $days = (int) ($settings['auto_close_pending_days'] ?? 0);
        if ($days > 0) {
            foreach ($this->store->find_tickets_for_timer('pending', 'updated_at', self::days_before($now, $days)) as $id) {
                if ($this->store->update_ticket_workflow($id, 'resolved', 0, 'automation_close')) {
                    $result['closed']++;
                }
            }
        }

        $days = (int) ($settings['auto_archive_resolved_days'] ?? 0);
        if ($days > 0) {
            foreach ($this->store->find_tickets_for_timer('resolved', 'resolved_at', self::days_before($now, $days)) as $id) {
                if ($this->store->update_ticket_workflow($id, 'archived', 0, 'automation_archive')) {
                    $result['archived']++;
                }
            }
        }

        $days = (int) ($settings['purge_trash_days'] ?? 0);
        if ($days > 0) {
            foreach ($this->store->find_tickets_for_timer('trash', 'updated_at', self::days_before($now, $days), 50) as $id) {
                if ($this->store->delete_ticket_permanently($id)) {
                    $result['purged']++;
                }
            }
        }

        if (! empty($settings['overdue_alerts'])) {
            $result['overdue'] = $this->report_overdue($now);
        }

        return $result;
    }

    /** Fires feuer_kontaktform_ticket_overdue once per ticket whose first-response deadline has passed. */
    private function report_overdue(DateTimeImmutable $now): int
    {
        $count = 0;
        $before = $now->format('Y-m-d H:i:s');
        foreach (['open', 'in_progress'] as $status) {
            foreach ($this->store->find_tickets_for_timer($status, 'due_at', $before, 100) as $id) {
                $ticket = $this->store->get_ticket($id);
                if (! $ticket || ! empty($ticket['first_response_at'])) {
                    continue;
                }
                $already = array_filter($this->store->get_events($id), static fn (array $e): bool => (string) ($e['type'] ?? '') === 'overdue');
                if ($already !== []) {
                    continue;
                }
                $this->store->add_event($id, 0, 'overdue', ['due_at' => (string) ($ticket['due_at'] ?? '')]);
                do_action('feuer_kontaktform_ticket_overdue', $id);
                $count++;
            }
        }

        return $count;
    }

    private static function days_before(DateTimeImmutable $now, int $days): string
    {
        return $now->modify('-' . $days . ' days')->format('Y-m-d H:i:s');
    }

    private static function lower(string $value): string
    {
        return function_exists('mb_strtolower') ? mb_strtolower($value) : strtolower($value);
    }

    public static function schedule(): void
    {
        if (function_exists('wp_next_scheduled') && ! wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time() + 5 * MINUTE_IN_SECONDS, 'hourly', self::CRON_HOOK);
        }
    }

    public static function unschedule(): void
    {
        wp_clear_scheduled_hook(self::CRON_HOOK);
    }
}
