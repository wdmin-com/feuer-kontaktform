<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Department routing for the shared ticket mailbox.
 *
 * - Mail to a plus address of a ticket mailbox (support+vertrieb@…) goes to the
 *   department whose Kurzname/Slug equals the tag ("vertrieb").
 * - Mail without a known tag lands in the queue "Allgemein" (department_id 0);
 *   the administrators are notified.
 * - Administrators move a ticket to another department with one click; the new
 *   department gets the notification with the protected link to the ticket.
 *
 * The rules are pure functions (unit-tested); sending is injected as callables.
 */
final class Feuer_Kontaktform_Support_Routing
{
    public const GENERAL_NAME = 'Allgemein';
    public const UNROUTED_ACTION = 'feuer_kontaktform_ticket_unrouted';

    /** @var (callable(array,array):array)|null Notifies a department about a ticket; returns the mailer result. */
    private $notify_department;

    public function __construct(
        private Feuer_Kontaktform_Support_Ticket_Store $store,
        ?callable $notify_department = null
    ) {
        $this->notify_department = $notify_department;
    }

    /* ------------------------------------------------------------------ */
    /* Rules                                                              */
    /* ------------------------------------------------------------------ */

    /** support+vertrieb@example.org → support@example.org */
    public static function base_address(string $address): string
    {
        $address = strtolower(trim($address));
        return (string) preg_replace('/^([^@+\s]+)\+[^@\s]*@/', '$1@', $address);
    }

    /** True when a recipient is the mailbox address itself or one of its plus addresses. */
    public static function addressed_to(array $recipients, string $mailbox): bool
    {
        $mailbox = strtolower(trim($mailbox));
        if ($mailbox === '') {
            return false;
        }
        foreach ($recipients as $recipient) {
            if (self::base_address((string) $recipient) === $mailbox) {
                return true;
            }
        }
        return false;
    }

    /**
     * Department tag of a plus address of one of the mailboxes, lower case.
     * Ticket reply addresses (+fkt-…) are no department tags.
     *
     * @param string[] $mailbox_emails
     */
    public static function plus_tag(string $address, array $mailbox_emails): string
    {
        $address = strtolower(trim($address));
        if (! preg_match('/^([^@+\s]+)\+([^@\s]+)@([^@\s]+)$/', $address, $m)) {
            return '';
        }
        if (str_starts_with($m[2], 'fkt-')) {
            return '';
        }
        foreach ($mailbox_emails as $mailbox) {
            if (strtolower(trim((string) $mailbox)) === $m[1] . '@' . $m[3]) {
                return $m[2];
            }
        }
        return '';
    }

    /**
     * Active department addressed by a plus tag, or null for the queue "Allgemein".
     *
     * @param string[] $recipients
     * @param string[] $mailbox_emails
     * @param array<int,array> $departments
     */
    public static function department_for_recipients(array $recipients, array $mailbox_emails, array $departments): ?array
    {
        foreach ($recipients as $recipient) {
            $tag = self::plus_tag((string) $recipient, $mailbox_emails);
            if ($tag === '') {
                continue;
            }
            foreach ($departments as $department) {
                if (! empty($department['is_active']) && strtolower((string) ($department['slug'] ?? '')) === $tag) {
                    return $department;
                }
            }
        }
        return null;
    }

    /** First active topic of a department, 0 when it has none. */
    public static function topic_for_department(int $department_id, array $topics): int
    {
        foreach ($topics as $topic) {
            if ((int) ($topic['department_id'] ?? 0) === $department_id && ! empty($topic['is_active'])) {
                return (int) $topic['id'];
            }
        }
        return 0;
    }

    /**
     * May this sender answer for the department by e-mail? The department address
     * itself and team members with a WordPress account may.
     *
     * @param string[] $member_emails
     */
    public static function is_department_sender(string $sender, string $department_email, array $member_emails): bool
    {
        $sender = strtolower(trim($sender));
        if ($sender === '') {
            return false;
        }
        if ($sender === strtolower(trim($department_email))) {
            return true;
        }
        return in_array($sender, array_map(static fn ($e): string => strtolower(trim((string) $e)), $member_emails), true);
    }

    /** Notice for the administrators about mail without a department. No message text, no sender address. */
    public static function unrouted_notice(array $ticket, string $site_name, string $desk_url, string $preview_hint = ''): array
    {
        $code = (string) ($ticket['ticket_code'] ?? '');
        $subject = trim((string) ($ticket['subject'] ?? '')) !== '' ? (string) $ticket['subject'] : 'E-Mail ohne Betreff';
        return [
            'subject' => '[' . $site_name . '] E-Mail ohne Abteilung: Anfrage #' . $code,
            'body' => "Eine E-Mail ohne Abteilungsadresse ist eingegangen und liegt in der Warteschlange „" . self::GENERAL_NAME . "“.\n\n"
                . 'Anfrage: #' . $code . "\n"
                . 'Betreff: ' . $subject . "\n\n"
                . $preview_hint
                . "Bitte im Ticket-Desk einer Abteilung zuweisen:\n" . $desk_url,
        ];
    }

    /**
     * E-mail addresses for the notice: the people from the notification list in
     * the settings, otherwise the site administrator.
     *
     * @param callable(int):string $user_email
     * @return string[]
     */
    public static function admin_recipients(array $settings, callable $user_email, string $admin_email): array
    {
        $emails = [];
        foreach ((array) ($settings['ticket_notification_user_ids'] ?? []) as $user_id) {
            $email = strtolower(trim((string) $user_email((int) $user_id)));
            if ($email !== '' && str_contains($email, '@')) {
                $emails[] = $email;
            }
        }
        if ($emails === [] && str_contains($admin_email, '@')) {
            $emails[] = strtolower(trim($admin_email));
        }
        return array_values(array_unique($emails));
    }

    /* ------------------------------------------------------------------ */
    /* Moving a ticket                                                    */
    /* ------------------------------------------------------------------ */

    /**
     * Moves a ticket to another department (0 = "Allgemein") and notifies the new department.
     *
     * @return array{success:bool,code:string,message:string,notified:bool}
     */
    public function move(int $ticket_id, int $department_id, int $actor_id): array
    {
        $ticket = $this->store->get_ticket($ticket_id);
        if (! $ticket) {
            return $this->result(false, 'not_found', 'Die Anfrage wurde nicht gefunden.');
        }
        if (in_array((string) ($ticket['status'] ?? ''), Feuer_Kontaktform_Support_Ticket_Service::HOLD_STATUSES, true)) {
            return $this->result(false, 'not_allowed', 'Anfragen in Spam, Archiv oder Papierkorb können nicht weitergeleitet werden.');
        }

        $department = null;
        if ($department_id > 0) {
            foreach ($this->store->get_departments(true) as $candidate) {
                if ((int) $candidate['id'] === $department_id && ! empty($candidate['is_active'])) {
                    $department = $candidate;
                    break;
                }
            }
            if (! $department) {
                return $this->result(false, 'invalid_department', 'Diese Abteilung gibt es nicht oder sie ist deaktiviert.');
            }
        }

        $from_id = (int) ($ticket['department_id'] ?? 0);
        if ($from_id === $department_id) {
            return $this->result(true, 'unchanged', 'Die Anfrage liegt bereits in dieser Abteilung.');
        }

        $topic_id = $department ? self::topic_for_department($department_id, $this->store->get_topics($department_id, true)) : 0;
        if (! $this->store->set_ticket_fields($ticket_id, ['department_id' => $department_id, 'topic_id' => $topic_id])) {
            return $this->result(false, 'update_failed', 'Die Abteilung konnte nicht gespeichert werden.');
        }

        $from_name = $from_id > 0 ? (string) ($ticket['department_name'] ?? '') : self::GENERAL_NAME;
        $to_name = $department ? (string) $department['name'] : self::GENERAL_NAME;
        $this->store->add_event($ticket_id, $actor_id, 'department', ['from' => $from_name, 'to' => $to_name, 'from_id' => $from_id, 'to_id' => $department_id]);
        $this->store->log('ticket_department_changed', 'ticket', $ticket_id, ['from' => $from_name, 'to' => $to_name, 'actor_id' => $actor_id]);

        // Mail from the general queue waits in quarantine; once a department owns it, it is a normal open request.
        if ($department && (string) ($ticket['status'] ?? '') === 'quarantined') {
            $this->store->update_ticket_workflow($ticket_id, 'open', $actor_id, 'An Abteilung ' . $to_name . ' weitergeleitet');
        }

        if (! $department) {
            return $this->result(true, 'moved', 'Die Anfrage liegt jetzt in „' . self::GENERAL_NAME . '“.');
        }

        $notified = false;
        $message = 'Die Anfrage wurde an ' . $to_name . ' weitergeleitet.';
        if (is_callable($this->notify_department)) {
            $fresh = $this->store->get_ticket($ticket_id) ?? $ticket;
            try {
                $sent = (array) ($this->notify_department)($fresh, $department);
            } catch (Throwable $exception) {
                $sent = ['success' => false, 'message' => $exception->getMessage()];
            }
            $notified = ! empty($sent['success']);
            $this->store->add_event($ticket_id, $actor_id, 'department_notified', ['department' => $to_name, 'success' => $notified]);
            if (! $notified) {
                $this->store->log('ticket_department_notification_failed', 'ticket', $ticket_id, ['department' => $to_name, 'message' => (string) ($sent['message'] ?? '')]);
                $message .= ' Die Benachrichtigung konnte nicht gesendet werden: ' . (string) ($sent['message'] ?? 'unbekannter Fehler');
            }
        }

        return $this->result(true, 'moved', $message, $notified);
    }

    private function result(bool $success, string $code, string $message, bool $notified = false): array
    {
        return ['success' => $success, 'code' => $code, 'message' => $message, 'notified' => $notified];
    }
}
