<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

/**
 * REST API for the ticket desk (namespace feuer-kontaktform/v1).
 *
 * Authentication is the standard WordPress cookie + X-WP-Nonce flow; every route
 * checks the plugin's role permissions. Responses never contain IP addresses,
 * user agents or access tokens.
 */
final class Feuer_Kontaktform_Support_Rest
{
    public const REST_NAMESPACE = 'feuer-kontaktform/v1';

    private const VIEWS = ['active', 'spam', 'trash', 'archived'];

    public const STATUS_LABELS = [
        'open' => 'Offen',
        'in_progress' => 'In Bearbeitung',
        'pending' => 'Wartet auf Rückmeldung',
        'quarantined' => 'Quarantäne',
        'resolved' => 'Erledigt',
        'spam' => 'Spam',
        'trash' => 'Papierkorb',
        'archived' => 'Archiviert',
    ];

    public function __construct(
        private Feuer_Kontaktform_Support_Ticket_Store $store,
        private Feuer_Kontaktform_Support_Access $access,
        private Feuer_Kontaktform_Support_Ticket_Service $tickets,
        private ?Feuer_Kontaktform_Support_Mailer $mailer = null,
        private ?Feuer_Kontaktform_Support_Blocklist $blocklist = null
    ) {
    }

    public function register(): void
    {
        add_action('rest_api_init', [$this, 'register_routes']);
    }

    public function register_routes(): void
    {
        $view = fn (): bool => $this->access->can(Feuer_Kontaktform_Support_Access::TICKETS_VIEW);
        $work = fn (): bool => $this->access->can(Feuer_Kontaktform_Support_Access::TICKETS_REPLY);
        $id_arg = ['id' => ['type' => 'integer', 'minimum' => 1, 'required' => true]];

        register_rest_route(self::REST_NAMESPACE, '/meta', [
            'methods' => 'GET',
            'callback' => [$this, 'get_meta'],
            'permission_callback' => $view,
        ]);

        register_rest_route(self::REST_NAMESPACE, '/tickets', [
            'methods' => 'GET',
            'callback' => [$this, 'list_tickets'],
            'permission_callback' => $view,
            'args' => [
                'page' => ['type' => 'integer', 'minimum' => 1, 'default' => 1],
                'per_page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 25],
                'search' => ['type' => 'string', 'default' => ''],
                'view' => ['type' => 'string', 'enum' => self::VIEWS, 'default' => 'active'],
                'status' => ['type' => 'string', 'enum' => ['', 'open', 'in_progress', 'pending', 'quarantined', 'resolved', 'unresolved'], 'default' => ''],
                'priority' => ['type' => 'string', 'enum' => array_merge([''], Feuer_Kontaktform_Support_Desk_Settings::PRIORITIES), 'default' => ''],
                'tag' => ['type' => 'string', 'default' => ''],
                'overdue' => ['type' => 'boolean', 'default' => false],
                'department_id' => ['type' => 'integer', 'minimum' => 0, 'default' => 0],
                'general' => ['type' => 'boolean', 'default' => false, 'description' => 'Nur Anfragen ohne Abteilung (Warteschlange „Allgemein“).'],
                'topic_id' => ['type' => 'integer', 'minimum' => 0, 'default' => 0],
                'assigned' => ['type' => 'string', 'default' => '', 'description' => '"me", "none" oder eine Benutzer-ID.'],
                'date_from' => ['type' => 'string', 'default' => ''],
                'date_to' => ['type' => 'string', 'default' => ''],
                'order' => ['type' => 'string', 'enum' => ['newest', 'oldest'], 'default' => 'newest'],
                'orderby' => ['type' => 'string', 'enum' => ['created', 'updated', 'due', 'priority'], 'default' => 'created'],
            ],
        ]);

        register_rest_route(self::REST_NAMESPACE, '/tickets/(?P<id>\d+)', [
            'methods' => 'GET',
            'callback' => [$this, 'get_ticket'],
            'permission_callback' => $view,
            'args' => $id_arg,
        ]);

        register_rest_route(self::REST_NAMESPACE, '/tickets/(?P<id>\d+)/workflow', [
            'methods' => 'POST',
            'callback' => [$this, 'apply_workflow'],
            'permission_callback' => $work,
            'args' => $id_arg + [
                'action' => ['type' => 'string', 'enum' => array_keys(Feuer_Kontaktform_Support_Ticket_Service::ACTIONS), 'required' => true],
            ],
        ]);

        register_rest_route(self::REST_NAMESPACE, '/tickets/(?P<id>\d+)/block', [
            'methods' => 'POST',
            'callback' => [$this, 'block_contact'],
            'permission_callback' => $work,
            'args' => $id_arg + ['blocked' => ['type' => 'boolean', 'required' => true]],
        ]);

        register_rest_route(self::REST_NAMESPACE, '/tickets/(?P<id>\d+)/assign', [
            'methods' => 'POST',
            'callback' => [$this, 'assign_ticket'],
            'permission_callback' => $work,
            'args' => $id_arg + ['user_id' => ['type' => 'integer', 'minimum' => 0, 'required' => true]],
        ]);

        register_rest_route(self::REST_NAMESPACE, '/tickets/(?P<id>\d+)/notes', [
            'methods' => 'POST',
            'callback' => [$this, 'add_note'],
            'permission_callback' => $work,
            'args' => $id_arg + ['body' => ['type' => 'string', 'required' => true, 'minLength' => 1]],
        ]);

        register_rest_route(self::REST_NAMESPACE, '/tickets/(?P<id>\d+)/reply', [
            'methods' => 'POST',
            'callback' => [$this, 'reply'],
            'permission_callback' => $work,
            'args' => $id_arg + ['message' => ['type' => 'string', 'required' => true, 'minLength' => 1]],
        ]);

        register_rest_route(self::REST_NAMESPACE, '/tickets/(?P<id>\d+)/priority', [
            'methods' => 'POST',
            'callback' => [$this, 'set_priority'],
            'permission_callback' => $work,
            'args' => $id_arg + ['priority' => ['type' => 'string', 'enum' => Feuer_Kontaktform_Support_Desk_Settings::PRIORITIES, 'required' => true]],
        ]);

        register_rest_route(self::REST_NAMESPACE, '/tickets/(?P<id>\d+)/tags', [
            'methods' => 'POST',
            'callback' => [$this, 'set_tags'],
            'permission_callback' => $work,
            'args' => $id_arg + ['tags' => ['type' => 'array', 'items' => ['type' => 'string'], 'required' => true, 'maxItems' => 20]],
        ]);

        register_rest_route(self::REST_NAMESPACE, '/tags', [
            'methods' => 'GET',
            'callback' => fn (): WP_REST_Response => new WP_REST_Response($this->store->get_all_tags()),
            'permission_callback' => $view,
        ]);

        register_rest_route(self::REST_NAMESPACE, '/attachments/(?P<id>\d+)', [
            'methods' => 'GET',
            'callback' => [$this, 'download_attachment'],
            'permission_callback' => $view,
            'args' => $id_arg,
        ]);

        register_rest_route(self::REST_NAMESPACE, '/tickets/bulk', [
            'methods' => 'POST',
            'callback' => [$this, 'bulk'],
            'permission_callback' => $work,
            'args' => [
                'ids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'required' => true, 'maxItems' => 200],
                'action' => ['type' => 'string', 'enum' => array_keys(Feuer_Kontaktform_Support_Ticket_Service::ACTIONS), 'required' => true],
            ],
        ]);
    }

    public function get_meta(WP_REST_Request $request): WP_REST_Response
    {
        $departments = array_map(
            static fn (array $d): array => ['id' => (int) $d['id'], 'name' => (string) $d['name'], 'active' => ! empty($d['is_active'])],
            $this->store->get_departments()
        );
        $topics = array_map(
            static fn (array $t): array => ['id' => (int) $t['id'], 'department_id' => (int) $t['department_id'], 'title' => (string) $t['title'], 'active' => ! empty($t['is_active'])],
            $this->store->get_topics()
        );
        $users = array_map(
            static fn ($u): array => ['id' => (int) $u->ID, 'name' => (string) $u->display_name],
            get_users(['fields' => ['ID', 'display_name'], 'role__in' => $this->access->team_roles(), 'orderby' => 'display_name'])
        );
        $counts = [];
        foreach (self::VIEWS as $view) {
            $counts[$view] = $this->store->count_tickets_by_view($view);
        }
        $desk_counts = [];
        foreach (self::desk_views(get_current_user_id()) as $key => $query) {
            $desk_counts[$key] = $this->store->query_tickets($query + ['per_page' => 1, 'page' => 1])['total'];
        }
        $desk = Feuer_Kontaktform_Support_Desk_Settings::get();

        return new WP_REST_Response([
            'departments' => $departments,
            'topics' => $topics,
            'users' => $users,
            'counts' => $counts,
            'desk_counts' => $desk_counts,
            'canned_responses' => $desk['canned_responses'],
            'statuses' => self::STATUS_LABELS,
            'priorities' => Feuer_Kontaktform_Support_Desk_Settings::PRIORITY_LABELS,
            'tags' => array_keys($this->store->get_all_tags()),
            'actions' => array_keys(Feuer_Kontaktform_Support_Ticket_Service::ACTIONS),
            'current_user' => [
                'id' => get_current_user_id(),
                'can_reply' => $this->access->can(Feuer_Kontaktform_Support_Access::TICKETS_REPLY),
                'is_admin' => $this->access->is_admin(),
                'can_route' => $this->access->is_admin(),
            ],
            'general_name' => class_exists('Feuer_Kontaktform_Support_Routing') ? Feuer_Kontaktform_Support_Routing::GENERAL_NAME : 'Allgemein',
        ]);
    }

    /**
     * Saved views of the desk navigation and the queries behind them.
     *
     * @return array<string,array{view:string,filters:array}>
     */
    public static function desk_views(int $user_id): array
    {
        return [
            'unresolved' => ['view' => 'active', 'filters' => ['status' => 'unresolved']],
            'mine' => ['view' => 'active', 'filters' => ['status' => 'unresolved', 'assigned_user_id' => max(1, $user_id)]],
            'unassigned' => ['view' => 'active', 'filters' => ['status' => 'unresolved', 'unassigned' => true]],
            'overdue' => ['view' => 'active', 'filters' => ['overdue' => true]],
            'pending' => ['view' => 'active', 'filters' => ['status' => 'pending']],
            'resolved' => ['view' => 'active', 'filters' => ['status' => 'resolved']],
        ];
    }

    public function list_tickets(WP_REST_Request $request): WP_REST_Response
    {
        $per_page = max(1, min(100, (int) $request['per_page']));
        $page = max(1, (int) $request['page']);
        $filters = [
            'status' => (string) $request['status'],
            'priority' => (string) $request['priority'],
            'tag' => (string) $request['tag'],
            'overdue' => ! empty($request['overdue']),
            'department_id' => (int) $request['department_id'],
            'general' => ! empty($request['general']),
            'topic_id' => (int) $request['topic_id'],
            'date_from' => (string) $request['date_from'],
            'date_to' => (string) $request['date_to'],
            'sort' => $request['order'] === 'oldest' ? 'oldest' : 'newest',
            'orderby' => in_array($request['orderby'], ['updated', 'due', 'priority'], true) ? (string) $request['orderby'] : 'created',
        ];

        $assigned = (string) $request['assigned'];
        if ($assigned === 'me') {
            $filters['assigned_user_id'] = get_current_user_id();
        } elseif ($assigned === 'none') {
            $filters['unassigned'] = true;
        } elseif (ctype_digit($assigned)) {
            $filters['assigned_user_id'] = (int) $assigned;
        }

        $view = in_array((string) $request['view'], self::VIEWS, true) ? (string) $request['view'] : 'active';
        $result = $this->store->query_tickets([
            'per_page' => $per_page,
            'page' => $page,
            'search' => (string) $request['search'],
            'view' => $view,
            'filters' => $filters,
        ]);

        $response = new WP_REST_Response(array_map([$this, 'ticket_summary'], $result['items']));
        $response->header('X-WP-Total', (string) $result['total']);
        $response->header('X-WP-TotalPages', (string) max(1, (int) ceil($result['total'] / $per_page)));

        return $response;
    }

    /** @return WP_REST_Response|WP_Error */
    public function get_ticket(WP_REST_Request $request)
    {
        $ticket = $this->store->get_ticket((int) $request['id']);
        if (! $ticket) {
            return $this->not_found();
        }

        return new WP_REST_Response($this->ticket_detail($ticket));
    }

    /** @return WP_REST_Response|WP_Error */
    public function apply_workflow(WP_REST_Request $request)
    {
        $result = $this->tickets->apply((int) $request['id'], (string) $request['action'], get_current_user_id());
        if (! $result['success']) {
            return match ($result['code']) {
                'not_found' => $this->not_found(),
                'not_allowed' => new WP_Error('feuer_action_not_allowed', 'Diese Aktion ist für den aktuellen Status nicht möglich.', ['status' => 409, 'ticket_status' => $result['status']]),
                default => new WP_Error('feuer_update_failed', 'Die Anfrage konnte nicht aktualisiert werden.', ['status' => 500]),
            };
        }

        return $this->get_ticket($request);
    }

    /**
     * Blockiert den Absender der Anfrage oder hebt die Blockierung auf.
     *
     * @return WP_REST_Response|WP_Error
     */
    public function block_contact(WP_REST_Request $request)
    {
        $ticket = $this->store->get_ticket((int) $request['id']);
        if (! $ticket) {
            return $this->not_found();
        }
        if (! $this->blocklist) {
            return new WP_Error('feuer_block_failed', 'Blockieren ist nicht verfügbar.', ['status' => 500]);
        }
        if (! empty($request['blocked'])) {
            $result = $this->blocklist->block((int) $ticket['id'], get_current_user_id());
            if (! $result['success']) {
                return new WP_Error('feuer_block_failed', $result['message'], ['status' => 409]);
            }
        } else {
            $this->blocklist->unblock((string) $ticket['sender_email'], get_current_user_id());
        }

        return $this->get_ticket($request);
    }

    /** @return WP_REST_Response|WP_Error */
    public function assign_ticket(WP_REST_Request $request)
    {
        $ticket_id = (int) $request['id'];
        if (! $this->store->get_ticket($ticket_id)) {
            return $this->not_found();
        }
        if (! $this->store->assign_ticket($ticket_id, (int) $request['user_id'], get_current_user_id())) {
            return new WP_Error('feuer_assign_failed', 'Die Zuständigkeit konnte nicht gespeichert werden.', ['status' => 400]);
        }

        return $this->get_ticket($request);
    }

    /** @return WP_REST_Response|WP_Error */
    public function add_note(WP_REST_Request $request)
    {
        $ticket_id = (int) $request['id'];
        if (! $this->store->get_ticket($ticket_id)) {
            return $this->not_found();
        }
        if (! $this->store->add_ticket_note($ticket_id, get_current_user_id(), (string) $request['body'])) {
            return new WP_Error('feuer_note_failed', 'Die Notiz konnte nicht gespeichert werden.', ['status' => 400]);
        }

        return $this->get_ticket($request);
    }

    /** @return WP_REST_Response|WP_Error */
    public function reply(WP_REST_Request $request)
    {
        $error = $this->send_reply((int) $request['id'], (string) $request['message']);

        return $error ?? $this->get_ticket($request);
    }

    /**
     * Sendet eine Antwort an den Absender und speichert sie im Verlauf.
     * Die Berechtigung prüft der Aufrufer (REST-Route bzw. Vorschauseite).
     */
    public function send_reply(int $ticket_id, string $text): ?WP_Error
    {
        $ticket = $this->store->get_ticket($ticket_id);
        if (! $ticket) {
            return $this->not_found();
        }
        if (! Feuer_Kontaktform_Support_Ticket_Service::is_active_status((string) $ticket['status'])) {
            return new WP_Error('feuer_ticket_on_hold', 'Anfragen in Spam, Archiv oder Papierkorb können nicht beantwortet werden.', ['status' => 409]);
        }
        $message = sanitize_textarea_field($text);
        if ($message === '') {
            return new WP_Error('feuer_empty_message', 'Der Antworttext fehlt.', ['status' => 400]);
        }
        if (! $this->mailer) {
            return new WP_Error('feuer_mailer_unavailable', 'Der E-Mail-Versand ist nicht verfügbar.', ['status' => 500]);
        }

        $settings = $this->store->get_settings();
        $actor = wp_get_current_user();
        $actor_name = trim((string) ($actor->display_name ?? '')) ?: (string) ($actor->user_login ?? '');
        $result = $this->mailer->send_admin_reply($ticket, $settings, $message);

        if (empty($result['success'])) {
            $this->store->log('ticket_reply_failed', 'ticket', $ticket_id, [
                'ticket_code' => (string) $ticket['ticket_code'],
                'actor_name' => $actor_name,
                'message' => (string) ($result['message'] ?? ''),
            ]);
            return new WP_Error('feuer_reply_failed', (string) ($result['message'] ?? 'Die Antwort konnte nicht gesendet werden.'), ['status' => 502]);
        }

        $this->store->add_message($ticket_id, 'outbound', (string) ($settings['from_email'] ?? ''), (string) $ticket['sender_email'], $message, [
            'source' => 'admin_reply',
            'actor_id' => get_current_user_id(),
            'actor_name' => $actor_name,
            'actor_email' => (string) ($actor->user_email ?? ''),
        ]);
        $this->store->log('ticket_replied', 'ticket', $ticket_id, ['ticket_code' => (string) $ticket['ticket_code'], 'actor_name' => $actor_name]);

        return null;
    }

    /** @return WP_REST_Response|WP_Error */
    public function set_priority(WP_REST_Request $request)
    {
        $ticket_id = (int) $request['id'];
        if (! $this->store->get_ticket($ticket_id)) {
            return $this->not_found();
        }
        if (! $this->tickets->set_priority($ticket_id, (string) $request['priority'], get_current_user_id())) {
            return new WP_Error('feuer_priority_failed', 'Die Priorität konnte nicht gespeichert werden.', ['status' => 400]);
        }

        return $this->get_ticket($request);
    }

    /** @return WP_REST_Response|WP_Error */
    public function set_tags(WP_REST_Request $request)
    {
        $tags = is_array($request['tags']) ? $request['tags'] : [];
        if ($this->tickets->set_tags((int) $request['id'], $tags, get_current_user_id()) === null) {
            return $this->not_found();
        }

        return $this->get_ticket($request);
    }

    /** Streams an e-mail attachment; ends the request on success. */
    public function download_attachment(WP_REST_Request $request)
    {
        $attachment = $this->store->get_attachment((int) $request['id']);
        if (! $attachment) {
            return new WP_Error('feuer_attachment_missing', 'Die Datei wurde nicht gefunden.', ['status' => 404]);
        }
        $this->store->log('attachment_downloaded', 'ticket', (int) $attachment['ticket_id'], ['attachment_id' => (int) $attachment['id'], 'actor_id' => get_current_user_id()]);

        return Feuer_Kontaktform_Support_Attachments::stream($attachment);
    }

    public function bulk(WP_REST_Request $request): WP_REST_Response
    {
        $ids = is_array($request['ids']) ? $request['ids'] : [];
        return new WP_REST_Response($this->tickets->apply_bulk($ids, (string) $request['action'], get_current_user_id()));
    }

    /** Fields shown in ticket lists. */
    public function ticket_summary(array $ticket): array
    {
        $status = (string) ($ticket['status'] ?? 'open');
        $priority = Feuer_Kontaktform_Support_Desk_Settings::normalize_priority((string) ($ticket['priority'] ?? 'normal'));

        return [
            'id' => (int) $ticket['id'],
            'code' => (string) ($ticket['ticket_code'] ?? ''),
            'origin' => (string) ($ticket['origin'] ?? 'web_form'),
            'subject' => (string) ($ticket['subject'] ?? '') !== '' ? (string) $ticket['subject'] : (string) ($ticket['topic_title'] ?? ''),
            'excerpt' => self::excerpt($ticket),
            'share_url' => Feuer_Kontaktform_Support_Share_Page::team_url((int) ($ticket['id'] ?? 0)) . '#teilen',
            'status' => $status,
            'status_label' => self::STATUS_LABELS[$status] ?? $status,
            'department' => ['id' => (int) ($ticket['department_id'] ?? 0), 'name' => (string) ($ticket['department_name'] ?? '')],
            'topic' => ['id' => (int) ($ticket['topic_id'] ?? 0), 'title' => (string) ($ticket['topic_title'] ?? '')],
            'sender' => ['name' => (string) ($ticket['sender_name'] ?? ''), 'email' => (string) ($ticket['sender_email'] ?? '')],
            'blocked' => Feuer_Kontaktform_Support_Blocklist::is_blocked((string) ($ticket['sender_email'] ?? '')),
            'assigned_user' => (int) ($ticket['assigned_user_id'] ?? 0) > 0
                ? ['id' => (int) $ticket['assigned_user_id'], 'name' => (string) ($ticket['assigned_user_name'] ?? '')]
                : null,
            'delivery_status' => (string) ($ticket['delivery_status'] ?? 'pending'),
            'priority' => $priority,
            'priority_label' => Feuer_Kontaktform_Support_Desk_Settings::PRIORITY_LABELS[$priority],
            'due_at' => $this->iso_date((string) ($ticket['due_at'] ?? '')),
            'overdue' => $this->is_overdue($ticket),
            'first_response_at' => $this->iso_date((string) ($ticket['first_response_at'] ?? '')),
            'last_customer_activity_at' => $this->iso_date((string) ($ticket['last_customer_activity_at'] ?? '')),
            'last_agent_activity_at' => $this->iso_date((string) ($ticket['last_agent_activity_at'] ?? '')),
            'awaiting_reply' => self::awaiting_reply($ticket),
            'created_at' => $this->iso_date((string) ($ticket['created_at'] ?? '')),
            'updated_at' => $this->iso_date((string) ($ticket['updated_at'] ?? '')),
        ];
    }

    /** Vorschau für die Liste: Anfang der letzten Nachricht des Absenders, ohne Umbrüche. */
    public static function excerpt(array $ticket, int $length = 180): string
    {
        $text = trim((string) ($ticket['last_inbound_body'] ?? '')) !== '' ? (string) $ticket['last_inbound_body'] : (string) ($ticket['message'] ?? '');
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        if (preg_match('/^.{' . $length . '}(?=.)/us', $text, $match)) {
            return rtrim($match[0]) . '…';
        }

        return $text;
    }

    /**
     * True when the team owes an answer: the request is new, or the customer
     * wrote again after the last answer of the team (e.g. a reply by e-mail).
     */
    public static function awaiting_reply(array $ticket): bool
    {
        if (! in_array((string) ($ticket['status'] ?? ''), ['open', 'in_progress', 'quarantined'], true)) {
            return false;
        }
        if (empty($ticket['first_response_at'])) {
            return true;
        }
        $customer = (string) ($ticket['last_customer_activity_at'] ?? '');
        $agent = (string) ($ticket['last_agent_activity_at'] ?? '');
        return $customer !== '' && ($agent === '' || strcmp($customer, $agent) > 0);
    }

    /** Full ticket with conversation and internal notes. */
    public function ticket_detail(array $ticket): array
    {
        $ticket_id = (int) $ticket['id'];
        $messages = array_map(function (array $m): array {
            $raw = json_decode((string) ($m['raw_json'] ?? ''), true);
            $raw = is_array($raw) ? $raw : [];
            return [
                'id' => (int) $m['id'],
                'direction' => (string) ($m['direction'] ?? ''),
                'source' => (string) ($m['source'] ?? ''),
                'from' => (string) ($m['from_email'] ?? ''),
                'to' => (string) ($m['to_email'] ?? ''),
                'author_name' => (string) ($raw['actor_name'] ?? ($raw['sender_name'] ?? '')),
                'body' => (string) ($m['body'] ?? ''),
                'created_at' => $this->iso_date((string) ($m['created_at'] ?? '')),
            ];
        }, $this->store->get_ticket_messages($ticket_id));

        $notes = array_map(fn (array $n): array => [
            'id' => (int) $n['id'],
            'author' => ['id' => (int) ($n['actor_id'] ?? 0), 'name' => (string) ($n['actor_name'] ?? '')],
            'body' => (string) ($n['body'] ?? ''),
            'created_at' => $this->iso_date((string) ($n['created_at'] ?? '')),
        ], $this->store->get_ticket_notes($ticket_id));

        return $this->ticket_summary($ticket) + [
            'message' => (string) ($ticket['message'] ?? ''),
            'fields' => is_array($ticket['fields'] ?? null) ? $ticket['fields'] : [],
            'sender_phone' => (string) ($ticket['sender_phone'] ?? ''),
            'privacy' => [
                'accepted' => ! empty($ticket['privacy_accepted']),
                'version' => (string) ($ticket['privacy_version'] ?? ''),
            ],
            'allowed_actions' => array_values(array_filter(
                array_keys(Feuer_Kontaktform_Support_Ticket_Service::ACTIONS),
                fn (string $action): bool => $this->tickets->can_apply($ticket, $action)
            )),
            'messages' => $messages,
            'notes' => $notes,
            'tags' => $this->store->get_tags($ticket_id),
            'held_status' => (string) ($ticket['held_status'] ?? ''),
            'resolved_at' => $this->iso_date((string) ($ticket['resolved_at'] ?? '')),
            'status_url' => class_exists('Feuer_Kontaktform_Support_Status_Page') ? Feuer_Kontaktform_Support_Status_Page::url($ticket) : '',
            'events' => array_map(fn (array $e): array => [
                'id' => (int) $e['id'],
                'type' => (string) $e['type'],
                'actor' => (int) ($e['actor_id'] ?? 0) > 0 ? ['id' => (int) $e['actor_id'], 'name' => (string) ($e['actor_name'] ?? '')] : null,
                'data' => is_array($e['data'] ?? null) ? $e['data'] : [],
                'created_at' => $this->iso_date((string) ($e['created_at'] ?? '')),
            ], $this->store->get_events($ticket_id)),
            'attachments' => array_map(fn (array $a): array => [
                'id' => (int) $a['id'],
                'message_id' => (int) ($a['message_id'] ?? 0),
                'name' => (string) $a['file_name'],
                'mime_type' => (string) ($a['mime_type'] ?? ''),
                'size' => (int) ($a['size_bytes'] ?? 0),
                'url' => add_query_arg('_wpnonce', wp_create_nonce('wp_rest'), rest_url(self::REST_NAMESPACE . '/attachments/' . (int) $a['id'])),
            ], $this->store->get_attachments($ticket_id)),
        ];
    }

    private function is_overdue(array $ticket): bool
    {
        if (! in_array((string) ($ticket['status'] ?? ''), ['open', 'in_progress', 'quarantined'], true)
            || ! empty($ticket['first_response_at']) || empty($ticket['due_at'])) {
            return false;
        }

        return (string) $ticket['due_at'] < current_time('mysql');
    }

    private function not_found(): WP_Error
    {
        return new WP_Error('feuer_ticket_not_found', 'Die Anfrage wurde nicht gefunden.', ['status' => 404]);
    }

    private function iso_date(string $mysql_date): ?string
    {
        if ($mysql_date === '' || str_starts_with($mysql_date, '0000-00-00')) {
            return null;
        }

        $date = date_create_immutable($mysql_date, wp_timezone());
        return $date ? $date->format(DATE_ATOM) : null;
    }
}
