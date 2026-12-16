<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Imports replies and new messages from the ticket mailboxes.
 *
 * Since 3.7.0 mail is read with the built-in IMAP client (no ext-imap
 * needed) and tracked by UID per mailbox, so messages are imported even if
 * someone already read them in a mail program. ext-imap is only used as a
 * fallback when the built-in client cannot connect.
 */
final class Feuer_Kontaktform_Support_Inbound
{
    public const STATE_OPTION = 'feuer_kontaktform_inbound_state';
    private const LOCK = 'feuer_kontaktform_inbound_lock';
    private const BATCH = 25;

    /** @var callable(): Feuer_Kontaktform_Support_Mail_Source */
    private $source_factory;

    public function __construct(
        private Feuer_Kontaktform_Support_DB $db,
        private Feuer_Kontaktform_Support_Mailer $mailer,
        ?callable $source_factory = null
    ) {
        $this->source_factory = $source_factory ?? static fn (): Feuer_Kontaktform_Support_Mail_Source => new Feuer_Kontaktform_Support_Imap_Client();
    }

    public function check_now(): array
    {
        $settings = $this->db->get_settings();
        $configuration_error = $this->configuration_error($settings);
        if ($configuration_error !== '') {
            return ['success' => false, 'message' => $configuration_error, 'processed' => 0, 'ignored' => 0, 'failed' => 0];
        }

        if (get_transient(self::LOCK)) {
            return ['success' => false, 'message' => 'Der Posteingang wird gerade schon geprüft. Bitte in einigen Minuten erneut versuchen.', 'processed' => 0, 'ignored' => 0, 'failed' => 0];
        }
        set_transient(self::LOCK, time(), 5 * MINUTE_IN_SECONDS);

        $processed = 0;
        $ignored = 0;
        $failed = 0;
        $checked = 0;

        try {
            foreach ($this->mailboxes($settings) as $mailbox_config) {
                $checked++;
                // By default the mailbox is only read (IMAP EXAMINE): imported
                // mail stays unread, so the team still sees it in its mail client.
                $mailbox_config['read_only'] = empty($settings['imap_mark_seen']);
                try {
                    $source = $this->open_source($mailbox_config);
                } catch (Throwable $exception) {
                    $failed++;
                    $this->db->log('inbound_mail_check_failed', 'mailbox', 0, [
                        'mailbox' => (string) $mailbox_config['email'],
                        'message' => $exception->getMessage(),
                    ]);
                    continue;
                }

                try {
                    foreach ($this->import_mailbox($source, $settings, $mailbox_config) as $status) {
                        if ($status === 'processed') {
                            $processed++;
                        } elseif ($status === 'ignored') {
                            $ignored++;
                        } else {
                            $failed++;
                        }
                    }
                } catch (Throwable $exception) {
                    $failed++;
                    $this->db->log('inbound_mail_check_failed', 'mailbox', 0, [
                        'mailbox' => (string) $mailbox_config['email'],
                        'message' => $exception->getMessage(),
                    ]);
                } finally {
                    $source->close();
                }
            }
        } finally {
            delete_transient(self::LOCK);
        }

        $success = $failed === 0;
        $message = sprintf(
            'Posteingang geprüft: %d Postfach/Postfächer, %d Nachricht(en) verarbeitet, %d Nachricht(en) ignoriert, %d Fehler.',
            $checked,
            $processed,
            $ignored,
            $failed
        );

        $this->db->log($success ? 'inbound_mail_checked' : 'inbound_mail_check_failed', 'mailbox', 0, [
            'processed' => $processed,
            'ignored' => $ignored,
            'failed' => $failed,
            'mailboxes' => $checked,
        ]);

        return compact('success', 'message', 'processed', 'ignored', 'failed');
    }

    private function open_source(array $mailbox_config): Feuer_Kontaktform_Support_Mail_Source
    {
        $source = ($this->source_factory)();
        try {
            $source->open($mailbox_config);
            return $source;
        } catch (Throwable $exception) {
            $source->close();
            if (! ($source instanceof Feuer_Kontaktform_Support_Imap_Client) || ! Feuer_Kontaktform_Support_Ext_Imap_Source::available()) {
                throw $exception;
            }
            $fallback = new Feuer_Kontaktform_Support_Ext_Imap_Source();
            $fallback->open($mailbox_config);
            return $fallback;
        }
    }

    /**
     * Imports up to BATCH messages of one mailbox.
     *
     * The first run (or a run after the server reassigned UIDs) imports the
     * unseen messages, in batches: `initial` stays set and `last_uid` marks the
     * progress until all of them are done. Afterwards every message with a
     * higher UID than the last imported one is imported, read or not. The
     * import never depends on the \Seen flag after the first run, so mail
     * that stays unread in the mailbox is not imported twice.
     *
     * @return string[] Import status per message.
     */
    private function import_mailbox(Feuer_Kontaktform_Support_Mail_Source $source, array $settings, array $mailbox_config): array
    {
        $key = $this->mailbox_key($mailbox_config);
        $states = get_option(self::STATE_OPTION, []);
        $states = is_array($states) ? $states : [];
        $state = is_array($states[$key] ?? null) ? $states[$key] : [];
        $uid_validity = $source->uid_validity();
        $known = array_key_exists('last_uid', $state) && (string) ($state['uid_validity'] ?? '') === $uid_validity;
        $initial = ! $known || ! empty($state['initial']);
        $last_uid = $known ? (int) $state['last_uid'] : 0;

        if ($initial) {
            $uids = array_values(array_filter($source->unseen_uids(), static fn (int $uid): bool => $uid > $last_uid));
        } else {
            $uids = $source->uids_after($last_uid);
        }
        // Some servers answer "UID n:*" with the highest UID even if it is lower.
        $uids = array_values(array_filter($uids, static fn (int $uid): bool => $uid > $last_uid));
        sort($uids);
        $batch = array_slice($uids, 0, self::BATCH);
        $results = [];

        foreach ($batch as $uid) {
            $raw = $source->fetch($uid);
            $results[] = $raw === ''
                ? 'failed'
                : $this->import_message(Feuer_Kontaktform_Support_Mime_Message::parse($raw), $uid, $source, $settings, $mailbox_config);

            $last_uid = max($last_uid, $uid);
            $this->save_state($key, ['uid_validity' => $uid_validity, 'last_uid' => $last_uid, 'initial' => $initial]);
        }

        if ($initial && count($uids) <= self::BATCH) {
            // All unseen messages of the first run are imported: switch to UID tracking.
            $all = $source->uids_after(0);
            $this->save_state($key, [
                'uid_validity' => $uid_validity,
                'last_uid' => max($last_uid, $all === [] ? 0 : (int) max($all)),
                'initial' => false,
            ]);
        }

        return $results;
    }

    private function save_state(string $key, array $state): void
    {
        $states = get_option(self::STATE_OPTION, []);
        $states = is_array($states) ? $states : [];
        $states[$key] = [
            'uid_validity' => (string) ($state['uid_validity'] ?? ''),
            'last_uid' => (int) ($state['last_uid'] ?? 0),
            'initial' => ! empty($state['initial']),
            'checked_at' => current_time('mysql'),
        ];
        update_option(self::STATE_OPTION, $states, false);
    }

    private function mailbox_key(array $mailbox_config): string
    {
        return md5(strtolower((string) $mailbox_config['host'] . '|' . (string) $mailbox_config['username'] . '|' . (string) $mailbox_config['folder']));
    }

    private function import_message(Feuer_Kontaktform_Support_Mime_Message $mail, int $uid, Feuer_Kontaktform_Support_Mail_Source $source, array $settings, array $mailbox_config): string
    {
        $mark_seen = static function () use ($source, $uid): void {
            $source->mark_seen($uid);
        };

        $message_id = Feuer_Kontaktform_Support_Mime_Message::clean_message_id($mail->message_id());
        if ($message_id === '') {
            $message_id = 'imap:' . hash('sha256', $this->mailbox_key($mailbox_config) . ':' . $uid);
        }

        if ($this->db->message_exists_by_external_id($message_id)) {
            $mark_seen();
            return 'ignored';
        }

        $subject = sanitize_text_field($mail->subject());
        $from = $mail->from();
        $sender = sanitize_email($from['email']);
        $sender_name = sanitize_text_field($from['name']);
        $recipients = array_map('strtolower', $mail->recipient_emails());
        $ticket_code = $this->ticket_code_from_subject($subject);
        if ($ticket_code === '') {
            $ticket_code = $this->ticket_code_from_recipients($recipients, $settings);
        }

        $via_thread = false;
        $ticket = null;
        if ($ticket_code !== '') {
            $ticket = $this->db->get_ticket_by_code($ticket_code);
        } else {
            $thread_ticket_id = $this->db->find_ticket_by_message_ids($mail->referenced_ids());
            if ($thread_ticket_id > 0) {
                $ticket = $this->db->get_ticket($thread_ticket_id);
                $via_thread = $ticket !== null;
            }
        }

        if ($ticket_code === '' && ! $via_thread) {
            return $this->import_new_direct_email($mail, $mark_seen, $settings, $message_id, $subject, $sender, $sender_name, $recipients, $mailbox_config);
        }

        // Antworten blockierter Kontakte bleiben im Spam lesbar, statt verworfen zu werden.
        $closed = $ticket && ((string) $ticket['status'] === 'trash'
            || ((string) $ticket['status'] === 'spam' && ! Feuer_Kontaktform_Support_Blocklist::is_blocked($sender)));
        if (! $ticket || $closed) {
            $this->mark_ignored($mark_seen, 'Anfrage wurde nicht gefunden', $subject, $sender);
            return 'ignored';
        }

        $requester_email = strtolower(sanitize_email((string) $ticket['sender_email']));
        $department_email = strtolower($this->mailer->department_address($ticket, $settings));
        $sender_key = strtolower($sender);
        // The department address and team members with an account may answer for the department.
        $is_department_sender = $sender_key !== $requester_email
            && Feuer_Kontaktform_Support_Routing::is_department_sender($sender_key, $department_email, $this->team_emails());

        if ($via_thread) {
            // Without the secure reply address only the requester may continue the thread, and only via a ticket mailbox.
            $mailbox_email = strtolower(sanitize_email((string) ($mailbox_config['email'] ?? '')));
            if ($sender_key === '' || $sender_key !== $requester_email || $mailbox_email === '' || ! Feuer_Kontaktform_Support_Routing::addressed_to($recipients, $mailbox_email)) {
                $this->mark_ignored($mark_seen, 'Antwort im E-Mail-Verlauf ohne sichere Antwortadresse von fremdem Absender', $subject, $sender, (int) $ticket['id']);
                return 'ignored';
            }
        } else {
            $expected_recipient = strtolower($this->mailer->ticket_mailbox_reply_to($settings, $ticket));
            if ($expected_recipient === '' || ! in_array($expected_recipient, $recipients, true)) {
                $this->mark_ignored($mark_seen, 'Sicherer Dialog-Code in der Empfängeradresse fehlt oder ist ungültig', $subject, $sender, (int) $ticket['id']);
                return 'ignored';
            }

            if ($sender === '' || ($sender_key !== $requester_email && ! $is_department_sender)) {
                $this->mark_ignored($mark_seen, 'Absender stimmt nicht mit der Anfrage überein', $subject, $sender, (int) $ticket['id']);
                return 'ignored';
            }
        }

        if ($this->is_automated_message($mail, $sender, $subject)) {
            $this->mark_ignored($mark_seen, 'Automatische E-Mail oder Zustellbericht wurde nicht importiert', $subject, $sender, (int) $ticket['id']);
            return 'ignored';
        }

        $body = trim($this->clean_reply_body($mail->text_body()));
        if ($body === '' && $mail->attachments() === []) {
            $this->mark_ignored($mark_seen, 'Nachricht enthält keinen lesbaren Text', $subject, $sender, (int) $ticket['id']);
            return 'ignored';
        }
        if ($body === '') {
            $body = '(Nachricht ohne Text, nur Anhänge)';
        }

        if ($is_department_sender && ! $via_thread) {
            return $this->import_department_reply($mail, $mark_seen, $ticket, $settings, $message_id, $subject, $sender, $sender_name, $body);
        }

        $this->db->add_message(
            (int) $ticket['id'],
            'inbound',
            $sender,
            (string) $mailbox_config['email'],
            $body,
            [
                'source' => 'inbound_imap',
                'external_id' => $message_id,
                'sender_name' => $sender_name !== '' ? $sender_name : (string) $ticket['sender_name'],
                'subject' => $subject,
            ]
        );
        $this->store_attachments($mail, (int) $ticket['id']);

        if (Feuer_Kontaktform_Support_Blocklist::is_blocked($sender)) {
            $mark_seen();
            $this->db->log('inbound_mail_from_blocked_contact', 'ticket', (int) $ticket['id'], ['ticket_code' => (string) $ticket['ticket_code']]);
            return 'processed';
        }

        if ((int) $ticket['department_id'] === 0 && (string) ($ticket['origin'] ?? '') === 'direct_email') {
            // Queue "Allgemein": the default recipient hears about the reply.
            $result = $this->mailer->send_direct_email_update($ticket, $settings, $body);
        } else {
            $department = $this->db->get_department((int) $ticket['department_id']);
            $topic = $department ? $this->mailer->department_topic($ticket, $department, $settings) : null;
            if (! $department || ! $topic) {
                $this->db->log('inbound_mail_notification_failed', 'ticket', (int) $ticket['id'], [
                    'message' => 'Abteilung oder Thema wurde nicht gefunden.',
                ]);
                $mark_seen();
                return 'failed';
            }

            $result = $this->mailer->send_department_update($ticket, $department, $topic, $settings, $body);
        }

        $this->db->record_delivery_attempt(
            (int) $ticket['id'],
            (string) ($result['recipient'] ?? $department_email),
            $result
        );
        $mark_seen();

        $this->db->log(
            ! empty($result['success']) ? 'inbound_mail_imported' : 'inbound_mail_notification_failed',
            'ticket',
            (int) $ticket['id'],
            [
                'message_id' => $message_id,
                'sender' => $sender,
                'notification' => (string) ($result['message'] ?? ''),
            ]
        );

        return ! empty($result['success']) ? 'processed' : 'failed';
    }

    private function import_new_direct_email(
        Feuer_Kontaktform_Support_Mime_Message $mail,
        callable $mark_seen,
        array $settings,
        string $message_id,
        string $subject,
        string $sender,
        string $sender_name,
        array $recipients,
        array $mailbox_config
    ): string {
        if (empty($settings['direct_email_enabled'])) {
            $this->mark_ignored($mark_seen, 'Direkte E-Mail-Anfragen sind deaktiviert', $subject, $sender);
            return 'ignored';
        }

        $mailbox = strtolower(sanitize_email((string) ($mailbox_config['email'] ?? '')));
        // support@… and its plus addresses (support+vertrieb@…) both count.
        if ($mailbox === '' || ! Feuer_Kontaktform_Support_Routing::addressed_to($recipients, $mailbox)) {
            $this->mark_ignored($mark_seen, 'Die Nachricht wurde nicht direkt an das Ticket-Postfach adressiert', $subject, $sender);
            return 'ignored';
        }

        if (stripos($subject, 'Anfrage Nr.') !== false) {
            $this->mark_ignored($mark_seen, 'Die Anfrage Nr. im Betreff ist unvollständig oder ungültig', $subject, $sender);
            return 'ignored';
        }

        if ($sender === '' || $this->is_automated_message($mail, $sender, $subject)) {
            $this->mark_ignored($mark_seen, 'Automatische E-Mail, Zustellbericht oder ungültiger Absender', $subject, $sender);
            return 'ignored';
        }

        $recipient = $this->mailer->direct_email_recipient($settings);
        $blocked_candidates = [
            $recipient,
            $settings['from_email'] ?? '',
        ];
        foreach ($this->mailboxes($settings) as $configured_mailbox) {
            $blocked_candidates[] = (string) ($configured_mailbox['email'] ?? '');
        }

        $blocked_senders = array_filter(array_map(
            static fn($email): string => strtolower(sanitize_email((string) $email)),
            $blocked_candidates
        ));
        if (in_array(strtolower($sender), $blocked_senders, true)) {
            $this->mark_ignored($mark_seen, 'Interne Absenderadresse wurde zum Schutz vor einer E-Mail-Schleife abgewiesen', $subject, $sender);
            return 'ignored';
        }

        $body = trim($mail->text_body());
        if ($body === '') {
            $this->mark_ignored($mark_seen, 'Nachricht enthält keinen lesbaren Text', $subject, $sender);
            return 'ignored';
        }

        $body = function_exists('mb_substr') ? mb_substr($body, 0, 50000) : substr($body, 0, 50000);

        // Routing at intake: support+<Kurzname>@… goes to that department, everything else to "Allgemein".
        $mailbox_emails = array_map(
            static fn (array $m): string => strtolower(sanitize_email((string) ($m['email'] ?? ''))),
            $this->mailboxes($settings)
        );
        $department = Feuer_Kontaktform_Support_Routing::department_for_recipients($recipients, $mailbox_emails, $this->db->get_departments(true));
        $department_id = $department ? (int) $department['id'] : 0;
        $topic_id = $department ? Feuer_Kontaktform_Support_Routing::topic_for_department($department_id, $this->db->get_topics($department_id, true)) : 0;

        $ticket_code = $this->db->generate_ticket_code();
        $ticket = [
            'ticket_code' => $ticket_code,
            'origin' => 'direct_email',
            'status' => $department ? 'open' : 'quarantined',
            'department_id' => $department_id,
            'topic_id' => $topic_id,
            'subject' => $subject !== '' ? $subject : 'E-Mail ohne Betreff',
            'sender_name' => $sender_name !== '' ? $sender_name : $sender,
            'sender_email' => $sender,
            'sender_phone' => '',
            'message' => $body,
            'fields' => [
                'email' => $sender,
                'nachricht' => $body,
            ],
            'privacy_required' => false,
            'privacy_accepted' => false,
            'privacy_version' => 'direkter E-Mail-Eingang',
            'privacy_url' => '',
            'consent_text' => 'Die Nachricht wurde vom Absender direkt an das Ticket-Postfach gesendet.',
            'ip_address' => '',
            'visitor_cookie' => '',
            'browser' => '',
            'device_type' => 'E-Mail',
            'user_agent' => '',
            'captcha_required' => false,
            'recipient_email' => $department ? sanitize_email((string) $department['email']) : $recipient,
            'source' => 'direct_email',
            'external_id' => $message_id,
            'sender_name_original' => $sender_name,
            'original_subject' => $subject,
        ];

        $ticket_id = $this->db->create_ticket($ticket);
        if ($ticket_id <= 0) {
            $this->db->log('direct_email_ticket_failed', 'mailbox', 0, [
                'sender' => $sender,
                'subject' => $subject,
                'message_id' => $message_id,
            ]);
            return 'failed';
        }

        $this->store_attachments($mail, $ticket_id);
        $mark_seen();

        if (Feuer_Kontaktform_Support_Blocklist::is_blocked($sender)) {
            $this->db->log('inbound_mail_from_blocked_contact', 'ticket', $ticket_id, ['ticket_code' => $ticket_code]);
            return 'processed';
        }

        if ($department) {
            return $this->notify_routed_department($ticket_id, $department, $settings, $ticket_code, $sender, $message_id);
        }

        $this->db->log(
            'direct_email_ticket_quarantined',
            'ticket',
            $ticket_id,
            [
                'ticket_code' => $ticket_code,
                'sender' => $sender,
                'recipient' => '',
                'message_id' => $message_id,
                'message' => 'E-Mail ohne Abteilungsadresse liegt in der Warteschlange „Allgemein“ (Quarantäne, ohne Autoantwort).',
            ]
        );
        do_action(Feuer_Kontaktform_Support_Routing::UNROUTED_ACTION, $ticket_id);

        return 'processed';
    }

    /** Sends the new routed ticket with the protected link to its department. */
    private function notify_routed_department(int $ticket_id, array $department, array $settings, string $ticket_code, string $sender, string $message_id): string
    {
        $ticket = $this->db->get_ticket($ticket_id);
        $result = ['success' => false, 'message' => 'Anfrage wurde nach dem Speichern nicht gefunden.', 'recipient' => ''];
        if ($ticket) {
            $topic = $this->mailer->department_topic($ticket, $department, $settings);
            $result = $this->mailer->send_ticket($ticket, $department, $topic, $settings, false);
        }
        $this->db->record_delivery_attempt($ticket_id, (string) (($result['recipient'] ?? '') ?: $department['email']), $result);
        $this->db->log('direct_email_ticket_routed', 'ticket', $ticket_id, [
            'ticket_code' => $ticket_code,
            'sender' => $sender,
            'department' => (string) $department['name'],
            'message_id' => $message_id,
            'notification' => (string) ($result['message'] ?? ''),
        ]);

        // The ticket is saved either way; a failed notice shows in the desk and can be resent.
        return 'processed';
    }

    /** @return string[] E-mail addresses of team members (roles that may see tickets). */
    private function team_emails(): array
    {
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }
        $access = new Feuer_Kontaktform_Support_Access($this->db);
        $users = get_users(['role__in' => $access->team_roles(), 'fields' => ['user_email']]);
        $cache = [];
        foreach (is_array($users) ? $users : [] as $user) {
            $email = strtolower(sanitize_email((string) ($user->user_email ?? '')));
            if ($email !== '') {
                $cache[] = $email;
            }
        }
        return $cache;
    }

    private function import_department_reply(
        Feuer_Kontaktform_Support_Mime_Message $mail,
        callable $mark_seen,
        array $ticket,
        array $settings,
        string $message_id,
        string $subject,
        string $sender,
        string $sender_name,
        string $body
    ): string {
        $result = $this->mailer->send_admin_reply($ticket, $settings, $body);
        if (empty($result['success'])) {
            $this->db->log('inbound_department_reply_failed', 'ticket', (int) $ticket['id'], [
                'sender' => $sender,
                'message_id' => $message_id,
                'message' => (string) ($result['message'] ?? ''),
            ]);
            return 'failed';
        }

        $this->db->add_message(
            (int) $ticket['id'],
            'outbound',
            $sender,
            (string) $ticket['sender_email'],
            $body,
            [
                'source' => 'inbound_imap_department_reply',
                'external_id' => $message_id,
                'actor_name' => $sender_name !== '' ? $sender_name : (string) $ticket['department_name'],
                'actor_email' => $sender,
                'subject' => $subject,
            ]
        );
        $this->store_attachments($mail, (int) $ticket['id']);
        $this->db->confirm_delivery((int) $ticket['id']);
        $mark_seen();
        $this->db->log('inbound_department_reply_imported', 'ticket', (int) $ticket['id'], [
            'sender' => $sender,
            'recipient' => (string) $ticket['sender_email'],
            'message_id' => $message_id,
        ]);

        return 'processed';
    }

    /** Saves the attachments of a mail to the ticket's latest message. */
    private function store_attachments(Feuer_Kontaktform_Support_Mime_Message $mail, int $ticket_id): void
    {
        $attachments = $mail->attachments();
        if ($attachments === [] || $ticket_id <= 0) {
            return;
        }

        $message_id = $this->db->get_latest_message_id($ticket_id);
        $stored = 0;
        $skipped = [];
        foreach ($attachments as $attachment) {
            $size = strlen($attachment['content']);
            // Small inline images are usually logos in e-mail signatures.
            if ($attachment['inline'] && str_starts_with($attachment['mime_type'], 'image/') && $size < 30000) {
                continue;
            }
            $name = sanitize_file_name($attachment['name']) ?: 'anhang';
            if ($stored >= Feuer_Kontaktform_Support_Attachments::max_per_message() || ! Feuer_Kontaktform_Support_Attachments::is_allowed($name, $size)) {
                $skipped[] = $name;
                continue;
            }
            $path = Feuer_Kontaktform_Support_Attachments::write($attachment['content']);
            if ($path === '') {
                $skipped[] = $name;
                continue;
            }
            $this->db->add_attachment($ticket_id, $message_id, $name, $path, $attachment['mime_type'], $size);
            $stored++;
        }

        if ($skipped !== []) {
            $this->db->log('inbound_attachments_skipped', 'ticket', $ticket_id, ['files' => implode(', ', array_slice($skipped, 0, 20))]);
        }
    }

    private function mark_ignored(callable $mark_seen, string $reason, string $subject, string $sender, int $ticket_id = 0): void
    {
        $mark_seen();
        $this->db->log('inbound_mail_ignored', $ticket_id > 0 ? 'ticket' : 'mailbox', $ticket_id, [
            'reason' => $reason,
            'subject' => $subject,
            'sender' => $sender,
        ]);
    }

    private function clean_reply_body(string $body): string
    {
        $lines = preg_split('/\R/u', str_replace("\0", '', $body)) ?: [];
        $clean = [];

        foreach ($lines as $line) {
            $trimmed = trim((string) $line);
            if (
                preg_match('/^(Am .+ schrieb .+:|On .+ wrote:|Von:\s|From:\s|-{2,}\s*(Original|Ursprüngliche) Nachricht)/ui', $trimmed)
            ) {
                break;
            }

            if (str_starts_with($trimmed, '>')) {
                continue;
            }

            $clean[] = rtrim((string) $line);
        }

        return trim(implode("\n", $clean));
    }

    private function ticket_code_from_subject(string $subject): string
    {
        return preg_match('/\[Anfrage Nr\.\s*(\d{8})\]/ui', $subject, $matches)
            ? (string) $matches[1]
            : '';
    }

    private function ticket_code_from_recipients(array $recipients, array $settings): string
    {
        $base_email = strtolower(sanitize_email((string) ($settings['ticket_mailbox_email'] ?? '')));
        [$local, $domain] = array_pad(explode('@', $base_email, 2), 2, '');
        if ($local === '' || $domain === '') {
            return '';
        }

        $pattern = '/^'
            . preg_quote($local, '/')
            . '\+fkt-(\d{8})-[a-f0-9]{16}@'
            . preg_quote($domain, '/')
            . '$/i';

        foreach ($recipients as $recipient) {
            if (preg_match($pattern, strtolower((string) $recipient), $matches)) {
                return (string) $matches[1];
            }
        }

        return '';
    }

    private function is_automated_message(Feuer_Kontaktform_Support_Mime_Message $mail, string $sender, string $subject): bool
    {
        $sender = strtolower($sender);
        if (
            preg_match('/(^|[._-])(mailer-daemon|postmaster|no-?reply)([._@+-]|$)/i', $sender)
            || preg_match('/^(undeliverable|delivery status notification|mail delivery failed|abwesenheitsnotiz|automatic reply|automatische antwort)\b/ui', trim($subject))
        ) {
            return true;
        }

        return $mail->is_automated();
    }

    private function mailboxes(array $settings): array
    {
        $mailboxes = $this->db->normalize_ticket_mailboxes($settings);

        return array_values(array_filter($mailboxes, static function (array $mailbox): bool {
            return sanitize_email((string) ($mailbox['email'] ?? '')) !== ''
                && trim((string) ($mailbox['host'] ?? '')) !== ''
                && trim((string) ($mailbox['username'] ?? '')) !== ''
                && trim((string) ($mailbox['password'] ?? '')) !== ''
                && trim((string) ($mailbox['folder'] ?? '')) !== '';
        }));
    }

    private function configuration_error(array $settings): string
    {
        if (empty($settings['ticket_mailbox_enabled'])) {
            return 'Das Ticket-Postfach ist deaktiviert.';
        }

        if ($this->mailboxes($settings) === []) {
            return 'Es ist kein vollständig konfiguriertes Ticket-Postfach vorhanden.';
        }

        return '';
    }
}
