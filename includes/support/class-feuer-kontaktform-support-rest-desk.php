<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

/**
 * REST routes of the dashboard, the automation settings and the personal
 * notification settings (namespace feuer-kontaktform/v1).
 */
final class Feuer_Kontaktform_Support_Rest_Desk
{
    private const PERIODS = [7, 30, 90, 365];

    public function __construct(
        private Feuer_Kontaktform_Support_Ticket_Store $store,
        private Feuer_Kontaktform_Support_Access $access,
        private ?Feuer_Kontaktform_Support_Notifications $notifications = null,
        private ?Feuer_Kontaktform_Support_Telegram $telegram = null
    ) {
    }

    public function register(): void
    {
        add_action('rest_api_init', [$this, 'register_routes']);
    }

    public function register_routes(): void
    {
        $ns = Feuer_Kontaktform_Support_Rest::REST_NAMESPACE;
        $view = fn (): bool => $this->access->can(Feuer_Kontaktform_Support_Access::TICKETS_VIEW);
        $manage = fn (): bool => $this->access->can(Feuer_Kontaktform_Support_Access::SETTINGS_MANAGE);

        register_rest_route($ns, '/reports', [
            'methods' => 'GET',
            'callback' => [$this, 'get_reports'],
            'permission_callback' => $view,
            'args' => ['days' => ['type' => 'integer', 'enum' => self::PERIODS, 'default' => 30]],
        ]);

        register_rest_route($ns, '/desk-settings', [
            ['methods' => 'GET', 'callback' => [$this, 'get_desk_settings'], 'permission_callback' => $manage],
            ['methods' => 'POST', 'callback' => [$this, 'save_desk_settings'], 'permission_callback' => $manage,
                'args' => ['settings' => ['type' => 'object', 'required' => true]]],
        ]);

        register_rest_route($ns, '/notification-channels', [
            ['methods' => 'GET', 'callback' => fn (): WP_REST_Response => new WP_REST_Response(Feuer_Kontaktform_Support_Notifications::public_channels()), 'permission_callback' => $manage],
            ['methods' => 'POST', 'callback' => [$this, 'save_channels'], 'permission_callback' => $manage,
                'args' => ['channels' => ['type' => 'object', 'required' => true]]],
        ]);

        register_rest_route($ns, '/me/notifications', [
            ['methods' => 'GET', 'callback' => [$this, 'get_my_notifications'], 'permission_callback' => $view],
            ['methods' => 'POST', 'callback' => [$this, 'save_my_notifications'], 'permission_callback' => $view,
                'args' => ['prefs' => ['type' => 'object', 'required' => true]]],
        ]);

        register_rest_route($ns, '/me/notifications/test', [
            'methods' => 'POST',
            'callback' => [$this, 'test_my_notifications'],
            'permission_callback' => $view,
        ]);

        register_rest_route($ns, '/me/push-subscriptions', [
            ['methods' => 'POST', 'callback' => [$this, 'add_push_subscription'], 'permission_callback' => $view,
                'args' => ['subscription' => ['type' => 'object', 'required' => true], 'label' => ['type' => 'string', 'default' => '']]],
            ['methods' => 'DELETE', 'callback' => [$this, 'remove_push_subscription'], 'permission_callback' => $view,
                'args' => ['endpoint' => ['type' => 'string', 'required' => true]]],
        ]);
    }

    public function get_reports(WP_REST_Request $request): WP_REST_Response
    {
        $days = in_array((int) $request['days'], self::PERIODS, true) ? (int) $request['days'] : 30;
        $now = new DateTimeImmutable(current_time('mysql'), wp_timezone());
        $from = $now->modify('-' . ($days - 1) . ' days')->setTime(0, 0);
        $rows = $this->store->report_rows($from->format('Y-m-d H:i:s'), $now->format('Y-m-d H:i:s'));

        return new WP_REST_Response([
            'days' => $days,
            'from' => $from->format(DATE_ATOM),
            'to' => $now->format(DATE_ATOM),
            'counts' => $this->store->desk_counts($now->format('Y-m-d H:i:s')),
            'report' => Feuer_Kontaktform_Support_Reports::build($rows, $from, $now),
        ]);
    }

    public function get_desk_settings(): WP_REST_Response
    {
        return new WP_REST_Response($this->desk_settings_payload(Feuer_Kontaktform_Support_Desk_Settings::get()));
    }

    public function save_desk_settings(WP_REST_Request $request): WP_REST_Response
    {
        $input = is_array($request['settings']) ? $request['settings'] : [];
        $saved = Feuer_Kontaktform_Support_Desk_Settings::save($input);
        $this->store->log('desk_settings_saved', 'settings', 0, ['actor_id' => get_current_user_id()]);

        return new WP_REST_Response($this->desk_settings_payload($saved));
    }

    private function desk_settings_payload(array $settings): array
    {
        $page_id = (int) ($settings['status_page']['page_id'] ?? 0);
        return [
            'settings' => $settings,
            'status_page_url' => $page_id > 0 && function_exists('get_permalink') ? (string) get_permalink($page_id) : '',
            'fallback_status_url' => admin_url('admin-post.php?action=' . Feuer_Kontaktform_Support_Status_Page::ACTION),
            'options' => [
                'triggers' => ['ticket_created' => 'Neue Anfrage', 'customer_reply' => 'Antwort des Absenders'],
                'fields' => ['subject' => 'Betreff', 'message' => 'Nachricht', 'sender_email' => 'E-Mail des Absenders', 'department_id' => 'Abteilung', 'topic_id' => 'Thema', 'origin' => 'Eingangsweg'],
                'operators' => ['contains' => 'enthält', 'not_contains' => 'enthält nicht', 'equals' => 'ist gleich', 'ends_with' => 'endet auf'],
                'actions' => ['set_priority' => 'Priorität setzen', 'assign' => 'Zuweisen an', 'add_tag' => 'Schlagwort hinzufügen', 'set_status' => 'Status setzen'],
                'statuses' => ['in_progress' => 'In Bearbeitung', 'resolved' => 'Erledigt', 'spam' => 'Spam'],
                'origins' => ['web_form' => 'Kontaktformular', 'direct_email' => 'E-Mail'],
            ],
        ];
    }

    /** @return WP_REST_Response|WP_Error */
    public function save_channels(WP_REST_Request $request)
    {
        $input = is_array($request['channels']) ? $request['channels'] : [];
        try {
            Feuer_Kontaktform_Support_Notifications::save_channels($input);
        } catch (Throwable $exception) {
            return new WP_Error('feuer_channels_failed', $exception->getMessage(), ['status' => 500]);
        }
        $this->store->log('notification_channels_saved', 'settings', 0, ['actor_id' => get_current_user_id()]);

        return new WP_REST_Response(Feuer_Kontaktform_Support_Notifications::public_channels());
    }

    public function get_my_notifications(): WP_REST_Response
    {
        return new WP_REST_Response($this->my_payload(get_current_user_id()));
    }

    public function save_my_notifications(WP_REST_Request $request): WP_REST_Response
    {
        $user_id = get_current_user_id();
        Feuer_Kontaktform_Support_Notifications::save_prefs($user_id, is_array($request['prefs']) ? $request['prefs'] : []);

        return new WP_REST_Response($this->my_payload($user_id));
    }

    /** @return WP_REST_Response|WP_Error */
    public function test_my_notifications()
    {
        if (! $this->notifications) {
            return new WP_Error('feuer_notifications_unavailable', 'Benachrichtigungen sind nicht verfügbar.', ['status' => 500]);
        }
        return new WP_REST_Response(['results' => $this->notifications->send_test(get_current_user_id())]);
    }

    /** @return WP_REST_Response|WP_Error */
    public function add_push_subscription(WP_REST_Request $request)
    {
        $subscription = is_array($request['subscription']) ? $request['subscription'] : [];
        if (! Feuer_Kontaktform_Support_Notifications::add_push_subscription(get_current_user_id(), $subscription, (string) $request['label'])) {
            return new WP_Error('feuer_push_invalid', 'Das Browser-Abo ist ungültig.', ['status' => 400]);
        }
        return new WP_REST_Response($this->my_payload(get_current_user_id()));
    }

    public function remove_push_subscription(WP_REST_Request $request): WP_REST_Response
    {
        Feuer_Kontaktform_Support_Notifications::remove_push_subscription(get_current_user_id(), (string) $request['endpoint']);
        return new WP_REST_Response($this->my_payload(get_current_user_id()));
    }

    private function my_payload(int $user_id): array
    {
        $user = wp_get_current_user();
        return [
            'prefs' => Feuer_Kontaktform_Support_Notifications::get_prefs($user_id),
            'events' => Feuer_Kontaktform_Support_Notifications::EVENTS,
            'channels' => Feuer_Kontaktform_Support_Notifications::CHANNELS,
            'available' => [
                'email' => (string) ($user->user_email ?? ''),
                'telegram' => $this->telegram ? $this->telegram->is_linked($user_id) : false,
                'webpush' => Feuer_Kontaktform_Support_Notifications::public_channels()['webpush'],
                'signal' => Feuer_Kontaktform_Support_Notifications::public_channels()['signal']['enabled'],
                'signal_risk' => Feuer_Kontaktform_Support_Signal::RISK_TEXT,
            ],
            'push_subscriptions' => array_map(
                static fn (array $s): array => ['endpoint' => (string) $s['endpoint'], 'label' => (string) ($s['label'] ?? ''), 'created_at' => (string) ($s['created_at'] ?? '')],
                Feuer_Kontaktform_Support_Notifications::get_push_subscriptions($user_id)
            ),
        ];
    }
}
