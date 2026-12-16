<?php

declare(strict_types=1);

/** In-memory ticket store implementing the same contract as Feuer_Kontaktform_Support_DB. */
final class Feuer_Test_In_Memory_Store implements Feuer_Kontaktform_Support_Ticket_Store
{
    public array $settings = ['role_access' => [], 'from_email' => 'feuerwehr@example.org'];
    /** @var array<int,array> */
    public array $tickets = [];
    public array $messages = [];
    public array $notes = [];
    public array $logs = [];
    public array $workflow_calls = [];
    public array $last_query = [];
    public array $events = [];
    public array $tags = [];
    public array $attachments = [];

    public function add_ticket(array $ticket): array
    {
        $id = (int) ($ticket['id'] ?? count($this->tickets) + 1);
        $this->tickets[$id] = $ticket + [
            'id' => $id,
            'ticket_code' => sprintf('%08d', 10000000 + $id),
            'origin' => 'web_form',
            'subject' => '',
            'status' => 'open',
            'department_id' => 1,
            'department_name' => 'Jugendfeuerwehr',
            'topic_id' => 2,
            'topic_title' => 'Mitmachen',
            'sender_name' => 'Anna Beispiel',
            'sender_email' => 'anna@example.org',
            'sender_phone' => '',
            'assigned_user_id' => 0,
            'delivery_status' => 'accepted',
            'message' => 'Hallo',
            'fields' => [],
            'ip_address' => '203.0.113.9',
            'user_agent' => 'Test',
            'access_token_hash' => 'secret',
            'priority' => 'normal',
            'held_status' => '',
            'first_response_at' => null,
            'due_at' => null,
            'created_at' => '2026-12-01 10:00:00',
            'updated_at' => '2026-12-01 10:00:00',
        ];

        return $this->tickets[$id];
    }

    public function get_settings(): array
    {
        return $this->settings;
    }

    public array $departments = [['id' => 1, 'name' => 'Jugendfeuerwehr', 'slug' => 'jugendfeuerwehr', 'email' => 'jugend@example.org', 'is_active' => 1]];
    public array $topics = [['id' => 2, 'department_id' => 1, 'title' => 'Mitmachen', 'is_active' => 1]];

    public function get_departments(bool $active_only = false): array
    {
        return array_values(array_filter($this->departments, static fn (array $d): bool => ! $active_only || ! empty($d['is_active'])));
    }

    public function get_topics(int $department_id = 0, bool $active_only = false): array
    {
        return array_values(array_filter(
            $this->topics,
            static fn (array $t): bool => ($department_id === 0 || (int) $t['department_id'] === $department_id) && (! $active_only || ! empty($t['is_active']))
        ));
    }

    public function get_ticket(int $id): ?array
    {
        return $this->tickets[$id] ?? null;
    }

    public function query_tickets(array $args): array
    {
        $this->last_query = $args;
        $view = (string) ($args['view'] ?? 'active');
        $items = array_values(array_filter(
            $this->tickets,
            static fn (array $t): bool => $view === 'active'
                ? ! in_array($t['status'], ['spam', 'trash', 'archived'], true)
                : $t['status'] === $view
        ));
        $per_page = (int) ($args['per_page'] ?? 50);
        $page = (int) ($args['page'] ?? 1);

        return ['items' => array_slice($items, ($page - 1) * $per_page, $per_page), 'total' => count($items)];
    }

    public function count_tickets_by_view(string $view): int
    {
        return $this->query_tickets(['view' => $view, 'per_page' => 500])['total'];
    }

    public function get_ticket_messages(int $ticket_id): array
    {
        return $this->messages[$ticket_id] ?? [];
    }

    public function get_ticket_notes(int $ticket_id): array
    {
        return $this->notes[$ticket_id] ?? [];
    }

    public function add_ticket_note(int $ticket_id, int $actor_id, string $body): bool
    {
        if (! isset($this->tickets[$ticket_id]) || trim($body) === '') {
            return false;
        }
        $this->notes[$ticket_id][] = ['id' => count($this->notes[$ticket_id] ?? []) + 1, 'actor_id' => $actor_id, 'actor_name' => 'Erika Muster', 'body' => $body, 'created_at' => '2026-12-02 09:00:00'];
        return true;
    }

    public function assign_ticket(int $ticket_id, int $user_id, int $actor_id): bool
    {
        if (! isset($this->tickets[$ticket_id])) {
            return false;
        }
        $this->tickets[$ticket_id]['assigned_user_id'] = $user_id;
        $this->tickets[$ticket_id]['assigned_user_name'] = $user_id === 8 ? 'Max Wehr' : '';
        return true;
    }

    public function update_ticket_workflow(int $ticket_id, string $status, int $actor_id = 0, string $reason = ''): bool
    {
        $this->workflow_calls[] = [$ticket_id, $status, $actor_id, $reason];
        $previous = (string) ($this->tickets[$ticket_id]['status'] ?? '');
        $hold = ['spam', 'trash', 'archived'];
        if (in_array($status, $hold, true)) {
            if (! in_array($previous, $hold, true)) {
                $this->tickets[$ticket_id]['held_status'] = $previous;
            }
        } else {
            $this->tickets[$ticket_id]['held_status'] = '';
        }
        $this->tickets[$ticket_id]['status'] = $status;
        return true;
    }

    public function add_message(int $ticket_id, string $direction, string $from, string $to, string $body, array $raw = []): void
    {
        $this->messages[$ticket_id][] = ['id' => 1, 'direction' => $direction, 'from_email' => $from, 'to_email' => $to, 'body' => $body, 'raw_json' => json_encode($raw), 'created_at' => '2026-12-02 09:00:00'];
    }

    public function log(string $action, string $object_type, int $object_id, array $context = []): void
    {
        $this->logs[] = [$action, $object_type, $object_id, $context];
    }

    public function set_ticket_fields(int $ticket_id, array $fields): bool
    {
        if (! isset($this->tickets[$ticket_id])) {
            return false;
        }
        foreach ($fields as $key => $value) {
            $this->tickets[$ticket_id][$key] = $value;
        }
        return true;
    }

    public function add_event(int $ticket_id, int $actor_id, string $type, array $data = []): void
    {
        $this->events[$ticket_id][] = ['id' => count($this->events[$ticket_id] ?? []) + 1, 'actor_id' => $actor_id, 'actor_name' => '', 'type' => $type, 'data' => $data, 'created_at' => '2026-12-02 09:00:00'];
    }

    public function get_events(int $ticket_id): array
    {
        return $this->events[$ticket_id] ?? [];
    }

    public function get_tags(int $ticket_id): array
    {
        return $this->tags[$ticket_id] ?? [];
    }

    public function set_tags(int $ticket_id, array $tags): void
    {
        $this->tags[$ticket_id] = array_values($tags);
    }

    public function get_all_tags(): array
    {
        $all = [];
        foreach ($this->tags as $tags) {
            foreach ($tags as $tag) {
                $all[$tag] = ($all[$tag] ?? 0) + 1;
            }
        }
        return $all;
    }

    public function get_attachments(int $ticket_id): array
    {
        return $this->attachments[$ticket_id] ?? [];
    }

    public function get_attachment(int $attachment_id): ?array
    {
        foreach ($this->attachments as $ticket_id => $rows) {
            foreach ($rows as $row) {
                if ((int) $row['id'] === $attachment_id) {
                    return $row + ['ticket_id' => $ticket_id];
                }
            }
        }
        return null;
    }

    /** @var array<string,array{id:int,ticket_id:int,kind:string,created_by:int,expires_at:string}> */
    public array $share_links = [];

    public function add_share_link(int $ticket_id, string $token_hash, string $expires_at_utc, string $kind = 'mail', int $user_id = 0): bool
    {
        $this->share_links[$token_hash] = ['id' => count($this->share_links) + 1, 'ticket_id' => $ticket_id, 'kind' => $kind, 'created_by' => $user_id, 'expires_at' => $expires_at_utc];
        return true;
    }

    public function get_open_share_links(int $ticket_id, string $now_utc): array
    {
        return array_values(array_filter($this->share_links, static fn (array $l): bool => $l['ticket_id'] === $ticket_id && $l['kind'] === 'share' && $l['expires_at'] > $now_utc));
    }

    public function delete_share_link(int $ticket_id, int $link_id): bool
    {
        $before = count($this->share_links);
        $this->share_links = array_filter($this->share_links, static fn (array $l): bool => ! ($l['id'] === $link_id && $l['ticket_id'] === $ticket_id && $l['kind'] === 'share'));
        return count($this->share_links) < $before;
    }

    public function find_share_link(string $token_hash): ?array
    {
        return $this->share_links[$token_hash] ?? null;
    }

    public array $report = [];

    public function find_tickets_for_timer(string $status, string $date_column, string $before, int $limit = 200): array
    {
        $ids = [];
        foreach ($this->tickets as $id => $t) {
            $date = (string) ($t[$date_column] ?? '');
            if ($t['status'] === $status && $date !== '' && $date < $before) {
                $ids[] = (int) $id;
            }
        }
        return array_slice($ids, 0, $limit);
    }

    public function delete_ticket_permanently(int $ticket_id): bool
    {
        if (($this->tickets[$ticket_id]['status'] ?? '') !== 'trash') {
            return false;
        }
        unset($this->tickets[$ticket_id]);
        return true;
    }

    public function report_rows(string $from, string $to): array
    {
        return $this->report;
    }

    public function desk_counts(string $now): array
    {
        return ['open_total' => 3, 'new_total' => 1, 'unassigned' => 2, 'pending' => 1, 'awaiting' => 2, 'overdue' => 1];
    }
}
