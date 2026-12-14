<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Ticket workflow rules in one place, independent of how they are triggered
 * (admin page, REST API, Telegram). Behaviour matches the admin inbox of 3.6.x.
 */
final class Feuer_Kontaktform_Support_Ticket_Service
{
    /** Statuses that hide a ticket from the active inbox. */
    public const HOLD_STATUSES = ['spam', 'trash', 'archived'];

    /** Statuses a ticket can be moved between while it is in the active inbox. */
    public const WORK_STATUSES = ['open', 'in_progress', 'pending', 'resolved'];

    /** Statuses a customer reply moves back to "open". */
    public const REOPEN_STATUSES = ['pending', 'resolved', 'archived'];

    /** @var array<string,string> Workflow action => target status. */
    public const ACTIONS = [
        'spam' => 'spam',
        'unspam' => 'open',
        'trash' => 'trash',
        'untrash' => 'open',
        'archive' => 'archived',
        'unarchive' => 'open',
        'open' => 'open',
        'in_progress' => 'in_progress',
        'pending' => 'pending',
        'resolve' => 'resolved',
    ];

    /** Actions that take a ticket out of spam, trash or archive. */
    private const RESTORE_ACTIONS = ['unspam', 'untrash', 'unarchive'];

    private ?array $desk_settings;

    public function __construct(private Feuer_Kontaktform_Support_Ticket_Store $store, ?array $desk_settings = null)
    {
        $this->desk_settings = $desk_settings;
    }

    private function desk_settings(): array
    {
        return $this->desk_settings ??= Feuer_Kontaktform_Support_Desk_Settings::get();
    }

    /** Status a restore action returns a ticket to: where it was before it was put on hold. */
    public function restore_target(array $ticket): string
    {
        $held = (string) ($ticket['held_status'] ?? '');
        return in_array($held, array_merge(self::WORK_STATUSES, ['quarantined']), true) ? $held : 'open';
    }

    private function target_status(array $ticket, string $action): string
    {
        return in_array($action, self::RESTORE_ACTIONS, true) ? $this->restore_target($ticket) : self::ACTIONS[$action];
    }

    public static function is_active_status(string $status): bool
    {
        return ! in_array($status, self::HOLD_STATUSES, true);
    }

    /** Whether the given workflow action is allowed for a ticket in its current status. */
    public function can_apply(array $ticket, string $action): bool
    {
        $status = (string) ($ticket['status'] ?? '');

        return match ($action) {
            'spam', 'archive' => self::is_active_status($status),
            'unspam' => $status === 'spam',
            'trash' => $status !== 'trash',
            'untrash' => $status === 'trash',
            'unarchive' => $status === 'archived',
            'open', 'in_progress', 'pending', 'resolve' => in_array($status, self::WORK_STATUSES, true)
                && $status !== self::ACTIONS[$action],
            default => false,
        };
    }

    /**
     * Applies a workflow action.
     *
     * @return array{success:bool,code:string,status:string}
     */
    public function apply(int $ticket_id, string $action, int $actor_id): array
    {
        $ticket = $this->store->get_ticket($ticket_id);
        if (! $ticket) {
            return ['success' => false, 'code' => 'not_found', 'status' => ''];
        }

        $current = (string) $ticket['status'];
        if (! isset(self::ACTIONS[$action]) || ! $this->can_apply($ticket, $action)) {
            return ['success' => false, 'code' => 'not_allowed', 'status' => $current];
        }

        $target = $this->target_status($ticket, $action);
        if (! $this->store->update_ticket_workflow($ticket_id, $target, $actor_id, 'rest_' . $action)) {
            return ['success' => false, 'code' => 'update_failed', 'status' => $current];
        }

        return ['success' => true, 'code' => 'ok', 'status' => $target];
    }

    /**
     * Applies one action to many tickets; skips tickets where it is not allowed.
     *
     * @param int[] $ticket_ids
     * @return array{changed:int[],skipped:int[]}
     */
    public function apply_bulk(array $ticket_ids, string $action, int $actor_id): array
    {
        $ids = array_slice(array_values(array_unique(array_filter(array_map('absint', $ticket_ids)))), 0, 200);
        $changed = [];
        $skipped = [];

        foreach ($ids as $id) {
            $result = $this->apply($id, $action, $actor_id);
            if ($result['success']) {
                $changed[] = $id;
            } else {
                $skipped[] = $id;
            }
        }

        return ['changed' => $changed, 'skipped' => $skipped];
    }

    /**
     * Changes the priority. While the ticket has no first response yet, the
     * SLA due date is recalculated from the creation time.
     */
    public function set_priority(int $ticket_id, string $priority, int $actor_id): bool
    {
        $ticket = $this->store->get_ticket($ticket_id);
        if (! $ticket || ! in_array($priority, Feuer_Kontaktform_Support_Desk_Settings::PRIORITIES, true)) {
            return false;
        }
        $previous = (string) ($ticket['priority'] ?? 'normal');
        if ($previous === $priority) {
            return true;
        }

        $fields = ['priority' => $priority];
        if (empty($ticket['first_response_at']) && ! empty($ticket['created_at'])) {
            $due = Feuer_Kontaktform_Support_Desk_Settings::due_at(
                $priority,
                new DateTimeImmutable((string) $ticket['created_at'], wp_timezone()),
                $this->desk_settings()
            );
            $fields['due_at'] = $due ? $due->format('Y-m-d H:i:s') : null;
        }
        if (! $this->store->set_ticket_fields($ticket_id, $fields)) {
            return false;
        }
        $this->store->add_event($ticket_id, $actor_id, 'priority', ['from' => $previous, 'to' => $priority]);

        return true;
    }

    /**
     * Replaces the tags of a ticket.
     *
     * @return string[]|null The stored tags, or null if the ticket does not exist.
     */
    public function set_tags(int $ticket_id, array $tags, int $actor_id): ?array
    {
        if (! $this->store->get_ticket($ticket_id)) {
            return null;
        }
        $new = Feuer_Kontaktform_Support_Desk_Settings::normalize_tags($tags);
        $old = $this->store->get_tags($ticket_id);
        if ($new === $old) {
            return $new;
        }
        $this->store->set_tags($ticket_id, $new);
        $this->store->add_event($ticket_id, $actor_id, 'tags', [
            'added' => array_values(array_diff($new, $old)),
            'removed' => array_values(array_diff($old, $new)),
        ]);

        return $new;
    }

    /**
     * A customer wrote again: tickets waiting for them, solved or archived
     * tickets go back to "open".
     */
    public function handle_customer_message(int $ticket_id): bool
    {
        $ticket = $this->store->get_ticket($ticket_id);
        if (! $ticket || ! in_array((string) $ticket['status'], self::REOPEN_STATUSES, true)) {
            return false;
        }

        return $this->store->update_ticket_workflow($ticket_id, 'open', 0, 'customer_reply');
    }
}
