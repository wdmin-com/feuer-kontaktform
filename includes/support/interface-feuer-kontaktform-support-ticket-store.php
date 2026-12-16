<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Storage contract for tickets, used by the ticket service and the REST API.
 *
 * Implemented by Feuer_Kontaktform_Support_DB; tests use an in-memory store.
 */
interface Feuer_Kontaktform_Support_Ticket_Store
{
    public function get_settings(): array;

    public function get_departments(bool $active_only = false): array;

    public function get_topics(int $department_id = 0, bool $active_only = false): array;

    public function get_ticket(int $id): ?array;

    /**
     * @param array{per_page?:int,page?:int,search?:string,view?:string,filters?:array,with_total?:bool} $args
     * @return array{items:array<int,array>,total:int}
     */
    public function query_tickets(array $args): array;

    public function count_tickets_by_view(string $view): int;

    public function get_ticket_messages(int $ticket_id): array;

    public function get_ticket_notes(int $ticket_id): array;

    public function add_ticket_note(int $ticket_id, int $actor_id, string $body): bool;

    public function assign_ticket(int $ticket_id, int $user_id, int $actor_id): bool;

    public function update_ticket_workflow(int $ticket_id, string $status, int $actor_id = 0, string $reason = ''): bool;

    public function add_message(int $ticket_id, string $direction, string $from, string $to, string $body, array $raw = []): void;

    public function log(string $action, string $object_type, int $object_id, array $context = []): void;

    /** Writes desk columns (priority, held_status, due_at, ...); unknown keys are ignored. */
    public function set_ticket_fields(int $ticket_id, array $fields): bool;

    public function add_event(int $ticket_id, int $actor_id, string $type, array $data = []): void;

    public function get_events(int $ticket_id): array;

    /** @return string[] */
    public function get_tags(int $ticket_id): array;

    /** @param string[] $tags Already normalised tags. */
    public function set_tags(int $ticket_id, array $tags): void;

    /** @return array<string,int> */
    public function get_all_tags(): array;

    public function get_attachments(int $ticket_id): array;

    public function get_attachment(int $attachment_id): ?array;

    /** Speichert einen Vorschau-Link; übergeben wird nur der Hash des Schlüssels, Ablauf in UTC. */
    public function add_share_link(int $ticket_id, string $token_hash, string $expires_at_utc, string $kind = 'mail', int $user_id = 0): bool;

    /** @return array<int,array{id:int|string,created_by:int|string,expires_at:string}> */
    public function get_open_share_links(int $ticket_id, string $now_utc): array;

    public function delete_share_link(int $ticket_id, int $link_id): bool;

    /** @return array{ticket_id:int|string,expires_at:string}|null */
    public function find_share_link(string $token_hash): ?array;

    /**
     * Ticket IDs in a status whose date column lies before the given time (automation timers).
     *
     * @return int[]
     */
    public function find_tickets_for_timer(string $status, string $date_column, string $before, int $limit = 200): array;

    /** Deletes a ticket from the trash for good; false for tickets outside the trash. */
    public function delete_ticket_permanently(int $ticket_id): bool;

    /** Rows for reports: tickets created or solved in the range. */
    public function report_rows(string $from, string $to): array;

    /** Snapshot counts for the dashboard. */
    public function desk_counts(string $now): array;
}
