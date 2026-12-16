<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Blockierte Kontakte: Neue Nachrichten von diesen Adressen landen im Spam,
 * ohne Benachrichtigung, Weiterleitung und Autoantwort. Der Absender erfährt
 * davon nichts.
 */
final class Feuer_Kontaktform_Support_Blocklist
{
    public const OPTION = 'feuer_kontaktform_blocked_contacts';
    public const PAGE_SLUG = 'feuer-kontaktform-blocked';
    public const BLOCKED_ACTION = 'feuer_kontaktform_contact_blocked';

    /** @var callable(string):bool|null */
    private $is_internal;

    /** @param callable(string):bool|null $is_internal Ob eine Adresse zum eigenen Team oder zur Website gehört. */
    public function __construct(
        private Feuer_Kontaktform_Support_Ticket_Store $store,
        private Feuer_Kontaktform_Support_Ticket_Service $tickets,
        ?callable $is_internal = null
    ) {
        $this->is_internal = $is_internal;
    }

    private static function key(string $email): string
    {
        return strtolower(sanitize_email($email));
    }

    /** @return array<string,array{at:string,by:int}> Adresse => Zeitpunkt und Benutzer. */
    public static function all(): array
    {
        $list = get_option(self::OPTION, []);
        return is_array($list) ? $list : [];
    }

    public static function is_blocked(string $email): bool
    {
        $key = self::key($email);
        return $key !== '' && isset(self::all()[$key]);
    }

    /** Entfernt die Adresse ohne Protokoll, zum Beispiel bei einer Löschanfrage. */
    public static function forget(string $email): bool
    {
        $list = self::all();
        $key = self::key($email);
        if ($key === '' || ! isset($list[$key])) {
            return false;
        }
        unset($list[$key]);
        update_option(self::OPTION, $list, false);

        return true;
    }

    /**
     * Blockiert den Absender einer Anfrage und legt die Anfrage in den Spam.
     *
     * @return array{success:bool,message:string}
     */
    public function block(int $ticket_id, int $actor_id): array
    {
        $ticket = $this->store->get_ticket($ticket_id);
        $key = self::key((string) ($ticket['sender_email'] ?? ''));
        if (! $ticket || $key === '') {
            return ['success' => false, 'message' => 'Diese Anfrage hat keine E-Mail-Adresse, die sich blockieren lässt.'];
        }
        if ($this->is_internal && ($this->is_internal)($key)) {
            return ['success' => false, 'message' => 'Diese Adresse gehört zum Team oder zu einer Abteilung und lässt sich nicht blockieren.'];
        }

        $new = ! self::is_blocked($key);
        if ($new) {
            $list = self::all();
            $list[$key] = ['at' => current_time('mysql'), 'by' => $actor_id];
            update_option(self::OPTION, $list, false);
            if (! self::is_blocked($key)) {
                return ['success' => false, 'message' => 'Der Kontakt konnte nicht blockiert werden.'];
            }
            $this->store->log('contact_blocked', 'ticket', $ticket_id, ['actor_id' => $actor_id]);
        }
        if ($this->tickets->can_apply($ticket, 'spam')) {
            $this->tickets->apply($ticket_id, 'spam', $actor_id);
        }
        if ($new) {
            do_action(self::BLOCKED_ACTION, $ticket_id, $actor_id);
        }

        return ['success' => true, 'message' => 'Kontakt blockiert. Neue Nachrichten landen im Spam.'];
    }

    /** Hebt die Blockierung auf; Anfragen bleiben, wo sie sind. */
    public function unblock(string $email, int $actor_id): bool
    {
        if (! self::forget($email)) {
            return false;
        }
        $this->store->log('contact_unblocked', 'ticket', 0, ['actor_id' => $actor_id]);

        return true;
    }

    /**
     * E-Mail an die Administratoren nach dem Blockieren.
     *
     * @return array{subject:string,body:string}
     */
    public static function notice(array $ticket, string $site_name, string $actor_name, string $desk_url): array
    {
        // Name und Betreff stammen vom Absender: Zeilenumbrüche entfernen.
        $line = static fn (string $text): string => trim((string) preg_replace('/\s+/u', ' ', $text));
        $email = self::key((string) ($ticket['sender_email'] ?? ''));

        return [
            'subject' => '[' . $line($site_name) . '] Kontakt blockiert: ' . $email,
            'body' => "Ein Kontakt wurde blockiert. Neue Nachrichten von dieser Adresse landen ab jetzt im Spam, ohne Benachrichtigung und ohne Autoantwort.\n\n"
                . 'Adresse: ' . $email . "\n"
                . 'Name: ' . ($line((string) ($ticket['sender_name'] ?? '')) ?: '–') . "\n"
                . 'Anfrage: #' . (string) ($ticket['ticket_code'] ?? '') . "\n"
                . 'Betreff: ' . ($line((string) ($ticket['subject'] ?? '')) ?: '–') . "\n"
                . 'Blockiert von: ' . ($line($actor_name) ?: '–') . "\n\n"
                . "Anfrage im Ticket-Desk:\n" . $desk_url . "\n\n"
                . "Blockierung aufheben:\n" . admin_url('admin.php?page=' . self::PAGE_SLUG),
        ];
    }
}
