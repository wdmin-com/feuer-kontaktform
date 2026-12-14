<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class RoutingTest extends TestCase
{
    private Feuer_Test_In_Memory_Store $store;
    /** @var array<int,array> */
    private array $sent = [];

    protected function setUp(): void
    {
        feuer_test_reset();
        $this->sent = [];
        $this->store = new Feuer_Test_In_Memory_Store();
        $this->store->departments = [
            ['id' => 1, 'name' => 'Jugendfeuerwehr', 'slug' => 'jugendfeuerwehr', 'email' => 'jugend@example.org', 'is_active' => 1],
            ['id' => 3, 'name' => 'Vertrieb', 'slug' => 'vertrieb', 'email' => 'vertrieb@example.org', 'is_active' => 1],
            ['id' => 4, 'name' => 'Alt', 'slug' => 'alt', 'email' => 'alt@example.org', 'is_active' => 0],
        ];
        $this->store->topics = [
            ['id' => 2, 'department_id' => 1, 'title' => 'Mitmachen', 'is_active' => 1],
            ['id' => 5, 'department_id' => 3, 'title' => 'Altes Thema', 'is_active' => 0],
            ['id' => 6, 'department_id' => 3, 'title' => 'Angebote', 'is_active' => 1],
        ];
    }

    private function router(bool $notify_ok = true): Feuer_Kontaktform_Support_Routing
    {
        return new Feuer_Kontaktform_Support_Routing($this->store, function (array $ticket, array $department) use ($notify_ok): array {
            $this->sent[] = [$ticket, $department];
            return $notify_ok
                ? ['success' => true, 'recipient' => $department['email']]
                : ['success' => false, 'message' => 'SMTP nicht erreichbar'];
        });
    }

    public function test_plus_address_selects_department_by_slug(): void
    {
        $mailboxes = ['support@example.org'];
        $department = Feuer_Kontaktform_Support_Routing::department_for_recipients(
            ['info@other.org', 'Support+Vertrieb@Example.org'],
            $mailboxes,
            $this->store->get_departments(true)
        );

        self::assertNotNull($department);
        self::assertSame(3, $department['id']);
    }

    public function test_mail_without_known_tag_goes_to_general_queue(): void
    {
        $departments = $this->store->get_departments(true);
        $mailboxes = ['support@example.org'];

        self::assertNull(Feuer_Kontaktform_Support_Routing::department_for_recipients(['support@example.org'], $mailboxes, $departments), 'Ohne Plus-Adresse');
        self::assertNull(Feuer_Kontaktform_Support_Routing::department_for_recipients(['support+unbekannt@example.org'], $mailboxes, $departments), 'Unbekannter Kurzname');
        self::assertNull(Feuer_Kontaktform_Support_Routing::department_for_recipients(['support+alt@example.org'], $mailboxes, $departments), 'Deaktivierte Abteilung');
        self::assertNull(Feuer_Kontaktform_Support_Routing::department_for_recipients(['fremd+vertrieb@example.org'], $mailboxes, $departments), 'Fremdes Postfach');
        self::assertNull(Feuer_Kontaktform_Support_Routing::department_for_recipients(['support+vertrieb@andere.org'], $mailboxes, $departments), 'Fremde Domain');
    }

    public function test_ticket_reply_address_is_not_a_department_tag(): void
    {
        self::assertSame('', Feuer_Kontaktform_Support_Routing::plus_tag('support+fkt-12345678-0123456789abcdef@example.org', ['support@example.org']));
        self::assertSame('vertrieb', Feuer_Kontaktform_Support_Routing::plus_tag('support+vertrieb@example.org', ['support@example.org']));
    }

    public function test_plus_addresses_count_as_addressed_to_the_mailbox(): void
    {
        self::assertTrue(Feuer_Kontaktform_Support_Routing::addressed_to(['support+vertrieb@example.org'], 'support@example.org'));
        self::assertTrue(Feuer_Kontaktform_Support_Routing::addressed_to(['SUPPORT@example.org'], 'support@example.org'));
        self::assertFalse(Feuer_Kontaktform_Support_Routing::addressed_to(['supporter@example.org'], 'support@example.org'));
        self::assertFalse(Feuer_Kontaktform_Support_Routing::addressed_to([], 'support@example.org'));
    }

    public function test_first_active_topic_of_department(): void
    {
        self::assertSame(6, Feuer_Kontaktform_Support_Routing::topic_for_department(3, $this->store->topics));
        self::assertSame(0, Feuer_Kontaktform_Support_Routing::topic_for_department(9, $this->store->topics));
    }

    public function test_department_and_team_may_answer_by_mail(): void
    {
        self::assertTrue(Feuer_Kontaktform_Support_Routing::is_department_sender('Vertrieb@example.org', 'vertrieb@example.org', []));
        self::assertTrue(Feuer_Kontaktform_Support_Routing::is_department_sender('max@example.org', 'vertrieb@example.org', ['MAX@example.org']));
        self::assertFalse(Feuer_Kontaktform_Support_Routing::is_department_sender('fremd@example.org', 'vertrieb@example.org', ['max@example.org']));
        self::assertFalse(Feuer_Kontaktform_Support_Routing::is_department_sender('', '', []));
    }

    public function test_move_from_general_queue_opens_ticket_and_notifies_department(): void
    {
        $this->store->add_ticket(['id' => 10, 'origin' => 'direct_email', 'department_id' => 0, 'department_name' => 'Allgemein', 'topic_id' => 0, 'status' => 'quarantined']);

        $result = $this->router()->move(10, 3, 7);

        self::assertTrue($result['success']);
        self::assertTrue($result['notified']);
        self::assertSame(3, $this->store->tickets[10]['department_id']);
        self::assertSame(6, $this->store->tickets[10]['topic_id']);
        self::assertSame('open', $this->store->tickets[10]['status']);
        self::assertCount(1, $this->sent);
        self::assertSame('vertrieb@example.org', $this->sent[0][1]['email']);
        self::assertSame(['from' => 'Allgemein', 'to' => 'Vertrieb', 'from_id' => 0, 'to_id' => 3], $this->store->events[10][0]['data']);
        self::assertSame('department_notified', $this->store->events[10][1]['type']);
    }

    public function test_move_keeps_ticket_saved_when_notification_fails(): void
    {
        $this->store->add_ticket(['id' => 11, 'department_id' => 1, 'status' => 'in_progress']);

        $result = $this->router(false)->move(11, 3, 7);

        self::assertTrue($result['success']);
        self::assertFalse($result['notified']);
        self::assertStringContainsString('SMTP nicht erreichbar', $result['message']);
        self::assertSame(3, $this->store->tickets[11]['department_id']);
        self::assertSame('in_progress', $this->store->tickets[11]['status'], 'Status bleibt außer bei Quarantäne');
        self::assertSame('ticket_department_notification_failed', end($this->store->logs)[0]);
    }

    public function test_move_rejects_unknown_inactive_and_held(): void
    {
        $this->store->add_ticket(['id' => 12, 'department_id' => 1]);
        $this->store->add_ticket(['id' => 13, 'department_id' => 1, 'status' => 'spam']);
        $router = $this->router();

        self::assertSame('invalid_department', $router->move(12, 4, 7)['code']);
        self::assertSame('invalid_department', $router->move(12, 99, 7)['code']);
        self::assertSame('not_allowed', $router->move(13, 3, 7)['code']);
        self::assertSame('not_found', $router->move(404, 3, 7)['code']);
        self::assertSame('unchanged', $router->move(12, 1, 7)['code']);
        self::assertSame([], $this->sent);
        self::assertSame(1, $this->store->tickets[12]['department_id']);
    }

    public function test_move_back_to_general_sends_nothing(): void
    {
        $this->store->add_ticket(['id' => 14, 'department_id' => 3, 'department_name' => 'Vertrieb']);

        $result = $this->router()->move(14, 0, 7);

        self::assertTrue($result['success']);
        self::assertSame(0, $this->store->tickets[14]['department_id']);
        self::assertSame(0, $this->store->tickets[14]['topic_id']);
        self::assertSame([], $this->sent);
    }

    public function test_admin_notice_and_recipients(): void
    {
        $notice = Feuer_Kontaktform_Support_Routing::unrouted_notice(
            ['ticket_code' => '12345678', 'subject' => 'Frage', 'sender_email' => 'geheim@example.org', 'message' => 'Privater Text'],
            'Feuerwehr',
            'https://example.org/desk'
        );
        self::assertStringContainsString('#12345678', $notice['subject']);
        self::assertStringContainsString('https://example.org/desk', $notice['body']);
        self::assertStringNotContainsString('geheim@example.org', $notice['body']);
        self::assertStringNotContainsString('Privater Text', $notice['body']);

        $lookup = static fn (int $id): string => [5 => 'chef@example.org', 6 => ''][$id] ?? '';
        self::assertSame(['chef@example.org'], Feuer_Kontaktform_Support_Routing::admin_recipients(['ticket_notification_user_ids' => [5, 6]], $lookup, 'admin@example.org'));
        self::assertSame(['admin@example.org'], Feuer_Kontaktform_Support_Routing::admin_recipients([], $lookup, 'admin@example.org'));
    }

    public function test_rest_route_is_admin_only_and_returns_ticket(): void
    {
        $this->store->add_ticket(['id' => 15, 'origin' => 'direct_email', 'department_id' => 0, 'status' => 'quarantined']);
        $access = new Feuer_Kontaktform_Support_Access($this->store);
        $rest = new Feuer_Kontaktform_Support_Rest($this->store, $access, new Feuer_Kontaktform_Support_Ticket_Service($this->store));
        $route = new Feuer_Kontaktform_Support_Rest_Routing($rest, $access, $this->router());
        $route->register_routes();
        $registered = $GLOBALS['feuer_test']['routes']['feuer-kontaktform/v1/tickets/(?P<id>\d+)/department'];

        self::assertFalse(($registered['permission_callback'])(), 'Ohne Admin-Recht');
        $GLOBALS['feuer_test']['caps'] = ['manage_options'];
        self::assertTrue(($registered['permission_callback'])());

        $response = $route->move(new WP_REST_Request(['id' => 15, 'department_id' => 3]));
        self::assertInstanceOf(WP_REST_Response::class, $response);
        self::assertTrue($response->get_data()['routing']['notified']);

        $error = $route->move(new WP_REST_Request(['id' => 15, 'department_id' => 99]));
        self::assertInstanceOf(WP_Error::class, $error);
        self::assertSame(400, $error->get_error_data()['status']);
    }
}
