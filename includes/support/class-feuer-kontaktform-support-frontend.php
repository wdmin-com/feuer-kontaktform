<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

final class Feuer_Kontaktform_Support_Frontend
{
    private const NONCE_ACTION = 'feuer_support_submit';
    private const COOKIE_NAME = 'feuer_kontaktform_visitor';
    private const CAPTCHA_PREFIX = 'feuer_support_captcha_';

    public function __construct(
        private Feuer_Kontaktform_Support_DB $db,
        private Feuer_Kontaktform_Support_Mailer $mailer
    ) {
    }

    public function register(): void
    {
        add_action('wp_enqueue_scripts', [$this, 'register_assets']);
        add_shortcode('feuer-kontaktform', [$this, 'shortcode']);
        add_shortcode('feuer-kontaktform-schnell', [$this, 'quick_shortcode']);
        add_shortcode('feuer-kontaktform-formular', [$this, 'shortcode']);
        add_shortcode('feuer-kontaktform-alle', [$this, 'shortcode']);
        add_shortcode('feuer-kontaktform-einfach', [$this, 'simple_shortcode']);
        add_shortcode('feuer-kontaktform-ansprechpartner', [$this, 'contacts_shortcode']);
        add_shortcode('feuer-kontaktform-ansprechpartner-paar', [$this, 'contact_pair_shortcode']);
        add_action('wp_ajax_feuer_support_submit_ticket', [$this, 'submit_ajax']);
        add_action('wp_ajax_nopriv_feuer_support_submit_ticket', [$this, 'submit_ajax']);
        add_action('wp_ajax_feuer_contact_reveal', [$this, 'reveal_contact']);
        add_action('wp_ajax_nopriv_feuer_contact_reveal', [$this, 'reveal_contact']);
    }

    public function register_assets(): void
    {
        wp_register_style('feuer-kontaktform-tokens', FEUER_KONTAKTFORM_URL . 'assets/css/fk-tokens.css', [], FEUER_KONTAKTFORM_VERSION);
        wp_register_style('feuer-kontaktform-support-frontend', FEUER_KONTAKTFORM_URL . 'assets/css/support-frontend.css', ['feuer-kontaktform-tokens'], FEUER_KONTAKTFORM_VERSION);
        wp_register_style('feuer-kontaktform-support-frontend-design', FEUER_KONTAKTFORM_URL . 'assets/css/support-frontend-design.css', ['feuer-kontaktform-support-frontend'], FEUER_KONTAKTFORM_VERSION);
        Feuer_Kontaktform_Support_Status_Page::register_mail_script();
        // Lädt Turnstile/reCAPTCHA im Browser erst nach Einwilligung in Feuer-Cookie.
        wp_register_script('feuer-kontaktform-captcha', FEUER_KONTAKTFORM_URL . 'assets/js/fk-captcha.js', [], FEUER_KONTAKTFORM_VERSION, true);
        wp_register_script('feuer-kontaktform-support-frontend', FEUER_KONTAKTFORM_URL . 'assets/js/support-frontend.js', ['feuer-kontaktform-mail', 'feuer-kontaktform-captcha'], FEUER_KONTAKTFORM_VERSION, true);
        // Einfache Kontaktform: alle Felder sofort sichtbar, nur Abteilung und Thema wählen.
        wp_register_style('feuer-kontaktform-simple', FEUER_KONTAKTFORM_URL . 'assets/css/fk-simple.css', ['feuer-kontaktform-tokens'], FEUER_KONTAKTFORM_VERSION);
        wp_register_script('feuer-kontaktform-simple', FEUER_KONTAKTFORM_URL . 'assets/js/fk-simple.js', ['feuer-kontaktform-mail', 'feuer-kontaktform-captcha'], FEUER_KONTAKTFORM_VERSION, true);
    }

    /** @param array|string $atts WordPress passes '' when the shortcode has no attributes. */
    public function simple_shortcode($atts = []): string
    {
        $atts = is_array($atts) ? $atts : [];
        return $this->render($atts, false, true);
    }

    /** @param array|string $atts WordPress passes '' when the shortcode has no attributes. */
    public function shortcode($atts = []): string
    {
        $atts = is_array($atts) ? $atts : [];
        return $this->render($atts, false);
    }

    /** @param array|string $atts WordPress passes '' when the shortcode has no attributes. */
    public function quick_shortcode($atts = []): string
    {
        $atts = is_array($atts) ? $atts : [];
        return $this->render($atts, true);
    }

    /** @param array|string $atts WordPress passes '' when the shortcode has no attributes. */
    public function contacts_shortcode($atts = []): string
    {
        $atts = is_array($atts) ? $atts : [];
        $contacts = $this->db->get_public_contacts();
        $atts = shortcode_atts(['department' => ''], $atts, 'feuer-kontaktform-ansprechpartner');
        $department_slug = sanitize_title((string) $atts['department']);
        $empty_message = 'Derzeit sind keine Ansprechpartner zur Veröffentlichung freigegeben.';
        if ($department_slug !== '') {
            $contacts = array_values(array_filter($contacts, static function (array $contact) use ($department_slug): bool {
                return (string) ($contact['department_slug'] ?? '') === $department_slug
                    && trim((string) ($contact['name'] ?? '')) !== '';
            }));
            $empty_message = 'Für diese Funktion ist derzeit kein veröffentlichtes Profil verfügbar.';
        }
        return $this->render_contacts($contacts, $empty_message);
    }

    /** @param array|string $atts WordPress passes '' when the shortcode has no attributes. */
    public function contact_pair_shortcode($atts = []): string
    {
        $atts = is_array($atts) ? $atts : [];
        $atts = shortcode_atts(
            ['primary' => '', 'deputy' => ''],
            $atts,
            'feuer-kontaktform-ansprechpartner-paar'
        );
        $primary_slug = sanitize_title((string) $atts['primary']);
        $deputy_slug = sanitize_title((string) $atts['deputy']);
        $contacts_by_slug = [];
        foreach ($this->db->get_public_contacts() as $contact) {
            if (trim((string) ($contact['name'] ?? '')) !== '') {
                $contacts_by_slug[(string) $contact['department_slug']] = $contact;
            }
        }

        // A vacant primary role is intentionally omitted; an available deputy remains visible.
        $contacts = [];
        foreach (array_unique(array_filter([$primary_slug, $deputy_slug])) as $slug) {
            if (isset($contacts_by_slug[$slug])) {
                $contacts[] = $contacts_by_slug[$slug];
            }
        }
        return $this->render_contacts($contacts, 'Für diese Funktionen ist derzeit kein veröffentlichtes Profil verfügbar.');
    }

    private function render_contacts(array $contacts, string $empty_message): string
    {
        if ($contacts === []) {
            wp_enqueue_style('feuer-kontaktform-support-frontend');
            wp_enqueue_style('feuer-kontaktform-support-frontend-design');
            return '<p class="feuer-contacts-empty">' . esc_html($empty_message) . '</p>';
        }
        wp_enqueue_style('feuer-kontaktform-support-frontend');
        wp_enqueue_style('feuer-kontaktform-support-frontend-design');
        wp_enqueue_script('feuer-kontaktform-support-frontend');
        $captcha = $this->create_captcha();
        ob_start();
        ?>
        <section class="feuer-contacts-directory" data-contacts-directory data-ajax-url="<?php echo esc_url(admin_url('admin-ajax.php')); ?>" data-nonce="<?php echo esc_attr(wp_create_nonce('feuer_contact_reveal')); ?>" data-captcha-token="<?php echo esc_attr($captcha['token']); ?>">
            <div class="feuer-contacts-grid">
            <?php foreach ($contacts as $contact) : ?>
                <article class="feuer-contact-person">
                    <div class="feuer-contact-person-head"><span class="feuer-contact-avatar" aria-hidden="true"><?php echo esc_html(strtoupper(substr((string) ($contact['name'] ?: $contact['department_name']), 0, 1))); ?></span><div><h3><?php echo esc_html((string) ($contact['name'] ?: $contact['department_name'])); ?></h3><p><?php echo esc_html((string) ($contact['area'] ?: $contact['department_name'])); ?></p></div></div>
                    <?php if ((string) $contact['description'] !== '') : ?><p class="feuer-contact-person-description"><?php echo esc_html((string) $contact['description']); ?></p><?php endif; ?>
                    <div class="feuer-contact-actions">
                        <a class="button-primary" href="<?php echo esc_url(add_query_arg(['feuer_department' => $contact['department_slug']], get_permalink())); ?>">Kontakt aufnehmen</a>
                        <?php if ((string) $contact['visibility'] === 'public' && ((string) $contact['email'] !== '' || (string) $contact['phone'] !== '')) : ?>
                            <?php if ((string) $contact['email'] !== '') : ?><a class="button-secondary" href="mailto:<?php echo esc_attr((string) $contact['email']); ?>">E-Mail</a><?php endif; ?>
                            <?php if ((string) $contact['phone'] !== '') : ?><a class="button-secondary" href="tel:<?php echo esc_attr((string) $contact['phone']); ?>">Telefon</a><?php endif; ?>
                        <?php elseif ((string) $contact['visibility'] === 'protected') : ?>
                            <button type="button" class="button-secondary" data-reveal-contact data-contact-id="<?php echo esc_attr((string) $contact['id']); ?>">Kontaktdaten anzeigen</button>
                        <?php endif; ?>
                    </div>
                </article>
            <?php endforeach; ?>
            </div>
            <div class="feuer-contact-reveal" data-contact-reveal hidden><p class="feuer-kicker">Sicherheitsprüfung</p><p data-reveal-question><?php echo esc_html($captcha['question']); ?></p><input type="number" data-reveal-answer inputmode="numeric" placeholder="Antwort"><input type="text" data-reveal-honeypot tabindex="-1" autocomplete="off" aria-hidden="true"><button type="button" class="button-primary" data-reveal-submit>Kontaktdaten anzeigen</button><p class="feuer-contact-reveal-error" data-reveal-error aria-live="polite"></p></div>
        </section>
        <?php
        return (string) ob_get_clean();
    }

    public function reveal_contact(): void
    {
        if (! check_ajax_referer('feuer_contact_reveal', 'nonce', false)) {
            wp_send_json_error(['message' => 'Sicherheitsprüfung fehlgeschlagen.'], 403);
        }
        $user_agent = strtolower((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
        if ($user_agent !== '' && preg_match('/bot|crawler|spider|slurp|bingpreview|facebookexternalhit|headless|preview/i', $user_agent)) {
            wp_send_json_error(['message' => 'Für automatisierte Abrufe sind Kontaktdaten nicht verfügbar.'], 403);
        }
        if (trim((string) wp_unslash($_POST['honeypot'] ?? '')) !== '') {
            wp_send_json_error(['message' => 'Die Anfrage konnte nicht verarbeitet werden.'], 400);
        }
        $token = sanitize_text_field((string) wp_unslash($_POST['captcha_token'] ?? ''));
        $answer = sanitize_text_field((string) wp_unslash($_POST['captcha_answer'] ?? ''));
        if (! $this->validate_captcha($token, $answer)) {
            wp_send_json_error(['message' => 'Bitte lösen Sie die Sicherheitsfrage korrekt.'], 400);
        }
        $department = $this->db->get_department(absint($_POST['contact_id'] ?? 0));
        if (! $department || empty($department['contact_public']) || (string) ($department['contact_visibility'] ?? '') !== 'protected') {
            wp_send_json_error(['message' => 'Diese Kontaktdaten sind nicht verfügbar.'], 404);
        }
        wp_send_json_success(['name' => (string) $department['contact_name'], 'email' => (string) $department['email'], 'phone' => (string) $department['contact_phone']]);
    }

    public function submit_ajax(): void
    {
        if (! check_ajax_referer(self::NONCE_ACTION, 'nonce', false)) {
            wp_send_json_error(['message' => 'Sicherheitsprüfung fehlgeschlagen.'], 403);
        }

        $settings = $this->db->get_settings();
        $department_id = absint($_POST['department_id'] ?? 0);
        $topic_id = absint($_POST['topic_id'] ?? 0);
        $privacy = (string) wp_unslash($_POST['privacy'] ?? '') === 'yes';
        $privacy_enabled = ! empty($settings['privacy_enabled']);
        $privacy_url = Feuer_Kontaktform_Support_DB::privacy_url($settings);
        $captcha_token = sanitize_text_field((string) wp_unslash($_POST['captcha_token'] ?? ''));
        $captcha_answer = sanitize_text_field((string) wp_unslash($_POST['captcha_answer'] ?? ''));
        $honeypot = trim((string) wp_unslash($_POST['company'] ?? ''));

        if (! empty($settings['antispam_honeypot_enabled']) && $honeypot !== '') {
            wp_send_json_error(['message' => 'Die Anfrage konnte nicht verarbeitet werden.'], 400);
        }

        if ($privacy_enabled && ! $privacy) {
            wp_send_json_error(['message' => 'Ohne Einwilligung können wir Ihre Anfrage nicht verarbeiten.'], 400);
        }

        if (! $this->validate_captcha($captcha_token, $captcha_answer)) {
            wp_send_json_error(['message' => 'Die Sicherheitsfrage wurde nicht korrekt gelöst.', 'captcha' => $this->create_captcha()], 400);
        }

        $antispam = $this->validate_external_antispam($settings);
        if (! empty($antispam['error'])) {
            wp_send_json_error(['message' => (string) $antispam['error'], 'captcha' => $this->create_captcha()], 400);
        }

        $department = $this->db->get_department($department_id);
        $topic = $this->db->get_topic($topic_id);
        if (
            ! $department
            || ! $topic
            || empty($department['is_active'])
            || empty($topic['is_active'])
            || (int) $topic['department_id'] !== (int) $department['id']
        ) {
            wp_send_json_error(['message' => 'Abteilung oder Thema ist nicht gültig.'], 400);
        }

        $values = $this->collect_values($topic, $settings);
        if ($values['errors'] !== []) {
            wp_send_json_error(['message' => 'Bitte korrigieren Sie die markierten Felder.', 'fieldErrors' => $values['errors']], 400);
        }

        $fields = $values['fields'];
        // Gewünschter Rückmeldeweg (einfache Kontaktform): E-Mail oder Rückruf.
        $reply_channel = sanitize_key((string) wp_unslash($_POST['reply_channel'] ?? ''));
        if ($reply_channel === 'telefon') {
            if (array_key_exists('telefon', $fields) && trim((string) $fields['telefon']) === '') {
                wp_send_json_error(['message' => 'Bitte korrigieren Sie die markierten Felder.', 'fieldErrors' => ['telefon' => 'Für einen Rückruf brauchen wir Ihre Telefonnummer.']], 400);
            }
            $fields['rueckmeldung'] = 'Rückruf per Telefon';
        } elseif ($reply_channel === 'email') {
            $fields['rueckmeldung'] = 'Antwort per E-Mail';
        }
        $sender_email = (string) ($fields['email'] ?? '');
        $ip_address = $this->current_ip();
        if ($this->db->has_recent_ticket($ip_address, $sender_email, (int) ($settings['rate_limit_minutes'] ?? 10))) {
            wp_send_json_error([
                'message' => 'Bitte warten Sie kurz, bevor Sie eine weitere Anfrage senden.',
                'captcha' => $this->create_captcha(),
            ], 429);
        }

        $ticket_code = $this->db->generate_ticket_code();
        $recipient = sanitize_email((string) ($topic['email_override'] ?: $department['email']));
        $ticket = [
            'ticket_code' => $ticket_code,
            'department_id' => (int) $department['id'],
            'topic_id' => (int) $topic['id'],
            'subject' => (string) ($fields['titel'] ?? $topic['title']),
            'sender_name' => trim((string) ($fields['vorname'] ?? '') . ' ' . (string) ($fields['nachname'] ?? '')),
            'sender_email' => $sender_email,
            'sender_phone' => (string) ($fields['telefon'] ?? ''),
            'message' => (string) ($fields['nachricht'] ?? ''),
            'fields' => $fields,
            'privacy_required' => $privacy_enabled,
            'privacy_accepted' => $privacy_enabled && $privacy,
            'privacy_version' => $privacy_enabled ? (string) $settings['privacy_version'] : 'deaktiviert',
            'privacy_url' => $privacy_enabled ? $privacy_url : '',
            'consent_text' => $privacy_enabled ? (string) $settings['privacy_text'] : 'Datenschutz-Schritt war in den Plugin-Einstellungen deaktiviert.',
            'ip_address' => $ip_address,
            // FCA visitor analytics uses its own consent-gated pseudonymous ID.
            // Do not create a second long-lived visitor cookie for the ticket.
            'visitor_cookie' => '',
            'browser' => $this->browser_label(),
            'device_type' => $this->device_type(),
            'user_agent' => (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''),
            'captcha_required' => true,
            'recipient_email' => $recipient,
        ];

        $ticket_id = $this->db->create_ticket($ticket);
        if ($ticket_id <= 0) {
            wp_send_json_error([
                'message' => 'Ihre Anfrage konnte nicht gespeichert werden. Bitte versuchen Sie es erneut. Wenn der Fehler bleibt, prüfen Sie die Plugin-Protokolle.',
            ], 500);
        }

        // The analytics API independently checks for valid FCA analytics consent.
        // Send only a fixed event and generic path; never include ticket data.
        if (function_exists('feuer_cookie_analytics_analytics_track_event')) {
            feuer_cookie_analytics_analytics_track_event('contact_form_submitted', 'kontaktformular', ['path' => '/kontaktformular/']);
        }

        $ticket['id'] = $ticket_id;
        // Der Status-Link (Bestätigung, Auto-Antwort) ist an created_at gebunden: Wert aus der Datenbank übernehmen.
        $stored = $this->db->get_ticket($ticket_id);
        if (is_array($stored) && ! empty($stored['created_at'])) {
            $ticket['created_at'] = (string) $stored['created_at'];
        }
        if (Feuer_Kontaktform_Support_Blocklist::is_blocked($sender_email)) {
            // Liegt im Spam: keine Weiterleitung, keine Autoantwort. Der Absender sieht die normale Bestätigung.
            $mail = ['success' => true];
        } else {
            $mail = $this->mailer->send_ticket($ticket, $department, $topic, $settings);
            $this->db->record_delivery_attempt(
                $ticket_id,
                (string) ($mail['recipient'] ?? $recipient),
                $mail
            );
        }

        $message = empty($mail['success'])
            ? 'Ihre Anfrage wurde gespeichert, aber die Weiterleitung per E-Mail ist technisch fehlgeschlagen. Der Administrator kann den Versand erneut ausführen. Ihre Anfrage Nr. lautet ' . $ticket_code . '.'
            : (string) $settings['ticket_success_text'] . ' Ihre Anfrage Nr. lautet ' . $ticket_code . '.';

        wp_send_json_success([
            'message' => $message,
            'ticket' => $ticket_code,
            'ticketId' => $ticket_id,
            'deliverySuccess' => ! empty($mail['success']),
            'statusUrl' => Feuer_Kontaktform_Support_Status_Page::url($ticket),
        ]);
    }

    private function render(array $atts, bool $quick, bool $simple = false): string
    {
        $this->clear_legacy_visitor_cookie();

        $atts = shortcode_atts([
            'department' => '',
            'topic' => '',
        ], $atts);

        $shortcode_department_slug = sanitize_title((string) $atts['department']);
        $shortcode_topic_slug = sanitize_title((string) $atts['topic']);
        $request_department_slug = $this->request_slug('feuer_department');
        $request_topic_slug = $this->request_slug('feuer_topic');

        $config = $this->db->public_config(
            $shortcode_department_slug !== '' ? $shortcode_department_slug : null,
            $shortcode_topic_slug !== '' ? $shortcode_topic_slug : null
        );
        $settings = $this->db->get_settings();

        if ($config === []) {
            wp_enqueue_style('feuer-kontaktform-support-frontend');
            wp_enqueue_style('feuer-kontaktform-support-frontend-design');
            return '<div class="feuer-support-empty">Keine aktive Kontaktstrecke konfiguriert.</div>';
        }

        $captcha = $this->create_captcha();
        $selection = $this->resolve_direct_selection(
            $config,
            $shortcode_department_slug !== '' ? $shortcode_department_slug : $request_department_slug,
            $shortcode_topic_slug !== '' ? $shortcode_topic_slug : $request_topic_slug
        );
        $direct_department = (int) $selection['department_id'];
        $direct_topic = (int) $selection['topic_id'];
        $design = sanitize_key((string) ($settings['design_variant'] ?? 'classic'));
        $field_style = sanitize_key((string) ($settings['field_variant'] ?? 'soft'));
        $privacy_enabled = ! empty($settings['privacy_enabled']);
        $privacy_url = Feuer_Kontaktform_Support_DB::privacy_url($settings);

        if ($simple || $design === 'simple') {
            return $this->render_simple($config, $settings, $captcha, $direct_department, $direct_topic);
        }

        wp_enqueue_style('feuer-kontaktform-support-frontend');
        wp_enqueue_style('feuer-kontaktform-support-frontend-design');
        wp_enqueue_script('feuer-kontaktform-support-frontend');

        ob_start();
        ?>
        <div class="feuer-support-shell feuer-design-<?php echo esc_attr($design); ?> feuer-fields-<?php echo esc_attr($field_style); ?><?php echo $quick ? ' is-quick' : ''; ?>">
            <?php if ($direct_department === 0 && ! in_array($design, ['cards', 'faq'], true) && $this->db->get_public_contacts() !== []) : ?>
                <?php echo $this->contacts_shortcode(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- shortcode returns escaped markup. ?>
            <?php endif; ?>
            <?php if (in_array($design, ['cards', 'faq'], true) && $direct_department === 0) : ?>
                <section class="feuer-contact-launcher" data-contact-launcher>
                    <?php if ($design === 'cards') : ?>
                        <p class="feuer-kicker">Kontakt aufnehmen</p>
                        <h2>Wie können wir Ihnen helfen?</h2>
                        <p class="feuer-launcher-intro">Wählen Sie einen Bereich. Danach öffnet sich direkt das passende Kontaktformular.</p>
                        <div class="feuer-contact-cards">
                            <?php foreach ($config as $department) : ?>
                                <button type="button" class="feuer-contact-card" data-open-department="<?php echo esc_attr((string) $department['id']); ?>">
                                    <span class="feuer-contact-card-icon" aria-hidden="true">✦</span>
                                    <strong><?php echo esc_html((string) $department['name']); ?></strong>
                                    <span><?php echo esc_html((string) ($department['description'] ?: 'Kontakt zur zuständigen Abteilung')); ?></span>
                                    <b>Kontakt aufnehmen&nbsp; →</b>
                                </button>
                            <?php endforeach; ?>
                        </div>
                        <div class="feuer-contact-modal" data-contact-modal hidden role="dialog" aria-modal="true" aria-labelledby="feuer-contact-modal-title"><div class="feuer-contact-modal-panel"><button type="button" class="feuer-contact-modal-close" data-contact-modal-close aria-label="Fenster schließen">×</button><p class="feuer-kicker">Thema auswählen</p><h3 id="feuer-contact-modal-title">Worum geht es?</h3><div class="feuer-contact-modal-options" data-contact-modal-options></div></div></div>
                    <?php else : ?>
                        <p class="feuer-kicker">Häufige Fragen</p>
                        <h2>Womit können wir Ihnen weiterhelfen?</h2>
                        <p class="feuer-launcher-intro">Lesen Sie zunächst die passende Antwort. Über „Zu diesem Thema schreiben“ gelangen Sie direkt zur Anfrage.</p>
                        <div class="feuer-faq-list">
                            <?php foreach ($config as $department) : foreach ((array) ($department['topics'] ?? []) as $topic) : ?>
                                <details class="feuer-faq-item">
                                    <summary><?php echo esc_html((string) $topic['title']); ?><span aria-hidden="true">+</span></summary>
                                    <div class="feuer-faq-answer"><p><?php echo esc_html((string) ($department['description'] ?: 'Wir helfen Ihnen gerne bei diesem Anliegen weiter.')); ?></p><button type="button" class="button-primary" data-open-selection data-department-id="<?php echo esc_attr((string) $department['id']); ?>" data-topic-id="<?php echo esc_attr((string) $topic['id']); ?>">Zu diesem Thema schreiben&nbsp; →</button></div>
                                </details>
                            <?php endforeach; endforeach; ?>
                        </div>
                    <?php endif; ?>
                </section>
            <?php endif; ?>
            <form class="feuer-support-form" enctype="multipart/form-data" data-feuer-cookie-analytics-track-form data-feuer-cookie-analytics-form="kontaktformular"
                data-config="<?php echo esc_attr((string) wp_json_encode($config)); ?>"
                data-ajax-url="<?php echo esc_url(admin_url('admin-ajax.php')); ?>"
                data-direct-department="<?php echo esc_attr((string) $direct_department); ?>"
                data-direct-topic="<?php echo esc_attr((string) $direct_topic); ?>"
                data-file-types="<?php echo esc_attr((string) ($settings['allowed_file_types'] ?? '')); ?>"
                data-max-file-mb="<?php echo esc_attr((string) ($settings['max_upload_mb'] ?? 8)); ?>"
            >
                <input type="hidden" name="action" value="feuer_support_submit_ticket">
                <input type="hidden" name="nonce" value="<?php echo esc_attr(wp_create_nonce(self::NONCE_ACTION)); ?>">
                <input type="hidden" name="department_id" data-department-input value="<?php echo esc_attr((string) $direct_department); ?>">
                <input type="hidden" name="topic_id" data-topic-input value="<?php echo esc_attr((string) $direct_topic); ?>">
                <input type="hidden" name="captcha_token" value="<?php echo esc_attr((string) $captcha['token']); ?>">
                <?php if (! empty($settings['antispam_honeypot_enabled'])) : ?>
                    <label class="feuer-honeypot">Company<input type="text" name="company" value="" tabindex="-1" autocomplete="off"></label>
                <?php endif; ?>

                <div class="feuer-progress-header">
                    <p class="feuer-step-indicator" data-step-indicator aria-live="polite"></p>
                    <div class="feuer-support-progress" role="progressbar" aria-label="Fortschritt des Kontaktformulars" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0"><span data-progress-bar></span></div>
                </div>
                <div class="feuer-support-message" data-message role="status" aria-live="polite" hidden></div>

                <section class="feuer-step is-active" data-step="department" <?php echo $direct_department ? 'data-skip="1"' : ''; ?>>
                    <p class="feuer-kicker">Abteilung</p>
                    <h2>An wen möchten Sie sich wenden?</h2>
                    <div class="feuer-options" data-departments></div>
                    <div class="feuer-step-actions"><button type="button" data-prev>Zurück</button><button type="button" class="button-primary" data-next>Weiter</button></div>
                </section>

                <section class="feuer-step" data-step="topic" <?php echo $direct_topic ? 'data-skip="1"' : ''; ?>>
                    <p class="feuer-kicker">Thema</p>
                    <h2>Welche Anfrage möchten Sie stellen?</h2>
                    <div class="feuer-options" data-topics></div>
                    <div class="feuer-step-actions"><button type="button" data-prev>Zurück</button><button type="button" class="button-primary" data-next>Weiter</button></div>
                </section>

                <section class="feuer-step" data-step="privacy" <?php echo $privacy_enabled ? '' : 'data-skip="1"'; ?>>
                    <?php if ((string) $settings['logo_url'] !== '') : ?><img class="feuer-support-logo" src="<?php echo esc_url((string) $settings['logo_url']); ?>" alt=""><?php endif; ?>
                    <p class="feuer-kicker">Datenschutz</p>
                    <h2>Sind Sie mit der Verarbeitung personenbezogener Daten einverstanden?</h2>
                    <p><?php echo esc_html((string) $settings['privacy_text']); ?></p>
                    <?php if ($privacy_url !== '') : ?><p><a href="<?php echo esc_url($privacy_url); ?>" target="_blank" rel="noopener">Datenschutzerklärung öffnen</a></p><?php endif; ?>
                    <div class="feuer-choice-row">
                        <label class="feuer-privacy-choice is-yes"><input type="radio" name="privacy" value="yes"><span>Ja, ich bin einverstanden</span></label>
                        <label class="feuer-privacy-choice is-no"><input type="radio" name="privacy" value="no"><span>Nein</span></label>
                    </div>
                    <div class="feuer-denied" data-denied hidden>Ohne Einwilligung können wir Ihre Anfrage nicht verarbeiten.</div>
                    <div class="feuer-step-actions"><button type="button" data-prev>Zurück</button><button type="button" class="button-primary" data-next>Weiter</button></div>
                </section>

                <section class="feuer-step" data-step="fields">
                    <p class="feuer-kicker">Ihre Angaben</p>
                    <h2>Welche Informationen brauchen wir?</h2>
                    <div class="feuer-fields" data-fields></div>
                    <div class="feuer-step-actions"><button type="button" data-prev>Zurück</button><button type="button" class="button-primary" data-next>Weiter</button></div>
                </section>

                <section class="feuer-step" data-step="captcha">
                    <p class="feuer-kicker">Sicherheit</p>
                    <h2>Bitte beantworten Sie die Sicherheitsfrage</h2>
                    <label class="feuer-field"><span><?php echo esc_html((string) $captcha['question']); ?></span><input type="number" name="captcha_answer" inputmode="numeric" required></label>
                    <?php $this->render_external_captcha($settings, 'feuer-captcha-notice', ''); ?>
                    <div class="feuer-step-actions"><button type="button" data-prev>Zurück</button><button type="submit" class="button-primary">Anfrage senden</button></div>
                </section>

                <section class="feuer-step" data-step="done">
                    <p class="feuer-kicker">Gesendet</p>
                    <h2 tabindex="-1" data-success-heading>Vielen Dank für Ihre Nachricht.</h2>
                    <div class="feuer-success-ticket"><span>Anfrage-Nr.</span><strong data-success-ticket></strong></div>
                    <p data-success-text></p>
                    <div class="feuer-success-next"><strong>Wie geht es weiter?</strong><p data-success-next></p></div>
                </section>

                <div class="feuer-submit-overlay" data-overlay hidden><span></span><b>Anfrage wird gespeichert...</b></div>
            </form>
        </div>
        <?php
        return (string) ob_get_clean();
    }

    /**
     * Einfache Kontaktform: Eingabefelder sind sofort sichtbar, der Absender wählt nur
     * Abteilung und Thema. Versand, Prüfungen und Zuordnung laufen wie bei der Schrittform
     * über submit_ajax() (department_id + topic_id).
     */
    private function render_simple(array $config, array $settings, array $captcha, int $direct_department, int $direct_topic): string
    {
        wp_enqueue_style('feuer-kontaktform-simple');
        wp_enqueue_script('feuer-kontaktform-simple');

        $privacy_enabled = ! empty($settings['privacy_enabled']);
        $privacy_url = Feuer_Kontaktform_Support_DB::privacy_url($settings);
        $single_department = count($config) === 1 ? (int) $config[0]['id'] : 0;
        $department_id = $direct_department ?: $single_department;
        $hide_department = $direct_department > 0 || $single_department > 0;
        $hide_topic = $direct_topic > 0;
        $uid = 'fks-' . wp_generate_password(6, false, false);
        $envelope = '<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><path d="M3 6.5h18v11H3z" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/><path d="m3 7 9 6.5L21 7" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/></svg>';

        ob_start();
        ?>
        <div class="fk-simple-shell">
            <form class="fk-simple" novalidate enctype="multipart/form-data" data-fk-simple data-feuer-cookie-analytics-track-form data-feuer-cookie-analytics-form="kontaktformular"
                data-config="<?php echo esc_attr((string) wp_json_encode($config)); ?>"
                data-default-fields="<?php echo esc_attr((string) wp_json_encode(Feuer_Kontaktform_Support_DB::default_fields())); ?>"
                data-ajax-url="<?php echo esc_url(admin_url('admin-ajax.php')); ?>"
                data-file-types="<?php echo esc_attr((string) ($settings['allowed_file_types'] ?? '')); ?>"
                data-max-file-mb="<?php echo esc_attr((string) ($settings['max_upload_mb'] ?? 8)); ?>"
            >
                <input type="hidden" name="action" value="feuer_support_submit_ticket">
                <input type="hidden" name="nonce" value="<?php echo esc_attr(wp_create_nonce(self::NONCE_ACTION)); ?>">
                <input type="hidden" name="captcha_token" value="<?php echo esc_attr((string) $captcha['token']); ?>">
                <?php if (! empty($settings['antispam_honeypot_enabled'])) : ?>
                    <label class="fk-simple__honeypot" aria-hidden="true">Company<input type="text" name="company" value="" tabindex="-1" autocomplete="off"></label>
                <?php endif; ?>

                <header class="fk-simple__head fk-reveal">
                    <span class="fk-simple__badge" aria-hidden="true"><?php echo $envelope; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG. ?></span>
                    <div>
                        <p class="fk-simple__eyebrow">Kontakt</p>
                        <h2 class="fk-simple__title">Schreiben Sie uns</h2>
                        <p class="fk-simple__lead">Die Felder sind bereit. Wählen Sie nur noch Abteilung und Thema, dann geht Ihre Nachricht direkt an die richtige Stelle.</p>
                    </div>
                </header>

                <div class="fk-simple__route">
                    <div class="fk-f fk-f--select fk-reveal<?php echo $hide_department ? ' is-hidden-choice' : ''; ?>" data-field-key="__department"<?php echo $hide_department ? ' hidden' : ''; ?>>
                        <select id="<?php echo esc_attr($uid); ?>-dep" name="department_id" data-department-input required>
                            <option value="">Bitte wählen</option>
                            <?php foreach ($config as $department) : ?>
                                <option value="<?php echo esc_attr((string) $department['id']); ?>" <?php selected($department_id, (int) $department['id']); ?>><?php echo esc_html((string) $department['name']); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <label for="<?php echo esc_attr($uid); ?>-dep">Abteilung *</label>
                        <em class="fk-f__error" id="<?php echo esc_attr($uid); ?>-dep-error"></em>
                    </div>
                    <div class="fk-f fk-f--select fk-reveal" data-field-key="__topic"<?php echo $hide_topic ? ' hidden' : ''; ?>>
                        <select id="<?php echo esc_attr($uid); ?>-top" name="topic_id" data-topic-input data-preset="<?php echo esc_attr((string) $direct_topic); ?>" required>
                            <option value="">Bitte wählen</option>
                        </select>
                        <label for="<?php echo esc_attr($uid); ?>-top">Thema *</label>
                        <em class="fk-f__error" id="<?php echo esc_attr($uid); ?>-top-error"></em>
                    </div>
                </div>

                <div class="fk-simple__fields" data-fields></div>

                <fieldset class="fk-simple__reply fk-reveal">
                    <legend>Wie sollen wir uns melden?</legend>
                    <label class="fk-pill"><input type="radio" name="reply_channel" value="email" checked><span><?php echo $envelope; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG. ?>Per E-Mail</span></label>
                    <label class="fk-pill"><input type="radio" name="reply_channel" value="telefon"><span><svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><path d="M6.6 3.5h3l1.5 4-2 1.3a11 11 0 0 0 6 6l1.4-2 4 1.5v3a2 2 0 0 1-2.2 2A16.5 16.5 0 0 1 4.5 5.7a2 2 0 0 1 2.1-2.2z" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/></svg>Rückruf per Telefon</span></label>
                </fieldset>

                <div class="fk-simple__check fk-reveal">
                    <div class="fk-f fk-f--captcha" data-field-key="__captcha">
                        <input id="<?php echo esc_attr($uid); ?>-cap" type="text" name="captcha_answer" inputmode="numeric" autocomplete="off" placeholder=" " required>
                        <label for="<?php echo esc_attr($uid); ?>-cap" data-captcha-question>Sicherheitsfrage: <?php echo esc_html((string) $captcha['question']); ?></label>
                        <em class="fk-f__error"></em>
                    </div>
                    <?php if ($privacy_enabled) : ?>
                        <label class="fk-simple__privacy" data-field-key="__privacy">
                            <input type="checkbox" name="privacy" value="yes">
                            <span class="fk-simple__tick" aria-hidden="true"></span>
                            <span><?php echo esc_html((string) $settings['privacy_text']); ?>
                                <?php if ($privacy_url !== '') : ?> <a href="<?php echo esc_url($privacy_url); ?>" target="_blank" rel="noopener">Datenschutzerklärung</a><?php endif; ?></span>
                            <em class="fk-f__error"></em>
                        </label>
                    <?php endif; ?>
                    <?php $this->render_external_captcha($settings, 'fk-simple__message', 'fk-simple__ghost'); ?>
                </div>

                <div class="fk-simple__message" data-message role="status" aria-live="polite" hidden></div>

                <div class="fk-simple__actions fk-reveal">
                    <button type="submit" class="fk-simple__send" data-send>
                        <span class="fk-simple__send-icon" aria-hidden="true"><?php echo $envelope; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG. ?></span>
                        <span class="fk-simple__send-label" data-send-label>Anfrage senden</span>
                    </button>
                    <p class="fk-simple__hint">* Pflichtfeld. Sie erhalten eine Anfrage-Nr. und einen Link zum Status.</p>
                </div>

                <ol class="fk-simple__status" data-send-status hidden aria-live="polite">
                    <li data-stage="pack"><span class="fk-simple__dot" aria-hidden="true"></span>Brief wird verpackt</li>
                    <li data-stage="save"><span class="fk-simple__dot" aria-hidden="true"></span>Anfrage gespeichert</li>
                    <li data-stage="deliver"><span class="fk-simple__dot" aria-hidden="true"></span>An die Abteilung zugestellt</li>
                </ol>

                <section class="fk-simple__done" data-done hidden>
                    <span class="fk-simple__done-art" data-fk-art="done" aria-hidden="true"></span>
                    <p class="fk-simple__eyebrow">Gesendet</p>
                    <h2 class="fk-simple__title" tabindex="-1" data-done-heading>Vielen Dank für Ihre Nachricht.</h2>
                    <p class="fk-simple__ticket">Ihre Anfrage-Nr. <strong data-done-ticket></strong></p>
                    <p class="fk-simple__lead" data-done-text></p>
                    <div class="fk-simple__done-actions">
                        <a class="fk-simple__send" href="#" data-done-status hidden>Status ansehen</a>
                        <button type="button" class="fk-simple__ghost" data-done-again>Neue Anfrage schreiben</button>
                    </div>
                </section>
            </form>
        </div>
        <?php
        return (string) ob_get_clean();
    }

    private function request_slug(string $key): string
    {
        $keys = [$key];
        if ($key === 'feuer_department') {
            $keys[] = 'abteilung';
        } elseif ($key === 'feuer_topic') {
            $keys[] = 'thema';
        }

        foreach ($keys as $candidate) {
            $value = sanitize_title((string) wp_unslash($_GET[$candidate] ?? ''));
            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    private function resolve_direct_selection(array $config, string $department_slug, string $topic_slug): array
    {
        $department_id = 0;
        $topic_id = 0;
        $selected_department = null;

        if ($department_slug !== '') {
            foreach ($config as $department) {
                if ((string) ($department['slug'] ?? '') !== $department_slug) {
                    continue;
                }

                $selected_department = $department;
                $department_id = (int) ($department['id'] ?? 0);
                break;
            }
        }

        if ($selected_department === null && $topic_slug !== '') {
            foreach ($config as $department) {
                foreach ((array) ($department['topics'] ?? []) as $topic) {
                    if ((string) ($topic['slug'] ?? '') !== $topic_slug) {
                        continue;
                    }

                    $selected_department = $department;
                    $department_id = (int) ($department['id'] ?? 0);
                    break 2;
                }
            }
        }

        if ($selected_department === null && count($config) === 1) {
            $selected_department = $config[0];
            $department_id = (int) ($selected_department['id'] ?? 0);
        }

        if ($selected_department !== null && $topic_slug !== '') {
            foreach ((array) ($selected_department['topics'] ?? []) as $topic) {
                if ((string) ($topic['slug'] ?? '') !== $topic_slug) {
                    continue;
                }

                $topic_id = (int) ($topic['id'] ?? 0);
                break;
            }
        }

        if ($topic_id === 0 && $selected_department !== null && count((array) ($selected_department['topics'] ?? [])) === 1) {
            $topic_id = (int) ($selected_department['topics'][0]['id'] ?? 0);
        }

        return [
            'department_id' => $department_id,
            'topic_id' => $topic_id,
        ];
    }

    private function collect_values(array $topic, array $settings): array
    {
        $raw = isset($_POST['fields']) && is_array($_POST['fields']) ? wp_unslash($_POST['fields']) : [];
        $fields = [];
        $errors = [];

        foreach ((array) $topic['fields'] as $field) {
            $key = sanitize_key((string) ($field['key'] ?? ''));
            if ($key === '') {
                continue;
            }

            if (($field['type'] ?? '') === 'file') {
                $value = $this->handle_upload($key, $settings);
                if (! empty($_FILES['fields']['name'][$key]) && $value === '') {
                    $errors[$key] = 'Die Datei konnte nicht hochgeladen werden. Bitte prüfen Sie Format und Größe.';
                }
            } else {
                $value = isset($raw[$key]) ? sanitize_textarea_field((string) $raw[$key]) : '';
                if (($field['type'] ?? '') === 'email') {
                    $value = sanitize_email($value);
                }
            }

            if (! isset($errors[$key]) && ! empty($field['required']) && $value === '') {
                $errors[$key] = 'Dieses Feld ist erforderlich.';
            } elseif (! isset($errors[$key]) && ($field['type'] ?? '') === 'email' && $value !== '' && ! is_email($value)) {
                $errors[$key] = 'Bitte geben Sie eine gültige E-Mail-Adresse ein.';
            } elseif (! isset($errors[$key]) && ($field['type'] ?? '') === 'select' && $value !== '') {
                $options = array_map('strval', (array) ($field['options'] ?? []));
                if ($options !== [] && ! in_array($value, $options, true)) {
                    $errors[$key] = 'Bitte wählen Sie einen gültigen Wert aus der Liste.';
                }
            }

            $fields[$key] = $value;
        }

        return ['fields' => $fields, 'errors' => $errors];
    }

    private function handle_upload(string $key, array $settings): string
    {
        if (empty($_FILES['fields']['name'][$key])) {
            return '';
        }

        require_once ABSPATH . 'wp-admin/includes/file.php';

        $max_bytes = max(1, absint($settings['max_upload_mb'] ?? 8)) * MB_IN_BYTES;
        $size = absint($_FILES['fields']['size'][$key]);
        if ($size > $max_bytes) {
            return '';
        }

        $mimes = $this->allowed_mimes((string) ($settings['allowed_file_types'] ?? ''));

        $file = [
            'name' => $_FILES['fields']['name'][$key],
            'type' => $_FILES['fields']['type'][$key],
            'tmp_name' => $_FILES['fields']['tmp_name'][$key],
            'error' => $_FILES['fields']['error'][$key],
            'size' => $_FILES['fields']['size'][$key],
        ];

        $result = wp_handle_upload($file, [
            'test_form' => false,
            'mimes' => $mimes,
        ]);

        if (! is_array($result) || empty($result['url'])) {
            return '';
        }

        return esc_url_raw((string) $result['url']);
    }

    private function allowed_mimes(string $types): array
    {
        $known = [
            'pdf' => 'application/pdf',
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'doc' => 'application/msword',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'xls' => 'application/vnd.ms-excel',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'txt' => 'text/plain',
        ];
        $mimes = [];

        foreach (preg_split('/[\s,;]+/', strtolower($types)) ?: [] as $type) {
            $type = preg_replace('/[^a-z0-9]/', '', $type) ?: '';
            if ($type !== '' && isset($known[$type])) {
                $mimes[$type] = $known[$type];
            }
        }

        return $mimes !== [] ? $mimes : [
            'pdf' => 'application/pdf',
            'jpg|jpeg' => 'image/jpeg',
            'png' => 'image/png',
        ];
    }

    private function create_captcha(): array
    {
        $a = random_int(2, 9);
        $b = random_int(2, 9);
        $token = wp_generate_password(24, false, false);
        set_transient(self::CAPTCHA_PREFIX . $token, (string) ($a + $b), 15 * MINUTE_IN_SECONDS);

        return [
            'token' => $token,
            'question' => sprintf('%d + %d = ?', $a, $b),
        ];
    }

    private function validate_captcha(string $token, string $answer): bool
    {
        if ($token === '' || $answer === '') {
            return false;
        }

        $expected = get_transient(self::CAPTCHA_PREFIX . $token);
        delete_transient(self::CAPTCHA_PREFIX . $token);

        return is_string($expected) && hash_equals($expected, trim($answer));
    }

    /**
     * Eingerichteter externer Spam-Schutz (höchstens einer) oder [].
     *
     * @return array{}|array{provider:string,resource:string,label:string,site_key:string,secret:string,token_field:string,verify_url:string}
     */
    public static function external_captcha(array $settings): array
    {
        if (! empty($settings['turnstile_enabled'])) {
            $captcha = [
                'provider' => 'turnstile',
                'resource' => 'cloudflare-turnstile',
                'label' => 'Cloudflare Turnstile',
                'site_key' => (string) ($settings['turnstile_site_key'] ?? ''),
                'secret' => (string) ($settings['turnstile_secret_key'] ?? ''),
                'token_field' => 'cf-turnstile-response',
                'verify_url' => 'https://challenges.cloudflare.com/turnstile/v0/siteverify',
            ];
        } elseif (! empty($settings['recaptcha_enabled'])) {
            $captcha = [
                'provider' => 'recaptcha',
                'resource' => 'google-recaptcha',
                'label' => 'Google reCAPTCHA',
                'site_key' => (string) ($settings['recaptcha_site_key'] ?? ''),
                'secret' => (string) ($settings['recaptcha_secret_key'] ?? ''),
                'token_field' => 'g-recaptcha-response',
                'verify_url' => 'https://www.google.com/recaptcha/api/siteverify',
            ];
        } else {
            return [];
        }

        return $captcha['site_key'] === '' ? [] : $captcha;
    }

    /** Platzhalter ohne externes Skript: ob geladen wird, entscheidet fk-captcha.js im Browser (cache-sicher). */
    private function render_external_captcha(array $settings, string $notice_class, string $button_class): void
    {
        $captcha = self::external_captcha($settings);
        if ($captcha === []) {
            return;
        }
        ?>
                    <div class="fk-captcha" data-fk-captcha data-provider="<?php echo esc_attr($captcha['provider']); ?>" data-resource="<?php echo esc_attr($captcha['resource']); ?>" data-sitekey="<?php echo esc_attr($captcha['site_key']); ?>" hidden>
                        <input type="hidden" name="external_captcha" value="" data-fk-captcha-loaded>
                        <div data-fk-captcha-widget></div>
                        <div class="<?php echo esc_attr($notice_class); ?>" data-fk-captcha-notice hidden>
                            <p>Der zusätzliche Spam-Schutz (<?php echo esc_html($captcha['label']); ?>) ist ohne Ihre Cookie-Einwilligung ausgeschaltet. Sie können die Anfrage trotzdem senden. Wenn Sie die Cookie-Auswahl ändern, lädt die Seite neu und Ihre Eingaben gehen verloren.</p>
                            <button type="button" class="<?php echo esc_attr($button_class); ?>" data-fk-captcha-settings>Cookie-Einstellungen öffnen</button>
                        </div>
                    </div>
        <?php
    }

    private function validate_external_antispam(array $settings): array
    {
        $captcha = self::external_captcha($settings);
        // Nur prüfen, was der Absender auch sehen konnte: Skript geladen (fk-captcha.js) und Einwilligung gültig.
        // Die eigene Sicherheitsfrage ist davon unabhängig immer Pflicht.
        $loaded = sanitize_key((string) wp_unslash($_POST['external_captcha'] ?? '')) === 'loaded';
        if ($captcha === [] || ! $loaded || ! $this->external_resource_allowed($captcha['resource'])) {
            return ['error' => ''];
        }

        $token = sanitize_text_field((string) wp_unslash($_POST[$captcha['token_field']] ?? ''));
        if ($captcha['secret'] === '' || $token === '') {
            return ['error' => 'Bitte bestätigen Sie die Sicherheitsprüfung.'];
        }

        return $this->verify_antispam_token($captcha['verify_url'], $captcha['secret'], $token);
    }

    private function external_resource_allowed(string $resource): bool
    {
        return function_exists('feuer_cookie_analytics_consent_allows')
            && feuer_cookie_analytics_consent_allows('feuer-kontaktform', $resource);
    }

    private function verify_antispam_token(string $url, string $secret, string $token): array
    {
        $response = wp_remote_post($url, [
            'timeout' => 8,
            'body' => [
                'secret' => $secret,
                'response' => $token,
                'remoteip' => $this->current_ip(),
            ],
        ]);

        if (is_wp_error($response)) {
            return ['error' => 'Die externe Sicherheitsprüfung ist gerade nicht erreichbar.'];
        }

        $decoded = json_decode((string) wp_remote_retrieve_body($response), true);
        if (! is_array($decoded) || empty($decoded['success'])) {
            return ['error' => 'Die externe Sicherheitsprüfung wurde nicht bestätigt.'];
        }

        return ['error' => ''];
    }

    private function current_ip(): string
    {
        $candidate = (string) ($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ($_SERVER['REMOTE_ADDR'] ?? ''));
        return sanitize_text_field(explode(',', $candidate)[0]);
    }

    private function clear_legacy_visitor_cookie(): void
    {
        if (! isset($_COOKIE[self::COOKIE_NAME]) || headers_sent()) {
            return;
        }

        $options = [
            'expires' => time() - YEAR_IN_SECONDS,
            'path' => defined('COOKIEPATH') && COOKIEPATH ? COOKIEPATH : '/',
            'secure' => is_ssl(),
            'httponly' => true,
            'samesite' => 'Lax',
        ];
        if (defined('COOKIE_DOMAIN') && COOKIE_DOMAIN) {
            $options['domain'] = COOKIE_DOMAIN;
        }

        setcookie(self::COOKIE_NAME, '', $options);
        unset($_COOKIE[self::COOKIE_NAME]);
    }

    private function browser_label(): string
    {
        $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
        if (stripos($ua, 'Firefox') !== false) {
            return 'Firefox';
        }
        if (stripos($ua, 'Edg') !== false) {
            return 'Edge';
        }
        if (stripos($ua, 'Chrome') !== false) {
            return 'Chrome';
        }
        if (stripos($ua, 'Safari') !== false) {
            return 'Safari';
        }
        return 'Unbekannt';
    }

    private function device_type(): string
    {
        $ua = strtolower((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
        if (str_contains($ua, 'tablet') || str_contains($ua, 'ipad')) {
            return 'tablet';
        }
        if (str_contains($ua, 'mobile') || str_contains($ua, 'android') || str_contains($ua, 'iphone')) {
            return 'mobile';
        }
        return 'desktop';
    }
}
