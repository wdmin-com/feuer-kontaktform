<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Admin pages of the new ticket desk. Each page is a small React app
 * (WordPress' bundled wp.element, no build step) talking to the REST API.
 *
 * - Ticket-Desk:      inbox with list, detail, replies and bulk actions
 * - Übersicht:        dashboard with figures for a period
 * - Automatisierung:  rules, canned responses, business hours, timers,
 *                     status page and notification channels
 */
final class Feuer_Kontaktform_Support_Desk_Page
{
    public const DESK_SLUG = 'feuer-kontaktform-desk';
    public const DASHBOARD_SLUG = 'feuer-kontaktform-overview';
    public const AUTOMATION_SLUG = 'feuer-kontaktform-automation';
    private const PARENT = 'feuer-kontaktform';

    public function __construct(
        private Feuer_Kontaktform_Support_Access $access,
        private ?Feuer_Kontaktform_Support_DB $db = null
    )
    {
    }

    public function register(): void
    {
        add_action('admin_menu', [$this, 'menu'], 11);
        add_action('admin_enqueue_scripts', [$this, 'assets']);
    }

    public function menu(): void
    {
        if ($this->access->can(Feuer_Kontaktform_Support_Access::TICKETS_VIEW)) {
            $awaiting = $this->awaiting_count();
            add_submenu_page(self::PARENT, 'Ticket-Desk', 'Ticket-Desk' . $this->bubble($awaiting), 'read', self::DESK_SLUG, [$this, 'render'], 0);
            $this->add_parent_bubble($awaiting);
            add_submenu_page(self::PARENT, 'Übersicht', 'Übersicht', 'read', self::DASHBOARD_SLUG, [$this, 'render'], 1);
        }
        if ($this->access->can(Feuer_Kontaktform_Support_Access::SETTINGS_MANAGE)) {
            add_submenu_page(self::PARENT, 'Automatisierung', 'Automatisierung', 'read', self::AUTOMATION_SLUG, [$this, 'render'], 2);
        }
    }

    /**
     * Requests that wait for an answer from the team: new ones and those
     * where the customer wrote again after the last answer.
     */
    private function awaiting_count(): int
    {
        if (! $this->db) {
            return 0;
        }
        try {
            return (int) ($this->db->desk_counts(current_time('mysql'))['awaiting'] ?? 0);
        } catch (Throwable $exception) {
            return 0;
        }
    }

    private function bubble(int $count): string
    {
        if ($count <= 0) {
            return '';
        }
        return sprintf(
            ' <span class="awaiting-mod count-%1$d"><span class="pending-count" aria-hidden="true">%1$d</span><span class="screen-reader-text">%1$d unbeantwortet</span></span>',
            $count
        );
    }

    /** Same counter on the top-level "Kontaktform" menu, like WordPress does for comments. */
    private function add_parent_bubble(int $count): void
    {
        global $menu;
        if ($count <= 0 || ! is_array($menu)) {
            return;
        }
        foreach ($menu as $index => $item) {
            if (($item[2] ?? '') === self::PARENT && ! str_contains((string) $item[0], 'awaiting-mod')) {
                $menu[$index][0] .= $this->bubble($count);
                return;
            }
        }
    }

    private function current_app(string $hook): string
    {
        foreach (['desk' => self::DESK_SLUG, 'dashboard' => self::DASHBOARD_SLUG, 'automation' => self::AUTOMATION_SLUG] as $app => $slug) {
            if (str_ends_with($hook, '_page_' . $slug)) {
                return $app;
            }
        }
        return '';
    }

    public function assets(string $hook): void
    {
        $app = $this->current_app($hook);
        if ($app === '') {
            return;
        }

        $version = FEUER_KONTAKTFORM_VERSION;
        $url = FEUER_KONTAKTFORM_URL;
        wp_enqueue_style('feuer-kontaktform-tokens', $url . 'assets/css/fk-tokens.css', [], $version);
        wp_enqueue_style('feuer-kontaktform-components', $url . 'assets/css/fk-components.css', ['feuer-kontaktform-tokens'], $version);
        wp_enqueue_style('feuer-kontaktform-desk', $url . 'assets/css/fk-desk.css', ['feuer-kontaktform-components', 'dashicons'], $version);
        wp_enqueue_style('feuer-kontaktform-motion', $url . 'assets/css/fk-motion.css', ['feuer-kontaktform-desk'], $version);

        wp_enqueue_script('feuer-kontaktform-motion', $url . 'assets/js/fk-motion.js', [], $version, true);
        // Mail pictures for empty states and the Übersicht header, send animation for replies.
        wp_enqueue_script('feuer-kontaktform-mail', $url . 'assets/js/fk-mail.js', [], $version, true);
        wp_enqueue_script('feuer-kontaktform-ui', $url . 'assets/js/fk-ui.js', ['wp-element', 'wp-api-fetch', 'feuer-kontaktform-motion', 'feuer-kontaktform-mail'], $version, true);
        wp_enqueue_script('feuer-kontaktform-notify', $url . 'assets/js/fk-notify.js', ['feuer-kontaktform-ui'], $version, true);
        $script = ['desk' => 'fk-desk.js', 'dashboard' => 'fk-dashboard.js', 'automation' => 'fk-automation.js'][$app];
        wp_enqueue_script('feuer-kontaktform-' . $app, $url . 'assets/js/' . $script, ['feuer-kontaktform-ui', 'feuer-kontaktform-notify'], $version, true);

        $user = wp_get_current_user();
        wp_add_inline_script('feuer-kontaktform-ui', 'window.fkDeskConfig = ' . wp_json_encode([
            'app' => $app,
            'restNamespace' => Feuer_Kontaktform_Support_Rest::REST_NAMESPACE,
            'deskUrl' => admin_url('admin.php?page=' . self::DESK_SLUG),
            'legacyUrl' => admin_url('admin.php?page=feuer-kontaktform-tickets'),
            'blockedUrl' => admin_url('admin.php?page=' . Feuer_Kontaktform_Support_Blocklist::PAGE_SLUG),
            'settingsUrl' => admin_url('admin.php?page=feuer-kontaktform-settings'),
            'dashboardUrl' => admin_url('admin.php?page=' . self::DASHBOARD_SLUG),
            'automationUrl' => admin_url('admin.php?page=' . self::AUTOMATION_SLUG),
            'pushWorkerUrl' => $url . 'assets/js/fk-push-sw.js?ver=' . rawurlencode($version),
            'pushScope' => wp_parse_url($url . 'assets/js/', PHP_URL_PATH),
            'user' => [
                'id' => (int) $user->ID,
                'name' => (string) $user->display_name,
                'canReply' => $this->access->can(Feuer_Kontaktform_Support_Access::TICKETS_REPLY),
                'canManage' => $this->access->can(Feuer_Kontaktform_Support_Access::SETTINGS_MANAGE),
            ],
            'siteName' => (string) get_bloginfo('name'),
        ]) . ';', 'before');
    }

    public function render(): void
    {
        $titles = ['desk' => 'Ticket-Desk', 'dashboard' => 'Übersicht', 'automation' => 'Automatisierung'];
        $app = $this->current_app((string) (get_current_screen()->id ?? ''));
        echo '<div class="wrap fk-desk-wrap">';
        echo '<h1 class="screen-reader-text">' . esc_html($titles[$app] ?? 'Ticket-Desk') . '</h1>';
        echo '<div id="fk-app" class="fk-ui" data-app="' . esc_attr($app) . '"><p class="fk-muted" style="padding:24px">Wird geladen …</p></div>';
        echo '<noscript><div class="notice notice-error"><p>Der Ticket-Desk benötigt JavaScript. Die klassische Ansicht finden Sie unter <a href="' . esc_url(admin_url('admin.php?page=feuer-kontaktform-tickets')) . '">Anfragen</a>.</p></div></noscript>';
        echo '</div>';
    }
}
