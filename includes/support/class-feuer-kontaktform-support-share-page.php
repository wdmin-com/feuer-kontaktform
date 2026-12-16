<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Vorschauseite für eine Anfrage.
 *
 * - Der Link aus der E-Mail an das Team öffnet sich 12 Stunden ohne Anmeldung,
 *   danach nur noch angemeldet.
 * - Auf der Seite erstellt das Team weitere Links zum Teilen und legt fest, wie
 *   lange sie von außen funktionieren. Sie lassen sich vorzeitig beenden.
 * - Ohne Anmeldung sieht man Nachricht und Verlauf, aber keine Kontaktdaten und
 *   keine internen Notizen.
 * - Antworten, Spam, Archiv und Papierkorb gehen nur angemeldet und mit dem
 *   Recht „Anfragen beantworten“. Ein weitergegebener Link ändert also nichts.
 *
 * In der Datenbank liegt nur der Hash des Schlüssels.
 */
final class Feuer_Kontaktform_Support_Share_Page
{
    public const ACTION = 'feuer_ticket_preview';
    public const MAIL_HOURS = 12;

    /** Auswahl beim Teilen: Stunden => Beschriftung. */
    public const SHARE_HOURS = [
        1 => '1 Stunde',
        12 => '12 Stunden',
        24 => '1 Tag',
        72 => '3 Tage',
        168 => '7 Tage',
        336 => '14 Tage',
        720 => '30 Tage',
    ];

    private const MAX_REPLY_LENGTH = 10000;

    /** Felder, die schon an anderer Stelle der Seite stehen oder Kontaktdaten sind. */
    private const HIDDEN_FIELDS = ['titel', 'vorname', 'nachname', 'email', 'telefon', 'nachricht'];

    /** Aktion => [Beschriftung, Symbol, Meldung danach]. */
    private const BUTTONS = [
        'resolve' => ['Erledigt', 'yes-alt', 'Die Anfrage ist erledigt.'],
        'archive' => ['Archivieren', 'archive', 'Die Anfrage wurde archiviert.'],
        'spam' => ['Spam', 'shield', 'Die Anfrage wurde als Spam markiert.'],
        'unspam' => ['Kein Spam', 'undo', 'Die Anfrage wurde wiederhergestellt.'],
        'unarchive' => ['Wiederherstellen', 'undo', 'Die Anfrage wurde wiederhergestellt.'],
        'untrash' => ['Wiederherstellen', 'undo', 'Die Anfrage wurde wiederhergestellt.'],
        'trash' => ['Papierkorb', 'trash', 'Die Anfrage liegt jetzt im Papierkorb.'],
    ];

    public function __construct(
        private Feuer_Kontaktform_Support_Ticket_Store $store,
        private Feuer_Kontaktform_Support_Access $access,
        private Feuer_Kontaktform_Support_Ticket_Service $tickets,
        private Feuer_Kontaktform_Support_Rest $rest,
        private ?Feuer_Kontaktform_Support_Blocklist $blocklist = null
    ) {
    }

    public function register(): void
    {
        add_action('admin_post_' . self::ACTION, [$this, 'page']);
        add_action('admin_post_nopriv_' . self::ACTION, [$this, 'page']);
    }

    /* ------------------------------------------------------------------ */
    /* Link                                                               */
    /* ------------------------------------------------------------------ */

    private static function hash(string $token): string
    {
        return hash_hmac('sha256', $token, wp_salt('auth') . '|fk-share');
    }

    /** Link für E-Mails an das Team, oder '' wenn er nicht gespeichert werden konnte. */
    public function create_url(int $ticket_id, ?int $now = null): string
    {
        return $this->issue($ticket_id, 'mail', self::MAIL_HOURS, 0, $now);
    }

    /**
     * Neuer Link zum Teilen, nur für das Team und nur mit einer Dauer aus der Auswahl.
     *
     * @return array{url:string,error:string}
     */
    public function share(array $ticket, int $hours, ?int $now = null): array
    {
        if (! $this->can_share($ticket)) {
            return ['url' => '', 'error' => 'Diese Anfrage können Sie nicht teilen.'];
        }
        if (! isset(self::SHARE_HOURS[$hours])) {
            return ['url' => '', 'error' => 'Bitte wählen Sie, wie lange der Link gelten soll.'];
        }
        $url = $this->issue((int) $ticket['id'], 'share', $hours, get_current_user_id(), $now);

        return ['url' => $url, 'error' => $url === '' ? 'Der Link konnte nicht erstellt werden. Bitte versuchen Sie es noch einmal.' : ''];
    }

    public function can_share(array $ticket): bool
    {
        return $this->access->can(Feuer_Kontaktform_Support_Access::TICKETS_REPLY)
            && ! in_array((string) $ticket['status'], ['spam', 'trash'], true);
    }

    private function issue(int $ticket_id, string $kind, int $hours, int $user_id, ?int $now): string
    {
        try {
            $token = bin2hex(random_bytes(32));
        } catch (Throwable $exception) {
            return '';
        }
        $expires = ($now ?? time()) + $hours * HOUR_IN_SECONDS;
        if ($ticket_id <= 0 || ! $this->store->add_share_link($ticket_id, self::hash($token), gmdate('Y-m-d H:i:s', $expires), $kind, $user_id)) {
            return '';
        }
        $this->store->log('ticket_share_link_created', 'ticket', $ticket_id, ['kind' => $kind, 'expires_at' => gmdate(DATE_ATOM, $expires)]);

        return self::url($token);
    }

    private static function url(string $token): string
    {
        return add_query_arg('schluessel', $token, admin_url('admin-post.php?action=' . self::ACTION));
    }

    /** Dieselbe Seite aus dem Ticket-Desk, immer nur angemeldet. */
    public static function team_url(int $ticket_id): string
    {
        return add_query_arg('anfrage', (string) $ticket_id, admin_url('admin-post.php?action=' . self::ACTION));
    }

    /** Absatz für Benachrichtigungen; leer ohne Link. */
    public static function mail_hint(string $preview_url): string
    {
        return $preview_url === '' ? '' : 'Nachricht ansehen (' . self::MAIL_HOURS . " Stunden ohne Anmeldung, danach mit Anmeldung):\n" . $preview_url . "\n\n";
    }

    /**
     * Anfrage zu einem Schlüssel. Nach Ablauf kommt nur noch das Team weiter.
     * Auch Spam und Papierkorb sieht nur das Team, damit ein geteilter Link dort endet.
     *
     * @return array{ticket:array,expires:int}|null
     */
    public function resolve(string $token, ?int $now = null): ?array
    {
        if (! preg_match('/^[a-f0-9]{64}$/', $token)) {
            return null;
        }
        $link = $this->store->find_share_link(self::hash($token));
        $expires = $link ? (int) strtotime((string) $link['expires_at'] . ' UTC') : 0;
        $is_team = $this->access->can(Feuer_Kontaktform_Support_Access::TICKETS_VIEW);
        if (! $link || ($expires <= ($now ?? time()) && ! $is_team)) {
            return null;
        }
        $ticket = $this->store->get_ticket((int) $link['ticket_id']);
        if (! $ticket) {
            return null;
        }
        if (in_array((string) $ticket['status'], ['spam', 'trash'], true) && ! $is_team) {
            return null;
        }

        return ['ticket' => $ticket, 'expires' => $expires];
    }

    /** @return string[] Aktionen, die der aktuelle Benutzer hier ausführen darf. */
    public function available_actions(array $ticket): array
    {
        if (! $this->access->can(Feuer_Kontaktform_Support_Access::TICKETS_REPLY)) {
            return [];
        }

        return array_values(array_filter(array_keys(self::BUTTONS), fn (string $action): bool => $this->tickets->can_apply($ticket, $action)));
    }

    public function can_block(array $ticket): bool
    {
        return $this->blocklist !== null
            && $this->access->can(Feuer_Kontaktform_Support_Access::TICKETS_REPLY)
            && (string) ($ticket['sender_email'] ?? '') !== '';
    }

    public function can_reply(array $ticket): bool
    {
        return $this->access->can(Feuer_Kontaktform_Support_Access::TICKETS_REPLY)
            && Feuer_Kontaktform_Support_Ticket_Service::is_active_status((string) $ticket['status'])
            && (string) ($ticket['sender_email'] ?? '') !== '';
    }

    /**
     * Führt eine Aktion oder Antwort aus; der Nonce ist schon geprüft.
     *
     * @return array{done:string,error:string} Schlüssel der Erfolgsmeldung oder Fehlertext.
     */
    public function handle(array $ticket, string $operation, string $message = '', int $link_id = 0): array
    {
        $ticket_id = (int) $ticket['id'];
        if ($operation === 'reply') {
            if (! $this->can_reply($ticket)) {
                return ['done' => '', 'error' => 'Diese Anfrage können Sie hier nicht beantworten.'];
            }
            if ((function_exists('mb_strlen') ? mb_strlen($message) : strlen($message)) > self::MAX_REPLY_LENGTH) {
                return ['done' => '', 'error' => 'Die Antwort ist zu lang. Erlaubt sind höchstens 10.000 Zeichen.'];
            }
            $error = $this->rest->send_reply($ticket_id, $message);
            if ($error) {
                return ['done' => '', 'error' => $error->get_error_message()];
            }
            // Wie im Ticket-Desk: Nach der Antwort ist der Absender dran.
            $this->tickets->apply($ticket_id, 'pending', get_current_user_id());
            return ['done' => 'reply', 'error' => ''];
        }

        if ($operation === 'end_share') {
            if (! $this->access->can(Feuer_Kontaktform_Support_Access::TICKETS_REPLY) || ! $this->store->delete_share_link($ticket_id, $link_id)) {
                return ['done' => '', 'error' => 'Der Link konnte nicht beendet werden.'];
            }
            $this->store->log('ticket_share_link_ended', 'ticket', $ticket_id);
            return ['done' => 'end_share', 'error' => ''];
        }

        if (in_array($operation, ['block', 'unblock'], true)) {
            if (! $this->can_block($ticket)) {
                return ['done' => '', 'error' => 'Diesen Kontakt können Sie nicht blockieren.'];
            }
            if ($operation === 'unblock') {
                $this->blocklist->unblock((string) $ticket['sender_email'], get_current_user_id());
                return ['done' => 'unblock', 'error' => ''];
            }
            $result = $this->blocklist->block($ticket_id, get_current_user_id());
            return $result['success'] ? ['done' => 'block', 'error' => ''] : ['done' => '', 'error' => $result['message']];
        }

        if (! in_array($operation, $this->available_actions($ticket), true)) {
            return ['done' => '', 'error' => 'Diese Aktion ist für die Anfrage nicht möglich.'];
        }
        $result = $this->tickets->apply($ticket_id, $operation, get_current_user_id());

        return $result['success'] ? ['done' => $operation, 'error' => ''] : ['done' => '', 'error' => 'Die Anfrage konnte nicht aktualisiert werden.'];
    }

    /* ------------------------------------------------------------------ */
    /* Seite                                                              */
    /* ------------------------------------------------------------------ */

    public function page(): void
    {
        $token = strtolower(trim((string) wp_unslash($_REQUEST['schluessel'] ?? '')));
        $team_ticket = $token === '' ? absint($_REQUEST['anfrage'] ?? 0) : 0;
        $self_url = $team_ticket > 0 ? self::team_url($team_ticket) : self::url($token);
        if ($team_ticket > 0) {
            $ticket = $this->access->can(Feuer_Kontaktform_Support_Access::TICKETS_VIEW) ? $this->store->get_ticket($team_ticket) : null;
            $found = $ticket ? ['ticket' => $ticket, 'expires' => 0] : null;
        } else {
            $found = $this->resolve($token);
        }
        if (! $found) {
            $this->output(403, 'Anmeldung nötig', $this->unavailable_html($self_url));
        }
        $ticket = $found['ticket'];
        $shared_url = '';
        $error = '';
        $draft = '';

        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
            $draft = sanitize_textarea_field((string) wp_unslash($_POST['fk_message'] ?? ''));
            if (! wp_verify_nonce((string) wp_unslash($_POST['_wpnonce'] ?? ''), self::ACTION . '_' . (int) $ticket['id'])) {
                $error = 'Die Sitzung ist abgelaufen. Bitte versuchen Sie es noch einmal.';
            } elseif (sanitize_key((string) wp_unslash($_POST['fk_operation'] ?? '')) === 'share') {
                // Keine Umleitung: Der Schlüssel ist nur hier im Klartext bekannt.
                $result = $this->share($ticket, absint($_POST['fk_hours'] ?? 0));
                $shared_url = $result['url'];
                $error = $result['error'];
            } else {
                $result = $this->handle($ticket, sanitize_key((string) wp_unslash($_POST['fk_operation'] ?? '')), $draft, absint($_POST['fk_link'] ?? 0));
                if ($result['done'] !== '') {
                    // Nach dem Absenden umleiten, damit Neuladen nichts doppelt sendet.
                    nocache_headers();
                    wp_safe_redirect(add_query_arg('meldung', $result['done'], $self_url));
                    exit;
                }
                $error = $result['error'];
                $ticket = $this->store->get_ticket((int) $ticket['id']) ?? $ticket;
            }
        }

        $done = sanitize_key((string) wp_unslash($_GET['meldung'] ?? ''));
        $notice = '';
        if ($error !== '') {
            $notice = self::notice('danger', $error);
        } elseif ($done === 'reply') {
            $notice = self::notice('success', 'Die Antwort wurde gesendet. Die Anfrage wartet jetzt auf Rückmeldung.');
        } elseif ($done === 'end_share') {
            $notice = self::notice('success', 'Der geteilte Link funktioniert nicht mehr.');
        } elseif ($done === 'block') {
            $notice = self::notice('success', 'Kontakt blockiert. Neue Nachrichten landen im Spam.');
        } elseif ($done === 'unblock') {
            $notice = self::notice('success', 'Die Blockierung wurde aufgehoben.');
        } elseif (isset(self::BUTTONS[$done])) {
            $notice = self::notice('success', self::BUTTONS[$done][2]);
        }

        $this->output(200, 'Anfrage #' . (string) $ticket['ticket_code'], $this->ticket_html($ticket, $self_url, $found['expires'], $notice, $draft, $shared_url));
    }

    public function ticket_html(array $ticket, string $self_url, int $expires, string $notice = '', string $draft = '', string $shared_url = ''): string
    {
        $is_team = $this->access->can(Feuer_Kontaktform_Support_Access::TICKETS_VIEW);
        $status = (string) $ticket['status'];
        $subject = (string) ($ticket['subject'] ?: ($ticket['topic_title'] ?? '')) ?: '(ohne Betreff)';
        $meta = array_filter([
            (string) $ticket['sender_name'],
            $is_team ? (string) $ticket['sender_email'] : '',
            $is_team ? (string) ($ticket['sender_phone'] ?? '') : '',
            (string) ($ticket['department_name'] ?? ''),
            'eingegangen ' . self::date((string) $ticket['created_at']),
        ], static fn (string $part): bool => trim($part) !== '');

        $html = '<header class="fk-share__head"><div class="fk-row"><span class="fk-mono fk-muted">#' . esc_html((string) $ticket['ticket_code']) . '</span>'
            . '<span class="fk-badge fk-badge--dot fk-status--' . esc_attr($status) . '">' . esc_html(Feuer_Kontaktform_Support_Rest::STATUS_LABELS[$status] ?? $status) . '</span></div>'
            . '<h1 class="fk-share__title">' . esc_html($subject) . '</h1>'
            . '<p class="fk-muted">' . esc_html(implode(' · ', $meta)) . '</p></header>'
            . $notice
            . $this->actions_html($ticket, $self_url, $is_team)
            . ($shared_url !== '' ? $this->shared_html($ticket, $shared_url) : '')
            . $this->share_html($ticket, $self_url)
            . $this->fields_html($ticket)
            . '<h2 class="fk-heading">Nachricht</h2>'
            . $this->messages_html($ticket, $is_team);

        if ($this->can_reply($ticket)) {
            $html .= '<form class="fk-card fk-share__reply" method="post" action="' . esc_url($self_url) . '">' . $this->form_fields($ticket)
                . '<label class="fk-label" for="fk-share-message">Antwort an ' . esc_html((string) $ticket['sender_name'] ?: (string) $ticket['sender_email']) . '</label>'
                . '<textarea id="fk-share-message" class="fk-textarea" name="fk_message" rows="7" maxlength="' . self::MAX_REPLY_LENGTH . '" required>' . esc_textarea($draft) . '</textarea>'
                . '<div class="fk-row"><button type="submit" class="fk-button fk-button--primary" name="fk_operation" value="reply">Senden</button>'
                . '<span class="fk-hint">Geht per E-Mail an den Absender.</span></div></form>';
        }

        if ($expires > time()) {
            $html .= '<p class="fk-hint">Dieser Link öffnet sich bis ' . esc_html(self::moment($expires)) . ' ohne Anmeldung. Wer ihn hat, kann die Nachricht bis dahin lesen.</p>';
        } elseif ($expires > 0) {
            $html .= '<p class="fk-hint">Dieser Link öffnet sich nur noch mit Anmeldung. Zum Weitergeben erstellen Sie einen neuen Link.</p>';
        }

        return $html;
    }

    /** Der eben erstellte Link; später lässt er sich nicht noch einmal anzeigen. */
    private function shared_html(array $ticket, string $shared_url): string
    {
        $mail = 'mailto:?subject=' . rawurlencode('Anfrage #' . (string) $ticket['ticket_code']) . '&body=' . rawurlencode($shared_url);

        return '<section class="fk-card fk-share__box" role="status"><label class="fk-label" for="fk-share-url">Neuer Link zum Teilen</label>'
            . '<input id="fk-share-url" class="fk-input" type="text" readonly value="' . esc_attr($shared_url) . '">'
            . '<div class="fk-row"><button type="button" class="fk-button fk-button--primary" data-fk-copy="Link kopiert" hidden>' . self::icon('admin-page') . '<span>Link kopieren</span></button>'
            . '<button type="button" class="fk-button" data-fk-share hidden>' . self::icon('share') . 'Weitergeben</button>'
            . '<a class="fk-button" href="' . esc_attr($mail) . '">' . self::icon('email') . 'Per E-Mail senden</a></div>'
            . '<p class="fk-hint">Kopieren Sie den Link jetzt. Er wird aus Sicherheitsgründen nur einmal angezeigt.</p></section>';
    }

    /** Teilen: Dauer wählen, neuen Link erstellen, laufende Links beenden. */
    private function share_html(array $ticket, string $self_url): string
    {
        if (! $this->can_share($ticket)) {
            return '';
        }
        $options = '';
        foreach (self::SHARE_HOURS as $hours => $label) {
            $options .= '<option value="' . $hours . '"' . ($hours === 24 ? ' selected' : '') . '>' . esc_html($label) . '</option>';
        }
        $html = '<section class="fk-card fk-share__box" id="teilen"><h2 class="fk-heading">Nachricht teilen</h2>'
            . '<p class="fk-hint">Wer den Link bekommt, liest Nachricht und Verlauf ohne Anmeldung. Kontaktdaten und interne Notizen bleiben verborgen, Anhänge lassen sich nicht öffnen.</p>'
            . '<form class="fk-share__form" method="post" action="' . esc_url($self_url) . '">' . $this->form_fields($ticket)
            . '<div class="fk-field"><label class="fk-label" for="fk-share-hours">Von außen sichtbar für</label><select id="fk-share-hours" class="fk-select" name="fk_hours">' . $options . '</select></div>'
            . '<button type="submit" class="fk-button" name="fk_operation" value="share">' . self::icon('share') . 'Link erstellen</button></form>';

        $links = '';
        foreach ($this->store->get_open_share_links((int) $ticket['id'], gmdate('Y-m-d H:i:s')) as $link) {
            $user = (int) $link['created_by'] > 0 ? get_userdata((int) $link['created_by']) : false;
            $links .= '<li><form class="fk-row" method="post" action="' . esc_url($self_url) . '">' . $this->form_fields($ticket)
                . '<input type="hidden" name="fk_link" value="' . (int) $link['id'] . '">'
                . '<span>bis ' . esc_html(self::moment((int) strtotime((string) $link['expires_at'] . ' UTC'))) . ($user ? ' · ' . esc_html((string) $user->display_name) : '') . '</span>'
                . '<button type="submit" class="fk-button fk-button--sm fk-button--danger" name="fk_operation" value="end_share">Beenden</button></form></li>';
        }

        return $html . ($links === '' ? '' : '<h3 class="fk-label">Geteilte Links</h3><ul class="fk-share__links">' . $links . '</ul>') . '</section>';
    }

    private function actions_html(array $ticket, string $self_url, bool $is_team): string
    {
        $buttons = '';
        if ($this->can_reply($ticket)) {
            $buttons .= '<a class="fk-button fk-button--primary" href="#fk-share-message">' . self::icon('email') . 'Antworten</a>';
        }
        foreach ($this->available_actions($ticket) as $action) {
            $buttons .= '<button type="submit" name="fk_operation" value="' . esc_attr($action) . '" class="fk-button' . (in_array($action, ['spam', 'trash'], true) ? ' fk-button--danger' : '') . '">'
                . self::icon(self::BUTTONS[$action][1]) . esc_html(self::BUTTONS[$action][0]) . '</button>';
        }
        if ($buttons !== '') {
            if ($this->can_block($ticket)) {
                $blocked = Feuer_Kontaktform_Support_Blocklist::is_blocked((string) $ticket['sender_email']);
                $buttons .= '<button type="submit" name="fk_operation" value="' . ($blocked ? 'unblock' : 'block') . '" class="fk-button' . ($blocked ? '' : ' fk-button--danger') . '">'
                    . self::icon($blocked ? 'undo' : 'dismiss') . ($blocked ? 'Blockierung aufheben' : 'Kontakt blockieren') . '</button>';
            }
            if ($this->can_share($ticket)) {
                $buttons .= '<a class="fk-button" href="#teilen">' . self::icon('share') . 'Teilen</a>';
            }
            $buttons = '<form class="fk-row" method="post" action="' . esc_url($self_url) . '">' . $this->form_fields($ticket) . $buttons
                . '<a class="fk-button fk-button--ghost" href="' . esc_url(Feuer_Kontaktform_Support_Notifications::desk_url((int) $ticket['id'])) . '">Im Ticket-Desk öffnen</a></form>';
        } elseif (! is_user_logged_in()) {
            $buttons = '<div class="fk-row"><a class="fk-button" href="' . esc_url(wp_login_url($self_url)) . '">' . self::icon('admin-users') . 'Zum Bearbeiten anmelden</a>'
                . '<a class="fk-button" href="' . esc_url(wp_login_url($self_url . '#teilen')) . '">' . self::icon('share') . 'Teilen</a>'
                . '<span class="fk-hint">Nur für das Team, nach der Anmeldung.</span></div>';
        } elseif ($is_team) {
            $buttons = '<p class="fk-hint">Ihr Benutzerkonto darf Anfragen ansehen, aber nicht bearbeiten oder teilen.</p>';
        }

        return $buttons;
    }

    private function form_fields(array $ticket): string
    {
        return '<input type="hidden" name="_wpnonce" value="' . esc_attr(wp_create_nonce(self::ACTION . '_' . (int) $ticket['id'])) . '">';
    }

    private function fields_html(array $ticket): string
    {
        $rows = '';
        foreach ((array) ($ticket['fields'] ?? []) as $key => $value) {
            $text = is_array($value) ? implode(', ', array_map('strval', array_filter($value, 'is_scalar'))) : (string) $value;
            if (trim($text) === '' || in_array((string) $key, self::HIDDEN_FIELDS, true)) {
                continue;
            }
            $rows .= '<div><dt>' . esc_html(ucfirst(str_replace(['_', '-'], ' ', (string) $key))) . '</dt><dd>' . esc_html($text) . '</dd></div>';
        }

        return $rows === '' ? '' : '<dl class="fk-card fk-share__fields">' . $rows . '</dl>';
    }

    private function messages_html(array $ticket, bool $is_team): string
    {
        $ticket_id = (int) $ticket['id'];
        $messages = array_filter(
            $this->store->get_ticket_messages($ticket_id),
            static fn (array $m): bool => in_array((string) ($m['direction'] ?? ''), ['inbound', 'outbound'], true) && trim((string) ($m['body'] ?? '')) !== ''
        );
        if ($messages === []) {
            $messages = [['id' => 0, 'direction' => 'inbound', 'body' => (string) $ticket['message'], 'created_at' => (string) $ticket['created_at']]];
        }

        $html = '<ol class="fk-share__messages">';
        foreach ($messages as $message) {
            $outbound = (string) $message['direction'] === 'outbound';
            $raw = json_decode((string) ($message['raw_json'] ?? ''), true);
            $name = $outbound
                ? ($is_team && ! empty($raw['actor_name']) ? (string) $raw['actor_name'] : (string) get_bloginfo('name'))
                : (string) $ticket['sender_name'];
            $html .= '<li class="fk-message' . ($outbound ? ' fk-message--outbound' : '') . '"><div class="fk-message__head"><strong>' . esc_html($name ?: 'Absender') . '</strong>'
                . '<time class="fk-muted">' . esc_html(self::date((string) $message['created_at'])) . '</time></div>'
                . '<div class="fk-message__body">' . esc_html((string) $message['body']) . '</div></li>';
        }
        $html .= '</ol>';

        $files = '';
        foreach ($this->store->get_attachments($ticket_id) as $attachment) {
            $name = esc_html((string) $attachment['file_name']);
            if ($is_team) {
                $url = add_query_arg('_wpnonce', wp_create_nonce('wp_rest'), rest_url(Feuer_Kontaktform_Support_Rest::REST_NAMESPACE . '/attachments/' . (int) $attachment['id']));
                $name = '<a href="' . esc_url($url) . '" target="_blank" rel="noopener">' . $name . '</a>';
            }
            $files .= '<li>' . $name . '</li>';
        }
        if ($files !== '') {
            $html .= '<h2 class="fk-heading">Anhänge</h2>' . ($is_team ? '' : '<p class="fk-hint">Öffnen nur nach Anmeldung.</p>') . '<ul class="fk-share__files">' . $files . '</ul>';
        }

        return $html;
    }

    private function unavailable_html(string $self_url): string
    {
        if (! is_user_logged_in()) {
            return '<header class="fk-share__head"><h1 class="fk-share__title">Anmeldung nötig</h1></header>'
                . '<p>Der Link ist ohne Anmeldung nicht mehr gültig. Als Teammitglied melden Sie sich an, sonst bitten Sie um einen neuen Link.</p>'
                . '<div class="fk-row"><a class="fk-button fk-button--primary" href="' . esc_url(wp_login_url($self_url)) . '">' . self::icon('admin-users') . 'Anmelden</a></div>';
        }

        return '<header class="fk-share__head"><h1 class="fk-share__title">Anfrage nicht verfügbar</h1></header>'
            . '<p>Der Link ist ungültig, oder Ihr Benutzerkonto darf diese Anfrage nicht ansehen.</p>'
            . '<div class="fk-row"><a class="fk-button" href="' . esc_url(admin_url('admin.php?page=' . Feuer_Kontaktform_Support_Desk_Page::DESK_SLUG)) . '">Zum Ticket-Desk</a>'
            . '<span class="fk-hint">Nur für das Team, mit Anmeldung.</span></div>';
    }

    /** @return never */
    private function output(int $status, string $title, string $content): void
    {
        status_header($status);
        nocache_headers();
        header('Content-Type: text/html; charset=UTF-8');
        header('Referrer-Policy: no-referrer');
        header('X-Robots-Tag: noindex, nofollow, noarchive');
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header("Content-Security-Policy: default-src 'none'; style-src 'self' https:; img-src data:; script-src " . self::script_origin() . "; font-src 'self' https: data:; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");

        $styles = '<link rel="stylesheet" href="' . esc_url(includes_url('css/dashicons.min.css')) . '">';
        foreach (['fk-tokens', 'fk-components', 'fk-share'] as $name) {
            $styles .= '<link rel="stylesheet" href="' . esc_url(FEUER_KONTAKTFORM_URL . 'assets/css/' . $name . '.css?ver=' . FEUER_KONTAKTFORM_VERSION) . '">';
        }
        $site = esc_html((string) get_bloginfo('name'));
        echo '<!DOCTYPE html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex, nofollow"><title>' . esc_html($title) . ' – ' . $site . '</title>' . $styles . '</head>'
            . '<body class="fk-ui fk-share"><main class="fk-share__main"><p class="fk-muted">' . $site . '</p>' . $content . '</main><script src="' . esc_url(FEUER_KONTAKTFORM_URL . 'assets/js/fk-share.js?ver=' . FEUER_KONTAKTFORM_VERSION) . '"></script></body></html>';
        exit;
    }

    /** Erlaubt nur Skripte von dem Server, auf dem das Plugin liegt. */
    private static function script_origin(): string
    {
        $url = wp_parse_url(FEUER_KONTAKTFORM_URL);
        return "'self'" . (isset($url['scheme'], $url['host']) ? ' ' . $url['scheme'] . '://' . $url['host'] . (isset($url['port']) ? ':' . $url['port'] : '') : '');
    }

    private static function moment(int $timestamp): string
    {
        return (string) wp_date('d.m.Y, H:i', $timestamp) . ' Uhr';
    }

    private static function icon(string $name): string
    {
        return '<span class="dashicons dashicons-' . esc_attr($name) . '" aria-hidden="true"></span>';
    }

    private static function notice(string $tone, string $text): string
    {
        return '<div class="fk-notice fk-notice--' . esc_attr($tone) . '" role="' . ($tone === 'danger' ? 'alert' : 'status') . '"><div>' . esc_html($text) . '</div></div>';
    }

    private static function date(string $mysql): string
    {
        $date = $mysql !== '' ? date_create_immutable($mysql, wp_timezone()) : false;
        return $date ? $date->format('d.m.Y, H:i') . ' Uhr' : '–';
    }
}
