<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Vorschauseite für eine Anfrage: Der Link steht in den Benachrichtigungen an
 * das Team, gilt 3 Tage und darf zum Ansehen weitergegeben werden.
 *
 * - Wer den Link hat, liest die Nachricht und den Verlauf (ohne Kontaktdaten
 *   und ohne interne Notizen).
 * - Antworten, Spam, Archiv und Papierkorb gehen nur angemeldet und mit dem
 *   Recht „Anfragen beantworten“. Ein weitergegebener Link ändert also nichts.
 *
 * In der Datenbank liegt nur der Hash des Schlüssels.
 */
final class Feuer_Kontaktform_Support_Share_Page
{
    public const ACTION = 'feuer_ticket_preview';
    public const VALID_DAYS = 3;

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
        private Feuer_Kontaktform_Support_Rest $rest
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

    /** Neuer Link für eine Anfrage, oder '' wenn er nicht gespeichert werden konnte. */
    public function create_url(int $ticket_id, ?int $now = null): string
    {
        try {
            $token = bin2hex(random_bytes(32));
        } catch (Throwable $exception) {
            return '';
        }
        $expires = ($now ?? time()) + self::VALID_DAYS * DAY_IN_SECONDS;
        if ($ticket_id <= 0 || ! $this->store->add_share_link($ticket_id, self::hash($token), gmdate('Y-m-d H:i:s', $expires))) {
            return '';
        }
        $this->store->log('ticket_share_link_created', 'ticket', $ticket_id, ['expires_at' => gmdate(DATE_ATOM, $expires)]);

        return self::url($token);
    }

    private static function url(string $token): string
    {
        return add_query_arg('schluessel', $token, admin_url('admin-post.php?action=' . self::ACTION));
    }

    /** Absatz für Benachrichtigungen; leer ohne Link. */
    public static function mail_hint(string $preview_url): string
    {
        return $preview_url === '' ? '' : "Nachricht ansehen (ohne Anmeldung, Link " . self::VALID_DAYS . " Tage gültig):\n" . $preview_url . "\n\n";
    }

    /**
     * Anfrage zu einem Schlüssel. Nach Ablauf null. Spam und Papierkorb sieht
     * nur das Team, damit ein geteilter Link dort endet.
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
        if (! $link || $expires <= ($now ?? time())) {
            return null;
        }
        $ticket = $this->store->get_ticket((int) $link['ticket_id']);
        if (! $ticket) {
            return null;
        }
        if (in_array((string) $ticket['status'], ['spam', 'trash'], true) && ! $this->access->can(Feuer_Kontaktform_Support_Access::TICKETS_VIEW)) {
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
    public function handle(array $ticket, string $operation, string $message = ''): array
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
        $found = $this->resolve($token);
        if (! $found) {
            $this->output(403, 'Link nicht verfügbar', $this->unavailable_html());
        }
        $ticket = $found['ticket'];
        $error = '';
        $draft = '';

        if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
            $draft = sanitize_textarea_field((string) wp_unslash($_POST['fk_message'] ?? ''));
            if (! wp_verify_nonce((string) wp_unslash($_POST['_wpnonce'] ?? ''), self::ACTION . '_' . (int) $ticket['id'])) {
                $error = 'Die Sitzung ist abgelaufen. Bitte versuchen Sie es noch einmal.';
            } else {
                $result = $this->handle($ticket, sanitize_key((string) wp_unslash($_POST['fk_operation'] ?? '')), $draft);
                if ($result['done'] !== '') {
                    // Nach dem Absenden umleiten, damit Neuladen nichts doppelt sendet.
                    nocache_headers();
                    wp_safe_redirect(add_query_arg('meldung', $result['done'], self::url($token)));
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
        } elseif (isset(self::BUTTONS[$done])) {
            $notice = self::notice('success', self::BUTTONS[$done][2]);
        }

        $this->output(200, 'Anfrage #' . (string) $ticket['ticket_code'], $this->ticket_html($ticket, $token, $found['expires'], $notice, $draft));
    }

    public function ticket_html(array $ticket, string $token, int $expires, string $notice = '', string $draft = ''): string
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
            . $this->actions_html($ticket, $token, $is_team)
            . $this->fields_html($ticket)
            . '<h2 class="fk-heading">Nachricht</h2>'
            . $this->messages_html($ticket, $is_team);

        if ($this->can_reply($ticket)) {
            $html .= '<form class="fk-card fk-share__reply" method="post" action="' . esc_url(self::url($token)) . '">' . $this->form_fields($ticket)
                . '<label class="fk-label" for="fk-share-message">Antwort an ' . esc_html((string) $ticket['sender_name'] ?: (string) $ticket['sender_email']) . '</label>'
                . '<textarea id="fk-share-message" class="fk-textarea" name="fk_message" rows="7" maxlength="' . self::MAX_REPLY_LENGTH . '" required>' . esc_textarea($draft) . '</textarea>'
                . '<div class="fk-row"><button type="submit" class="fk-button fk-button--primary" name="fk_operation" value="reply">Senden</button>'
                . '<span class="fk-hint">Geht per E-Mail an den Absender.</span></div></form>';
        }

        return $html . '<p class="fk-hint">Der Link ist gültig bis ' . esc_html((string) wp_date('d.m.Y, H:i', $expires)) . ' Uhr. Wer ihn hat, kann diese Nachricht lesen.</p>';
    }

    private function actions_html(array $ticket, string $token, bool $is_team): string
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
            $buttons = '<form class="fk-row" method="post" action="' . esc_url(self::url($token)) . '">' . $this->form_fields($ticket) . $buttons
                . '<a class="fk-button fk-button--ghost" href="' . esc_url(Feuer_Kontaktform_Support_Notifications::desk_url((int) $ticket['id'])) . '">Im Ticket-Desk öffnen</a></form>';
        } elseif (! is_user_logged_in()) {
            $buttons = '<div class="fk-row"><a class="fk-button" href="' . esc_url(wp_login_url(self::url($token))) . '">' . self::icon('admin-users') . 'Zum Bearbeiten anmelden</a>'
                . '<span class="fk-hint">Antworten, Spam, Archiv und Papierkorb nur für das Team.</span></div>';
        } elseif ($is_team) {
            $buttons = '<p class="fk-hint">Ihr Benutzerkonto darf Anfragen ansehen, aber nicht bearbeiten.</p>';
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

    private function unavailable_html(): string
    {
        return '<header class="fk-share__head"><h1 class="fk-share__title">Link nicht verfügbar</h1></header>'
            . '<p>Der Link ist abgelaufen oder ungültig. Vorschau-Links gelten ' . self::VALID_DAYS . ' Tage.</p>'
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
        header("Content-Security-Policy: default-src 'none'; style-src 'self' https:; font-src 'self' https: data:; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");

        $styles = '<link rel="stylesheet" href="' . esc_url(includes_url('css/dashicons.min.css')) . '">';
        foreach (['fk-tokens', 'fk-components', 'fk-share'] as $name) {
            $styles .= '<link rel="stylesheet" href="' . esc_url(FEUER_KONTAKTFORM_URL . 'assets/css/' . $name . '.css?ver=' . FEUER_KONTAKTFORM_VERSION) . '">';
        }
        $site = esc_html((string) get_bloginfo('name'));
        echo '<!DOCTYPE html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex, nofollow"><title>' . esc_html($title) . ' – ' . $site . '</title>' . $styles . '</head>'
            . '<body class="fk-ui fk-share"><main class="fk-share__main"><p class="fk-muted">' . $site . '</p>' . $content . '</main></body></html>';
        exit;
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
