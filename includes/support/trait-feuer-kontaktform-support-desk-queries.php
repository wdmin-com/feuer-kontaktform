<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Ticket-desk storage (events, tags, attachments, desk columns) for
 * Feuer_Kontaktform_Support_DB. Kept in its own file so the legacy DB class
 * does not keep growing.
 */
trait Feuer_Kontaktform_Support_Desk_Queries
{
    /** Desk columns that may be written through set_ticket_fields(). */
    private static array $desk_columns = [
        'priority' => '%s',
        'held_status' => '%s',
        'first_response_at' => '%s',
        'resolved_at' => '%s',
        'due_at' => '%s',
        'last_customer_activity_at' => '%s',
        'last_agent_activity_at' => '%s',
        'department_id' => '%d',
        'topic_id' => '%d',
    ];

    private function desk_table(string $name): string
    {
        global $wpdb;
        return $wpdb->prefix . 'feuer_kontaktform_' . $name;
    }

    /** Creates or upgrades the desk tables; called from create_tables(). */
    private function create_desk_tables(string $charset): void
    {
        dbDelta("CREATE TABLE {$this->desk_table('ticket_events')} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            ticket_id bigint(20) unsigned NOT NULL,
            actor_id bigint(20) unsigned NOT NULL DEFAULT 0,
            type varchar(60) NOT NULL,
            data_json longtext NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY ticket_id (ticket_id),
            KEY type (type),
            KEY created_at (created_at)
        ) $charset;");

        dbDelta("CREATE TABLE {$this->desk_table('ticket_tags')} (
            ticket_id bigint(20) unsigned NOT NULL,
            tag varchar(60) NOT NULL,
            PRIMARY KEY  (ticket_id, tag),
            KEY tag (tag)
        ) $charset;");

        dbDelta("CREATE TABLE {$this->desk_table('ticket_attachments')} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            ticket_id bigint(20) unsigned NOT NULL,
            message_id bigint(20) unsigned NOT NULL DEFAULT 0,
            file_name varchar(255) NOT NULL,
            stored_path varchar(255) NOT NULL,
            mime_type varchar(120) NOT NULL DEFAULT '',
            size_bytes bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY ticket_id (ticket_id),
            KEY message_id (message_id)
        ) $charset;");

        dbDelta("CREATE TABLE {$this->desk_table('share_links')} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            ticket_id bigint(20) unsigned NOT NULL,
            token_hash varchar(64) NOT NULL,
            kind varchar(10) NOT NULL DEFAULT 'mail',
            created_by bigint(20) unsigned NOT NULL DEFAULT 0,
            expires_at datetime NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY token_hash (token_hash),
            KEY ticket_id (ticket_id),
            KEY expires_at (expires_at)
        ) $charset;");
    }

    private function drop_desk_tables(): void
    {
        global $wpdb;
        foreach (['ticket_events', 'ticket_tags', 'ticket_attachments', 'share_links'] as $name) {
            $wpdb->query("DROP TABLE IF EXISTS {$this->desk_table($name)}");
        }
    }

    public function set_ticket_fields(int $ticket_id, array $fields): bool
    {
        global $wpdb;

        $data = [];
        $formats = [];
        foreach ($fields as $column => $value) {
            if (! isset(self::$desk_columns[$column])) {
                continue;
            }
            $data[$column] = $value === null ? null : (self::$desk_columns[$column] === '%d' ? absint($value) : sanitize_text_field((string) $value));
            $formats[] = self::$desk_columns[$column];
        }
        if ($ticket_id <= 0 || $data === []) {
            return false;
        }

        return $wpdb->update($this->tickets_table, $data, ['id' => $ticket_id], $formats, ['%d']) !== false;
    }

    public function add_event(int $ticket_id, int $actor_id, string $type, array $data = []): void
    {
        global $wpdb;

        $wpdb->insert($this->desk_table('ticket_events'), [
            'ticket_id' => $ticket_id,
            'actor_id' => max(0, $actor_id),
            'type' => sanitize_key($type),
            'data_json' => wp_json_encode($data),
            'created_at' => current_time('mysql'),
        ], ['%d', '%d', '%s', '%s', '%s']);
    }

    public function get_events(int $ticket_id): array
    {
        global $wpdb;

        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT e.*, u.display_name AS actor_name FROM {$this->desk_table('ticket_events')} e
             LEFT JOIN {$wpdb->users} u ON u.ID = e.actor_id
             WHERE e.ticket_id = %d ORDER BY e.created_at ASC, e.id ASC",
            $ticket_id
        ), ARRAY_A);

        return array_map(static function (array $row): array {
            $data = json_decode((string) ($row['data_json'] ?? ''), true);
            $row['data'] = is_array($data) ? $data : [];
            return $row;
        }, is_array($rows) ? $rows : []);
    }

    public function get_tags(int $ticket_id): array
    {
        global $wpdb;

        $tags = $wpdb->get_col($wpdb->prepare("SELECT tag FROM {$this->desk_table('ticket_tags')} WHERE ticket_id = %d ORDER BY tag ASC", $ticket_id));
        return array_map('strval', is_array($tags) ? $tags : []);
    }

    public function set_tags(int $ticket_id, array $tags): void
    {
        global $wpdb;

        $table = $this->desk_table('ticket_tags');
        $wpdb->delete($table, ['ticket_id' => $ticket_id], ['%d']);
        foreach ($tags as $tag) {
            $wpdb->insert($table, ['ticket_id' => $ticket_id, 'tag' => (string) $tag], ['%d', '%s']);
        }
    }

    /** @return array<string,int> Tag => number of tickets. */
    public function get_all_tags(): array
    {
        global $wpdb;

        $rows = $wpdb->get_results("SELECT tag, COUNT(*) AS c FROM {$this->desk_table('ticket_tags')} GROUP BY tag ORDER BY c DESC, tag ASC LIMIT 200", ARRAY_A);
        $tags = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $tags[(string) $row['tag']] = (int) $row['c'];
        }
        return $tags;
    }

    public function add_attachment(int $ticket_id, int $message_id, string $file_name, string $stored_path, string $mime_type, int $size): int
    {
        global $wpdb;

        $wpdb->insert($this->desk_table('ticket_attachments'), [
            'ticket_id' => $ticket_id,
            'message_id' => $message_id,
            'file_name' => sanitize_file_name($file_name),
            'stored_path' => $stored_path,
            'mime_type' => sanitize_text_field($mime_type),
            'size_bytes' => max(0, $size),
            'created_at' => current_time('mysql'),
        ], ['%d', '%d', '%s', '%s', '%s', '%d', '%s']);

        return (int) $wpdb->insert_id;
    }

    public function get_attachments(int $ticket_id): array
    {
        global $wpdb;

        $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$this->desk_table('ticket_attachments')} WHERE ticket_id = %d ORDER BY id ASC", $ticket_id), ARRAY_A);
        return is_array($rows) ? $rows : [];
    }

    public function get_attachment(int $attachment_id): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->desk_table('ticket_attachments')} WHERE id = %d", $attachment_id), ARRAY_A);
        return is_array($row) ? $row : null;
    }

    /**
     * Speichert einen Vorschau-Link (nur den Hash). Zeiten in UTC. Abgelaufene
     * Links bleiben 90 Tage, weil sie angemeldet weiter zur Anfrage führen.
     */
    public function add_share_link(int $ticket_id, string $token_hash, string $expires_at_utc, string $kind = 'mail', int $user_id = 0): bool
    {
        global $wpdb;

        $now = gmdate('Y-m-d H:i:s');
        $wpdb->query($wpdb->prepare("DELETE FROM {$this->desk_table('share_links')} WHERE expires_at <= %s", gmdate('Y-m-d H:i:s', time() - 90 * DAY_IN_SECONDS)));

        return (bool) $wpdb->insert($this->desk_table('share_links'), [
            'ticket_id' => $ticket_id,
            'token_hash' => $token_hash,
            'kind' => $kind,
            'created_by' => $user_id,
            'expires_at' => $expires_at_utc,
            'created_at' => $now,
        ], ['%d', '%s', '%s', '%d', '%s', '%s']);
    }

    /** Geteilte Links, die noch ohne Anmeldung funktionieren; Links aus E-Mails zählen nicht dazu. */
    public function get_open_share_links(int $ticket_id, string $now_utc): array
    {
        global $wpdb;

        return (array) $wpdb->get_results($wpdb->prepare(
            "SELECT id, created_by, expires_at FROM {$this->desk_table('share_links')} WHERE ticket_id = %d AND kind = 'share' AND expires_at > %s ORDER BY expires_at",
            $ticket_id,
            $now_utc
        ), ARRAY_A);
    }

    public function delete_share_link(int $ticket_id, int $link_id): bool
    {
        global $wpdb;

        return (bool) $wpdb->delete($this->desk_table('share_links'), ['id' => $link_id, 'ticket_id' => $ticket_id, 'kind' => 'share'], ['%d', '%d', '%s']);
    }

    public function find_share_link(string $token_hash): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row($wpdb->prepare("SELECT ticket_id, expires_at FROM {$this->desk_table('share_links')} WHERE token_hash = %s", $token_hash), ARRAY_A);
        return is_array($row) ? $row : null;
    }

    /** Removes attachments (files and rows), tags, share links and events of a ticket. */
    private function delete_desk_data(int $ticket_id, bool $keep_events = false): void
    {
        global $wpdb;

        foreach ($this->get_attachments($ticket_id) as $attachment) {
            Feuer_Kontaktform_Support_Attachments::delete((string) $attachment['stored_path']);
        }
        $wpdb->delete($this->desk_table('ticket_attachments'), ['ticket_id' => $ticket_id], ['%d']);
        $wpdb->delete($this->desk_table('ticket_tags'), ['ticket_id' => $ticket_id], ['%d']);
        $wpdb->delete($this->desk_table('share_links'), ['ticket_id' => $ticket_id], ['%d']);
        if (! $keep_events) {
            $wpdb->delete($this->desk_table('ticket_events'), ['ticket_id' => $ticket_id], ['%d']);
        } else {
            $wpdb->update($this->desk_table('ticket_events'), ['data_json' => wp_json_encode(['privacy_erased' => true])], ['ticket_id' => $ticket_id], ['%s'], ['%d']);
        }
    }

    public function get_latest_message_id(int $ticket_id): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$this->messages_table} WHERE ticket_id = %d ORDER BY id DESC LIMIT 1", $ticket_id));
    }

    /** Finds the ticket a message belongs to via its Message-ID (for In-Reply-To / References threading). */
    public function find_ticket_by_message_ids(array $message_ids): int
    {
        global $wpdb;

        $ids = array_slice(array_values(array_filter(array_map(static fn ($id): string => Feuer_Kontaktform_Support_Mime_Message::clean_message_id((string) $id), $message_ids))), 0, 20);
        if ($ids === []) {
            return 0;
        }
        $placeholders = implode(', ', array_fill(0, count($ids), '%s'));

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT ticket_id FROM {$this->messages_table} WHERE external_id IN ({$placeholders}) ORDER BY id DESC LIMIT 1",
            $ids
        ));
    }

    /**
     * Ticket IDs for the automation timers.
     *
     * @return int[]
     */
    public function find_tickets_for_timer(string $status, string $date_column, string $before, int $limit = 200): array
    {
        global $wpdb;

        if (! in_array($date_column, ['updated_at', 'resolved_at', 'due_at', 'created_at'], true)) {
            return [];
        }
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT id FROM {$this->tickets_table} WHERE status = %s AND {$date_column} IS NOT NULL AND {$date_column} < %s ORDER BY {$date_column} ASC LIMIT %d",
            $status,
            $before,
            max(1, min(500, $limit))
        ));

        return array_map('intval', is_array($ids) ? $ids : []);
    }

    /** Raw rows for reports: tickets created or solved in the date range. */
    public function report_rows(string $from, string $to): array
    {
        global $wpdb;

        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT t.id, t.status, t.priority, t.department_id, d.name AS department_name, t.assigned_user_id, u.display_name AS assigned_user_name,
                    t.origin, t.created_at, t.first_response_at, t.resolved_at, t.due_at
             FROM {$this->tickets_table} t
             LEFT JOIN {$this->departments_table} d ON d.id = t.department_id
             LEFT JOIN {$wpdb->users} u ON u.ID = t.assigned_user_id
             WHERE (t.created_at BETWEEN %s AND %s OR t.resolved_at BETWEEN %s AND %s) AND t.status NOT IN ('spam', 'trash')
             ORDER BY t.created_at ASC
             LIMIT 20000",
            $from,
            $to,
            $from,
            $to
        ), ARRAY_A);

        return is_array($rows) ? $rows : [];
    }

    /** Snapshot counts for the dashboard (independent of the date range). */
    public function desk_counts(string $now): array
    {
        global $wpdb;

        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT
                SUM(status IN ('open', 'in_progress', 'quarantined', 'pending')) AS open_total,
                SUM(status = 'open') AS new_total,
                SUM(status IN ('open', 'in_progress', 'quarantined') AND assigned_user_id = 0) AS unassigned,
                SUM(status = 'pending') AS pending,
                SUM(status IN ('open', 'in_progress', 'quarantined') AND (first_response_at IS NULL OR last_customer_activity_at > last_agent_activity_at)) AS awaiting,
                SUM(status IN ('open', 'in_progress', 'quarantined') AND first_response_at IS NULL AND due_at IS NOT NULL AND due_at < %s) AS overdue
             FROM {$this->tickets_table}",
            $now
        ), ARRAY_A);

        return array_map('intval', is_array($row) ? $row : []);
    }
}
