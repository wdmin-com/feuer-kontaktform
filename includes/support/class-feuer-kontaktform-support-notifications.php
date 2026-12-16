<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Personal notifications for team members, like in a normal user account:
 * every member chooses per event on which channels they want to hear about it.
 *
 * Channels: e-mail, Telegram (existing bot), Web-Push in the browser and,
 * optionally, Signal via a self-hosted signal-cli server.
 * Notices contain the request number, subject and department, never the
 * message text or the sender's contact data.
 */
final class Feuer_Kontaktform_Support_Notifications
{
    public const OPTION_CHANNELS = 'feuer_kontaktform_notify_channels';
    public const USER_META = 'feuer_kontaktform_notify';
    public const PUSH_META = 'feuer_kontaktform_push_subscriptions';

    public const EVENTS = [
        'new_ticket' => 'Neue Anfrage',
        'customer_reply' => 'Antwort des Absenders',
        'assigned' => 'Mir zugewiesen',
        'overdue' => 'Antwortfrist überschritten',
    ];

    public const CHANNELS = [
        'email' => 'E-Mail',
        'telegram' => 'Telegram',
        'webpush' => 'Browser (Web-Push)',
        'signal' => 'Signal',
    ];

    private const MAX_PUSH_SUBSCRIPTIONS = 10;

    public function __construct(
        private Feuer_Kontaktform_Support_DB $db,
        private Feuer_Kontaktform_Support_Access $access,
        private ?Feuer_Kontaktform_Support_Telegram $telegram = null,
        /** @var (callable(string,string,string):bool)|null Sends a plain e-mail with the plugin's sender settings. */
        private $send_mail = null,
        private ?Feuer_Kontaktform_Support_Share_Page $share_page = null
    ) {
    }

    public function register(): void
    {
        add_action('feuer_kontaktform_ticket_created', fn (int $id) => $this->dispatch('new_ticket', $id, 0), 20);
        add_action('feuer_kontaktform_message_added', [$this, 'on_message_added'], 20, 2);
        add_action('feuer_kontaktform_ticket_assigned', fn (int $id, int $user_id, int $actor_id) => $this->dispatch('assigned', $id, $actor_id), 10, 3);
        add_action('feuer_kontaktform_ticket_overdue', fn (int $id) => $this->dispatch('overdue', $id, 0));
    }

    public function on_message_added(int $ticket_id, string $direction): void
    {
        if ($direction === 'inbound' && Feuer_Kontaktform_Support_Automation::is_follow_up($this->db->get_ticket_messages($ticket_id))) {
            $this->dispatch('customer_reply', $ticket_id, 0);
        }
    }

    /* ------------------------------------------------------------------ */
    /* Site-wide channel configuration                                    */
    /* ------------------------------------------------------------------ */

    public static function channel_defaults(): array
    {
        return [
            'webpush' => ['enabled' => false, 'public_key' => '', 'private_pem' => ''],
            'signal' => ['enabled' => false, 'api_url' => '', 'sender' => '', 'accepted_risk' => false],
        ];
    }

    public static function get_channels(): array
    {
        $stored = get_option(self::OPTION_CHANNELS, []);
        $stored = is_array($stored) ? $stored : [];
        $out = self::channel_defaults();
        foreach ($out as $channel => $defaults) {
            $out[$channel] = array_intersect_key(array_merge($defaults, is_array($stored[$channel] ?? null) ? $stored[$channel] : []), $defaults);
        }
        return $out;
    }

    /** Saves the admin settings. Turning Web-Push on creates the VAPID keys once. */
    public static function save_channels(array $input): array
    {
        $current = self::get_channels();
        $push = is_array($input['webpush'] ?? null) ? $input['webpush'] : [];
        $current['webpush']['enabled'] = ! empty($push['enabled']);
        if ($current['webpush']['enabled'] && ($current['webpush']['public_key'] === '' || $current['webpush']['private_pem'] === '')) {
            $current['webpush'] = ['enabled' => true] + Feuer_Kontaktform_Support_Web_Push::generate_vapid_keys();
        }

        $signal = is_array($input['signal'] ?? null) ? $input['signal'] : [];
        $current['signal'] = [
            'enabled' => ! empty($signal['enabled']) && ! empty($signal['accepted_risk']),
            'api_url' => Feuer_Kontaktform_Support_Signal::is_valid_api_url((string) ($signal['api_url'] ?? '')) ? esc_url_raw((string) $signal['api_url']) : '',
            'sender' => Feuer_Kontaktform_Support_Signal::normalize_phone((string) ($signal['sender'] ?? '')),
            'accepted_risk' => ! empty($signal['accepted_risk']),
        ];

        update_option(self::OPTION_CHANNELS, $current, false);
        return $current;
    }

    /** Channel settings without secrets, for the browser. */
    public static function public_channels(): array
    {
        $channels = self::get_channels();
        return [
            'webpush' => [
                'enabled' => $channels['webpush']['enabled'] && $channels['webpush']['public_key'] !== '',
                'public_key' => $channels['webpush']['public_key'],
                'supported' => Feuer_Kontaktform_Support_Web_Push::is_supported(),
            ],
            'signal' => [
                'enabled' => Feuer_Kontaktform_Support_Signal::is_ready($channels['signal']),
                'api_url' => $channels['signal']['api_url'],
                'sender' => $channels['signal']['sender'],
                'accepted_risk' => $channels['signal']['accepted_risk'],
                'configured_enabled' => $channels['signal']['enabled'],
                'risk_text' => Feuer_Kontaktform_Support_Signal::RISK_TEXT,
            ],
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Personal preferences                                               */
    /* ------------------------------------------------------------------ */

    public static function default_prefs(): array
    {
        $personal = ['customer_reply', 'assigned', 'overdue'];
        return [
            'channels' => ['email' => $personal, 'telegram' => $personal, 'webpush' => $personal, 'signal' => []],
            'signal_phone' => '',
        ];
    }

    public static function sanitize_prefs(array $input): array
    {
        $out = self::default_prefs();
        $channels = is_array($input['channels'] ?? null) ? $input['channels'] : [];
        foreach (array_keys(self::CHANNELS) as $channel) {
            if (! array_key_exists($channel, $channels)) {
                continue;
            }
            $events = is_array($channels[$channel]) ? array_map('strval', $channels[$channel]) : [];
            $out['channels'][$channel] = array_values(array_intersect(array_keys(self::EVENTS), $events));
        }
        $out['signal_phone'] = Feuer_Kontaktform_Support_Signal::normalize_phone((string) ($input['signal_phone'] ?? ''));
        return $out;
    }

    public static function get_prefs(int $user_id): array
    {
        $stored = get_user_meta($user_id, self::USER_META, true);
        return self::sanitize_prefs(is_array($stored) ? $stored : []);
    }

    public static function save_prefs(int $user_id, array $input): array
    {
        $clean = self::sanitize_prefs($input);
        update_user_meta($user_id, self::USER_META, $clean);
        return $clean;
    }

    public static function wants(array $prefs, string $channel, string $event): bool
    {
        return in_array($event, (array) ($prefs['channels'][$channel] ?? []), true);
    }

    /* ------------------------------------------------------------------ */
    /* Browser subscriptions                                              */
    /* ------------------------------------------------------------------ */

    /** @return array<int,array{endpoint:string,p256dh:string,auth:string,label:string,created_at:string}> */
    public static function get_push_subscriptions(int $user_id): array
    {
        $stored = get_user_meta($user_id, self::PUSH_META, true);
        return is_array($stored) ? array_values(array_filter($stored, 'is_array')) : [];
    }

    public static function add_push_subscription(int $user_id, array $subscription, string $label): bool
    {
        $endpoint = (string) ($subscription['endpoint'] ?? '');
        $keys = is_array($subscription['keys'] ?? null) ? $subscription['keys'] : [];
        $p256dh = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($keys['p256dh'] ?? '')) ?? '';
        $auth = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($keys['auth'] ?? '')) ?? '';
        if (! Feuer_Kontaktform_Support_Web_Push::is_valid_endpoint($endpoint)
            || strlen(Feuer_Kontaktform_Support_Web_Push::b64url_decode($p256dh)) !== 65
            || strlen(Feuer_Kontaktform_Support_Web_Push::b64url_decode($auth)) < 16) {
            return false;
        }
        $list = array_values(array_filter(self::get_push_subscriptions($user_id), static fn (array $s): bool => ($s['endpoint'] ?? '') !== $endpoint));
        $list[] = ['endpoint' => $endpoint, 'p256dh' => $p256dh, 'auth' => $auth, 'label' => substr(sanitize_text_field($label), 0, 80), 'created_at' => current_time('mysql')];
        update_user_meta($user_id, self::PUSH_META, array_slice($list, -self::MAX_PUSH_SUBSCRIPTIONS));
        return true;
    }

    public static function remove_push_subscription(int $user_id, string $endpoint): void
    {
        $list = array_values(array_filter(self::get_push_subscriptions($user_id), static fn (array $s): bool => ($s['endpoint'] ?? '') !== $endpoint));
        update_user_meta($user_id, self::PUSH_META, $list);
    }

    /* ------------------------------------------------------------------ */
    /* Who hears about what                                               */
    /* ------------------------------------------------------------------ */

    /**
     * User IDs to notify. The person who caused the event is never notified.
     *
     * @param int[] $team     Everyone who may see tickets (for "new ticket").
     * @param int[] $fallback Notification list from the settings, used for unassigned tickets.
     * @return int[]
     */
    public static function recipients(string $event, array $ticket, int $actor_id, array $team, array $fallback): array
    {
        $assignee = (int) ($ticket['assigned_user_id'] ?? 0);
        $ids = match ($event) {
            'new_ticket' => $team,
            'assigned' => $assignee > 0 ? [$assignee] : [],
            'customer_reply', 'overdue' => $assignee > 0 ? [$assignee] : $fallback,
            default => [],
        };
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0 && $id !== $actor_id)));
        sort($ids);
        return $ids;
    }

    /** @return array{title:string,body:string} */
    public static function build_message(string $event, array $ticket): array
    {
        $code = '#' . (string) ($ticket['ticket_code'] ?? '');
        $subject = trim((string) ($ticket['subject'] ?? '')) !== '' ? (string) $ticket['subject'] : (string) ($ticket['topic_title'] ?? 'Anfrage');
        $department = trim((string) ($ticket['department_name'] ?? ''));
        $title = match ($event) {
            'new_ticket' => 'Neue Anfrage ' . $code,
            'customer_reply' => 'Neue Antwort zu ' . $code,
            'assigned' => 'Ihnen zugewiesen: ' . $code,
            'overdue' => 'Frist überschritten: ' . $code,
            default => 'Anfrage ' . $code,
        };
        return ['title' => $title, 'body' => $subject . ($department !== '' ? ' · ' . $department : '')];
    }

    public static function desk_url(int $ticket_id): string
    {
        return admin_url('admin.php?page=' . Feuer_Kontaktform_Support_Desk_Page::DESK_SLUG . '&ticket=' . $ticket_id);
    }

    public function dispatch(string $event, int $ticket_id, int $actor_id): void
    {
        try {
            $ticket = $this->db->get_ticket($ticket_id);
            if (! $ticket || in_array((string) ($ticket['status'] ?? ''), ['spam', 'trash', 'quarantined'], true)) {
                return;
            }
            $settings = $this->db->get_settings();
            $fallback = array_map('intval', (array) ($settings['ticket_notification_user_ids'] ?? []));
            $team = $event === 'new_ticket' ? $this->team_ids() : [];
            $message = self::build_message($event, $ticket);
            $url = self::desk_url($ticket_id);
            $preview_url = null;

            foreach (self::recipients($event, $ticket, $actor_id, $team, $fallback) as $user_id) {
                $skip = [];
                // These people already get the classic new-ticket e-mail / Telegram route message.
                if ($event === 'new_ticket' && ! empty($settings['ticket_notification_enabled']) && in_array($user_id, $fallback, true)) {
                    $skip[] = 'email';
                }
                // Ein Vorschau-Link je Ereignis, und nur, wenn ihn jemand per E-Mail bekommt.
                if ($preview_url === null && $this->share_page && ! in_array('email', $skip, true) && self::wants(self::get_prefs($user_id), 'email', $event)) {
                    $preview_url = $this->share_page->create_url($ticket_id);
                }
                $this->notify_user($user_id, $event, $message, $url, $skip, false, (string) $preview_url);
            }
        } catch (Throwable $exception) {
            $this->db->log('notification_failed', 'ticket', $ticket_id, ['event' => $event, 'message' => $exception->getMessage()]);
        }
    }

    /** @return int[] */
    private function team_ids(): array
    {
        $users = get_users(['fields' => ['ID'], 'role__in' => $this->access->team_roles()]);
        return array_map(static fn ($u): int => (int) $u->ID, is_array($users) ? $users : []);
    }

    /**
     * Sends one notice to one person on every channel they chose for the event.
     *
     * @param string[] $skip Channels to leave out.
     * @return array<string,bool> Channel => sent.
     */
    public function notify_user(int $user_id, string $event, array $message, string $url, array $skip = [], bool $force = false, string $preview_url = ''): array
    {
        $prefs = self::get_prefs($user_id);
        $channels = self::get_channels();
        $results = [];

        foreach (array_keys(self::CHANNELS) as $channel) {
            if (in_array($channel, $skip, true) || (! $force && ! self::wants($prefs, $channel, $event))) {
                continue;
            }
            $results[$channel] = match ($channel) {
                'email' => $this->send_email($user_id, $message, $url, $preview_url),
                'telegram' => $this->telegram ? $this->telegram->send_text_to_wp_user($user_id, $message['title'] . "\n" . $message['body'] . "\n" . $url) : false,
                'webpush' => $this->send_push($user_id, $message, $url, $channels['webpush']),
                'signal' => Feuer_Kontaktform_Support_Signal::is_ready($channels['signal']) && $prefs['signal_phone'] !== ''
                    ? Feuer_Kontaktform_Support_Signal::send($channels['signal'], $prefs['signal_phone'], $message['title'] . "\n" . $message['body'] . "\n" . $url)['success']
                    : false,
                default => false,
            };
        }

        return $results;
    }

    /** Text der E-Mail; der Vorschau-Link steht zuerst, weil er ohne Anmeldung funktioniert. */
    public static function email_body(array $message, string $url, string $preview_url = ''): string
    {
        return $message['title'] . "\n" . $message['body'] . "\n\n"
            . Feuer_Kontaktform_Support_Share_Page::mail_hint($preview_url)
            . 'Im Ticket-Desk öffnen: ' . $url
            . "\n\n—\nSie erhalten diese Nachricht, weil Sie sie im Ticket-Desk unter „Meine Benachrichtigungen“ eingeschaltet haben.";
    }

    private function send_email(int $user_id, array $message, string $url, string $preview_url = ''): bool
    {
        $user = get_user_by('id', $user_id);
        if (! $user || ! is_email($user->user_email)) {
            return false;
        }
        $site = (string) get_bloginfo('name');
        $body = self::email_body($message, $url, $preview_url);
        $subject = '[' . $site . '] ' . $message['title'];
        if (is_callable($this->send_mail)) {
            return (bool) ($this->send_mail)($user->user_email, $subject, $body);
        }
        return (bool) wp_mail($user->user_email, $subject, $body);
    }

    private function send_push(int $user_id, array $message, string $url, array $config): bool
    {
        if (empty($config['enabled']) || $config['private_pem'] === '' || ! Feuer_Kontaktform_Support_Web_Push::is_supported()) {
            return false;
        }
        $payload = ['title' => $message['title'], 'body' => $message['body'], 'url' => $url, 'tag' => 'fk-' . md5($url)];
        $subject = 'mailto:' . (string) get_option('admin_email');
        $sent = false;
        foreach (self::get_push_subscriptions($user_id) as $subscription) {
            try {
                $status = Feuer_Kontaktform_Support_Web_Push::send($subscription, $payload, $config, $subject);
            } catch (Throwable $exception) {
                $status = 0;
            }
            if ($status === 404 || $status === 410) {
                self::remove_push_subscription($user_id, (string) $subscription['endpoint']);
            } elseif ($status >= 200 && $status < 300) {
                $sent = true;
            } else {
                $this->db->log('webpush_failed', 'user', $user_id, ['status' => $status]);
            }
        }
        return $sent;
    }

    /** Test notice to the current user on every channel that is set up for them. */
    public function send_test(int $user_id): array
    {
        $message = ['title' => 'Test-Benachrichtigung', 'body' => 'So sehen Benachrichtigungen des Ticket-Desks aus.'];
        return $this->notify_user($user_id, 'test', $message, admin_url('admin.php?page=' . Feuer_Kontaktform_Support_Desk_Page::DESK_SLUG), [], true);
    }
}
