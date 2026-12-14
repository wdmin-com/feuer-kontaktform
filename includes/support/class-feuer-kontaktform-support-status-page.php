<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Status page for the people who sent a request: shows the state and the
 * conversation, and (optionally) lets them answer without e-mail.
 *
 * Access works with a personal link (request number + key). The key is an
 * HMAC of the ticket, so nothing extra is stored and old e-mails keep working.
 * Without a valid link the page shows a form: number + e-mail address; if both
 * match, the link is sent to that address (the page never confirms whether a
 * request exists).
 *
 * Use the shortcode [feuer-kontaktform-status] on a page and choose that page
 * under Automatisierung → Statusseite. Without a page a simple fallback page
 * under admin-post.php is used.
 */
final class Feuer_Kontaktform_Support_Status_Page
{
    public const SHORTCODE = 'feuer-kontaktform-status';
    public const ACTION = 'feuer_ticket_status';

    /** Customer-facing wording of the internal statuses. */
    public const CUSTOMER_STATUS = [
        'open' => ['Eingegangen', 'Ihre Anfrage ist bei uns eingegangen und wird bald bearbeitet.'],
        'quarantined' => ['Eingegangen', 'Ihre Anfrage ist bei uns eingegangen und wird bald bearbeitet.'],
        'in_progress' => ['In Bearbeitung', 'Wir kümmern uns gerade um Ihre Anfrage.'],
        'pending' => ['Wartet auf Ihre Rückmeldung', 'Wir haben Ihnen geantwortet und warten auf Ihre Rückmeldung.'],
        'resolved' => ['Erledigt', 'Ihre Anfrage ist erledigt. Wenn Sie noch etwas brauchen, antworten Sie einfach.'],
        'archived' => ['Abgeschlossen', 'Diese Anfrage ist abgeschlossen. Wenn Sie antworten, öffnen wir sie wieder.'],
    ];

    /** Steps of the progress picture at the top of the page. */
    private const STEPS = ['Eingegangen', 'In Bearbeitung', 'Antwort von uns', 'Erledigt'];
    private const STEP_OF_STATUS = ['open' => 0, 'quarantined' => 0, 'in_progress' => 1, 'pending' => 2, 'resolved' => 3, 'archived' => 3];
    /** Line icons (24 × 24) for the steps: closed envelope, opened letter, reply, done. */
    private const STEP_ICONS = [
        '<rect x="3" y="5.5" width="18" height="13" rx="2"/><path d="M3.8 7 12 13l8.2-6"/>',
        '<path d="M3 10.5 12 4l9 6.5V19a1.5 1.5 0 0 1-1.5 1.5h-15A1.5 1.5 0 0 1 3 19z"/><path d="M6.5 12.5V7.5h11v5"/><path d="M3.6 11.2 12 16.5l8.4-5.3"/>',
        '<rect x="2.5" y="8" width="14" height="11" rx="2"/><path d="M3.2 9.4 9.5 14l6.3-4.6"/><path d="M17.5 3.5 21 6.5l-3.5 3"/><path d="M21 6.5h-5a3 3 0 0 0-3 3"/>',
        '<circle cx="12" cy="12" r="8.5"/><path d="m8.2 12.3 2.6 2.6 5-5.2"/>',
    ];

    private const REPLY_LIMIT_PER_HOUR = 5;
    private const LOOKUP_LIMIT_PER_HOUR = 10;

    public function __construct(private Feuer_Kontaktform_Support_DB $db, private Feuer_Kontaktform_Support_Mailer $mailer)
    {
    }

    public function register(): void
    {
        add_shortcode(self::SHORTCODE, [$this, 'shortcode']);
        add_action('admin_post_' . self::ACTION, [$this, 'standalone']);
        add_action('admin_post_nopriv_' . self::ACTION, [$this, 'standalone']);
        add_action('wp_enqueue_scripts', [$this, 'register_assets']);
        add_action('template_redirect', [$this, 'prevent_caching']);
    }

    /** Personal pages must never land in a page cache. */
    public function prevent_caching(): void
    {
        if (isset($_GET['schluessel']) || isset($_POST['fk_status_action'])) {
            if (! defined('DONOTCACHEPAGE')) {
                define('DONOTCACHEPAGE', true);
            }
            nocache_headers();
            header('X-Robots-Tag: noindex, nofollow');
            header('Referrer-Policy: no-referrer');
        }
    }

    public function register_assets(): void
    {
        wp_register_style('feuer-kontaktform-status', FEUER_KONTAKTFORM_URL . 'assets/css/fk-status.css', ['feuer-kontaktform-tokens'], FEUER_KONTAKTFORM_VERSION);
        self::register_mail_script();
    }

    /** fk-mail.js: send animation and the reply form without reload (shared with the contact form). */
    public static function register_mail_script(): void
    {
        if (! wp_script_is('feuer-kontaktform-mail', 'registered')) {
            wp_register_script('feuer-kontaktform-mail', FEUER_KONTAKTFORM_URL . 'assets/js/fk-mail.js', [], FEUER_KONTAKTFORM_VERSION, true);
        }
    }

    /** Progress of the request as four steps with mail icons. */
    private static function progress_html(string $status): string
    {
        $step = self::STEP_OF_STATUS[$status] ?? 0;
        $items = '';
        foreach (self::STEPS as $index => $label) {
            $state = $index < $step ? 'done' : ($index === $step ? 'current' : 'todo');
            $icon = '<span class="fk-status__icon" aria-hidden="true"><svg viewBox="0 0 24 24" focusable="false">' . self::STEP_ICONS[$index] . '</svg></span>';
            $items .= '<li class="fk-status__step fk-status__step--' . $state . '"' . ($index === $step ? ' aria-current="step"' : '') . '>' . $icon . '<span>' . esc_html($label) . '</span></li>';
        }
        return '<div class="fk-status__progress">'
            . '<ol class="fk-status__steps" aria-label="Fortschritt Ihrer Anfrage">' . $items . '</ol></div>';
    }

    /* ------------------------------------------------------------------ */
    /* Links                                                              */
    /* ------------------------------------------------------------------ */

    public static function token(array $ticket): string
    {
        $payload = (int) ($ticket['id'] ?? 0) . '|' . (string) ($ticket['ticket_code'] ?? '') . '|' . (string) ($ticket['created_at'] ?? '');
        return substr(hash_hmac('sha256', $payload, wp_salt('auth') . '|fk-status'), 0, 32);
    }

    public static function verify(array $ticket, string $token): bool
    {
        return $token !== '' && ! empty($ticket['id']) && hash_equals(self::token($ticket), $token);
    }

    /** Personal status link, or '' when the status page is switched off. */
    public static function url(array $ticket, ?array $desk_settings = null): string
    {
        $settings = $desk_settings ?? Feuer_Kontaktform_Support_Desk_Settings::get();
        $config = (array) ($settings['status_page'] ?? []);
        if (empty($config['enabled']) || empty($ticket['id']) || empty($ticket['ticket_code'])) {
            return '';
        }

        return self::build_url((string) $ticket['ticket_code'], self::token($ticket), (int) ($config['page_id'] ?? 0));
    }

    private static function build_url(string $code, string $token, int $page_id): string
    {
        $base = $page_id > 0 && function_exists('get_permalink') ? (string) get_permalink($page_id) : '';
        $args = ['anfrage' => $code, 'schluessel' => $token];
        if ($base === '') {
            $base = admin_url('admin-post.php');
            $args = ['action' => self::ACTION] + $args;
        }
        foreach ($args as $key => $value) {
            $base = add_query_arg($key, $value, $base);
        }
        return $base;
    }

    /** Lookup by number and key from the query string. */
    private function ticket_from_request(): ?array
    {
        $code = preg_replace('/\D/', '', (string) wp_unslash($_REQUEST['anfrage'] ?? '')) ?? '';
        $token = preg_replace('/[^a-f0-9]/', '', strtolower((string) wp_unslash($_REQUEST['schluessel'] ?? ''))) ?? '';
        if ($code === '' || $token === '') {
            return null;
        }
        $ticket = $this->db->get_ticket_by_code($code);
        if (! $ticket || in_array((string) $ticket['status'], ['spam', 'trash'], true) || ! self::verify($ticket, $token)) {
            return null;
        }
        return $ticket;
    }

    /* ------------------------------------------------------------------ */
    /* Output                                                             */
    /* ------------------------------------------------------------------ */

    /** @param array|string $atts */
    public function shortcode($atts = []): string
    {
        wp_enqueue_style('feuer-kontaktform-status');
        wp_enqueue_script('feuer-kontaktform-mail');
        $settings = Feuer_Kontaktform_Support_Desk_Settings::get();
        if (empty($settings['status_page']['enabled'])) {
            return '<div class="fk-status"><p>Die Statusseite ist derzeit nicht verfügbar.</p></div>';
        }
        return $this->handle($settings, $this->current_url());
    }

    /** Fallback page without theme, used when no page with the shortcode is chosen. */
    public function standalone(): void
    {
        $settings = Feuer_Kontaktform_Support_Desk_Settings::get();
        if (empty($settings['status_page']['enabled'])) {
            wp_die('Die Statusseite ist derzeit nicht verfügbar.', 'Statusseite', ['response' => 404]);
        }
        $html = $this->handle($settings, admin_url('admin-post.php?action=' . self::ACTION));
        nocache_headers();
        header('Content-Type: text/html; charset=utf-8');
        header('X-Robots-Tag: noindex, nofollow');
        header('Referrer-Policy: no-referrer');
        echo '<!DOCTYPE html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex, nofollow"><meta name="referrer" content="no-referrer"><title>Status Ihrer Anfrage – ' . esc_html((string) get_bloginfo('name')) . '</title>'
            . '<link rel="stylesheet" href="' . esc_url(FEUER_KONTAKTFORM_URL . 'assets/css/fk-tokens.css?ver=' . FEUER_KONTAKTFORM_VERSION) . '">'
            . '<link rel="stylesheet" href="' . esc_url(FEUER_KONTAKTFORM_URL . 'assets/css/fk-status.css?ver=' . FEUER_KONTAKTFORM_VERSION) . '">'
            . '</head><body class="fk-status-standalone"><main>' . $html . '</main>'
            . '<script defer src="' . esc_url(FEUER_KONTAKTFORM_URL . 'assets/js/fk-mail.js?ver=' . FEUER_KONTAKTFORM_VERSION) . '"></script>'
            . '</body></html>';
        exit;
    }

    private function current_url(): string
    {
        $url = get_permalink();
        return $url ? (string) $url : home_url('/');
    }

    private function handle(array $settings, string $form_url): string
    {
        $notice = '';
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $ticket = $this->ticket_from_request();

        if ($method === 'POST' && ($_POST['fk_status_action'] ?? '') === 'reply' && $ticket) {
            $notice = $this->handle_reply($ticket, $settings);
            $ticket = $this->db->get_ticket((int) $ticket['id']) ?? $ticket;
        } elseif ($method === 'POST' && ($_POST['fk_status_action'] ?? '') === 'lookup') {
            return $this->handle_lookup($settings, $form_url);
        }

        if (! $ticket) {
            $invalid = isset($_REQUEST['schluessel']);
            return $this->lookup_form($form_url, $invalid ? ['error', 'Der Link ist ungültig oder abgelaufen. Fordern Sie einfach einen neuen an.'] : null);
        }

        return $this->render_ticket($ticket, $settings, $notice);
    }

    private function render_ticket(array $ticket, array $settings, string $notice): string
    {
        $status = self::CUSTOMER_STATUS[(string) $ticket['status']] ?? self::CUSTOMER_STATUS['open'];
        $subject = (string) ($ticket['subject'] ?: ($ticket['topic_title'] ?? 'Anfrage'));
        $out = '<div class="fk-status">';
        $out .= '<p class="fk-status__eyebrow">Anfrage Nr. ' . esc_html((string) $ticket['ticket_code']) . '</p>';
        $out .= '<h2 class="fk-status__title">' . esc_html($subject) . '</h2>';
        $out .= self::progress_html((string) $ticket['status']);
        $out .= '<div class="fk-status__state fk-status__state--' . esc_attr((string) $ticket['status']) . '"><strong>' . esc_html($status[0]) . '</strong><span>' . esc_html($status[1]) . '</span></div>';
        $out .= '<dl class="fk-status__facts"><div><dt>Eingegangen</dt><dd>' . esc_html(self::date((string) $ticket['created_at'])) . '</dd></div>';
        if (! empty($ticket['department_name'])) {
            $out .= '<div><dt>Zuständig</dt><dd>' . esc_html((string) $ticket['department_name']) . '</dd></div>';
        }
        $out .= '<div><dt>Letzte Änderung</dt><dd>' . esc_html(self::date((string) $ticket['updated_at'])) . '</dd></div></dl>';
        $out .= $notice;

        $out .= '<h3 class="fk-status__heading">Verlauf</h3><ol class="fk-status__messages">';
        foreach ($this->visible_messages((int) $ticket['id']) as $message) {
            $from_us = (string) $message['direction'] === 'outbound';
            $out .= '<li class="fk-status__message' . ($from_us ? ' fk-status__message--team' : '') . '">'
                . '<p class="fk-status__meta"><strong>' . esc_html($from_us ? (string) get_bloginfo('name') : 'Sie') . '</strong> · '
                . '<time>' . esc_html(self::date((string) $message['created_at'])) . '</time></p>'
                . '<div class="fk-status__body">' . nl2br(esc_html((string) $message['body'])) . '</div></li>';
        }
        $out .= '</ol>';

        if (! empty($settings['status_page']['allow_reply'])) {
            $out .= '<form class="fk-status__form" method="post" data-fk-mail-send action="' . esc_url(self::build_url((string) $ticket['ticket_code'], self::token($ticket), (int) $settings['status_page']['page_id'])) . '">'
                . '<input type="hidden" name="fk_status_action" value="reply">'
                . '<p class="fk-status__hp" aria-hidden="true"><label>Firma <input type="text" name="firma" tabindex="-1" autocomplete="off"></label></p>'
                . '<label class="fk-status__label" for="fk-status-message">Ihre Nachricht an uns</label>'
                . '<textarea id="fk-status-message" name="fk_message" rows="6" maxlength="5000" required></textarea>'
                . '<p class="fk-status__hint">Bitte senden Sie keine Passwörter oder Gesundheitsdaten.</p>'
                . '<button type="submit" class="fk-status__button">Nachricht senden</button></form>';
        }

        return $out . '</div>';
    }

    /** Messages the customer may see: their own and the team's answers; no internal notes or system copies. */
    private function visible_messages(int $ticket_id): array
    {
        return array_values(array_filter(
            $this->db->get_ticket_messages($ticket_id),
            static fn (array $m): bool => in_array((string) ($m['direction'] ?? ''), ['inbound', 'outbound'], true) && trim((string) ($m['body'] ?? '')) !== ''
        ));
    }

    private function handle_reply(array $ticket, array $settings): string
    {
        if (empty($settings['status_page']['allow_reply'])) {
            return self::notice('error', 'Antworten über diese Seite sind nicht möglich.');
        }
        if (trim((string) wp_unslash($_POST['firma'] ?? '')) !== '') {
            return self::notice('success', 'Vielen Dank, Ihre Nachricht ist eingegangen.');
        }
        $message = sanitize_textarea_field((string) wp_unslash($_POST['fk_message'] ?? ''));
        $message = function_exists('mb_substr') ? mb_substr($message, 0, 5000) : substr($message, 0, 5000);
        if ($message === '') {
            return self::notice('error', 'Bitte schreiben Sie eine Nachricht.');
        }
        $key = 'feuer_kf_status_reply_' . (int) $ticket['id'];
        $count = (int) get_transient($key);
        if ($count >= self::REPLY_LIMIT_PER_HOUR) {
            return self::notice('error', 'Sie haben in kurzer Zeit viele Nachrichten gesendet. Bitte versuchen Sie es später noch einmal.');
        }
        set_transient($key, $count + 1, HOUR_IN_SECONDS);

        $this->db->add_message((int) $ticket['id'], 'inbound', (string) $ticket['sender_email'], '', $message, [
            'source' => 'status_page',
            'sender_name' => (string) $ticket['sender_name'],
        ]);
        $this->db->add_event((int) $ticket['id'], 0, 'customer_portal', []);
        $this->db->log('ticket_status_page_reply', 'ticket', (int) $ticket['id'], []);

        return self::notice('success', 'Vielen Dank, Ihre Nachricht ist eingegangen. Wir melden uns bei Ihnen.');
    }

    private function handle_lookup(array $settings, string $form_url): string
    {
        $done = $this->lookup_form($form_url, ['success', 'Wenn Nummer und E-Mail-Adresse zusammenpassen, haben wir Ihnen den Link zur Statusseite geschickt. Bitte sehen Sie in Ihr Postfach.']);
        if (trim((string) wp_unslash($_POST['firma'] ?? '')) !== '') {
            return $done;
        }
        $ip_key = 'feuer_kf_status_lookup_' . md5((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
        $count = (int) get_transient($ip_key);
        if ($count >= self::LOOKUP_LIMIT_PER_HOUR) {
            return $this->lookup_form($form_url, ['error', 'Zu viele Versuche. Bitte versuchen Sie es in einer Stunde noch einmal.']);
        }
        set_transient($ip_key, $count + 1, HOUR_IN_SECONDS);

        $code = preg_replace('/\D/', '', (string) wp_unslash($_POST['fk_code'] ?? '')) ?? '';
        $email = sanitize_email((string) wp_unslash($_POST['fk_email'] ?? ''));
        $ticket = $code !== '' ? $this->db->get_ticket_by_code($code) : null;
        if ($ticket && $email !== '' && strtolower((string) $ticket['sender_email']) === strtolower($email)
            && ! in_array((string) $ticket['status'], ['spam', 'trash'], true)) {
            $url = self::url($ticket, $settings);
            $site = (string) get_bloginfo('name');
            $body = "Guten Tag,\n\nüber diesen Link sehen Sie den Stand Ihrer Anfrage Nr. " . (string) $ticket['ticket_code'] . ":\n" . $url
                . "\n\nWenn Sie den Link nicht angefordert haben, können Sie diese E-Mail ignorieren.\n\nMit freundlichen Grüßen\n" . $site;
            $this->mailer->send_plain($email, '[Anfrage Nr. ' . (string) $ticket['ticket_code'] . '] Link zur Statusseite', $body);
            $this->db->log('ticket_status_link_sent', 'ticket', (int) $ticket['id'], []);
        }

        return $done;
    }

    /** @param array{0:string,1:string}|null $notice */
    private function lookup_form(string $form_url, ?array $notice): string
    {
        return '<div class="fk-status">'
            . '<h2 class="fk-status__title">Status Ihrer Anfrage</h2>'
            . '<p>Geben Sie die Nummer Ihrer Anfrage und Ihre E-Mail-Adresse ein. Wir senden Ihnen einen persönlichen Link zur Statusseite.</p>'
            . ($notice ? self::notice($notice[0], $notice[1]) : '')
            . '<form class="fk-status__form" method="post" action="' . esc_url($form_url) . '">'
            . '<input type="hidden" name="fk_status_action" value="lookup">'
            . '<p class="fk-status__hp" aria-hidden="true"><label>Firma <input type="text" name="firma" tabindex="-1" autocomplete="off"></label></p>'
            . '<label class="fk-status__label" for="fk-status-code">Anfrage-Nr.</label>'
            . '<input id="fk-status-code" name="fk_code" inputmode="numeric" autocomplete="off" maxlength="12" required>'
            . '<label class="fk-status__label" for="fk-status-email">E-Mail-Adresse</label>'
            . '<input id="fk-status-email" name="fk_email" type="email" autocomplete="email" required>'
            . '<button type="submit" class="fk-status__button">Link anfordern</button>'
            . '</form></div>';
    }

    private static function notice(string $tone, string $text): string
    {
        return '<div class="fk-status__notice fk-status__notice--' . esc_attr($tone) . '" role="' . ($tone === 'error' ? 'alert' : 'status') . '">' . esc_html($text) . '</div>';
    }

    private static function date(string $mysql): string
    {
        $date = $mysql !== '' ? date_create_immutable($mysql, wp_timezone()) : false;
        return $date ? $date->format('d.m.Y, H:i') . ' Uhr' : '–';
    }
}
