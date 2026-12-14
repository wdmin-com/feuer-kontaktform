<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class RestControllerTest extends TestCase
{
    private Feuer_Test_In_Memory_Store $store;
    private Feuer_Kontaktform_Support_Rest $rest;

    protected function setUp(): void
    {
        feuer_test_reset();
        $this->store = new Feuer_Test_In_Memory_Store();
        $this->store->settings['role_access'] = ['editor' => ['tickets_view' => 1, 'tickets_reply' => 1]];
        $this->rest = new Feuer_Kontaktform_Support_Rest(
            $this->store,
            new Feuer_Kontaktform_Support_Access($this->store),
            new Feuer_Kontaktform_Support_Ticket_Service($this->store)
        );
    }

    public function test_routes_are_registered_with_permission_checks(): void
    {
        $this->rest->register_routes();
        $routes = $GLOBALS['feuer_test']['routes'];

        foreach (['/meta', '/tickets', '/tickets/(?P<id>\d+)', '/tickets/(?P<id>\d+)/workflow', '/tickets/(?P<id>\d+)/assign', '/tickets/(?P<id>\d+)/notes', '/tickets/(?P<id>\d+)/reply', '/tickets/(?P<id>\d+)/priority', '/tickets/(?P<id>\d+)/tags', '/tags', '/tickets/bulk'] as $route) {
            $key = 'feuer-kontaktform/v1' . $route;
            self::assertArrayHasKey($key, $routes, $route);
            self::assertIsCallable($routes[$key]['permission_callback']);
            self::assertNotSame('__return_true', $routes[$key]['permission_callback']);
        }
    }

    public function test_viewer_cannot_change_tickets(): void
    {
        $this->store->settings['role_access'] = ['editor' => ['tickets_view' => 1]];
        $this->rest->register_routes();
        $routes = $GLOBALS['feuer_test']['routes'];

        self::assertTrue(($routes['feuer-kontaktform/v1/tickets']['permission_callback'])());
        self::assertFalse(($routes['feuer-kontaktform/v1/tickets/(?P<id>\d+)/workflow']['permission_callback'])());
    }

    public function test_list_paginates_and_hides_private_fields(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->store->add_ticket([]);
        }
        $this->store->add_ticket(['status' => 'spam']);

        $response = $this->rest->list_tickets($this->request(['page' => 2, 'per_page' => 2]));

        self::assertSame('3', $response->headers['X-WP-Total']);
        self::assertSame('2', $response->headers['X-WP-TotalPages']);
        self::assertCount(1, $response->get_data());
        $item = $response->get_data()[0];
        self::assertSame('Offen', $item['status_label']);
        self::assertSame('Mitmachen', $item['subject']);
        self::assertSame('2026-12-01T10:00:00+01:00', $item['created_at']);
        foreach (['ip_address', 'user_agent', 'access_token_hash'] as $private) {
            self::assertArrayNotHasKey($private, $item);
        }
    }

    public function test_assigned_filter_maps_me_and_none(): void
    {
        $this->rest->list_tickets($this->request(['assigned' => 'me']));
        self::assertSame(7, $this->store->last_query['filters']['assigned_user_id']);

        $this->rest->list_tickets($this->request(['assigned' => 'none']));
        self::assertTrue($this->store->last_query['filters']['unassigned']);
    }

    public function test_detail_lists_allowed_actions_messages_and_notes(): void
    {
        $ticket = $this->store->add_ticket(['status' => 'resolved']);
        $this->store->add_message($ticket['id'], 'inbound', 'anna@example.org', 'feuerwehr@example.org', 'Danke!', ['sender_name' => 'Anna']);
        $this->store->add_ticket_note($ticket['id'], 7, 'Rückruf erledigt');

        $data = $this->rest->get_ticket($this->request(['id' => $ticket['id']]))->get_data();

        self::assertSame(['spam', 'trash', 'archive', 'open', 'in_progress', 'pending'], $data['allowed_actions']);
        self::assertSame('Anna', $data['messages'][0]['author_name']);
        self::assertSame('Rückruf erledigt', $data['notes'][0]['body']);
    }

    public function test_missing_ticket_returns_404(): void
    {
        $error = $this->rest->get_ticket($this->request(['id' => 42]));

        self::assertInstanceOf(WP_Error::class, $error);
        self::assertSame(404, $error->get_error_data()['status']);
    }

    public function test_workflow_refusal_returns_409_with_current_status(): void
    {
        $ticket = $this->store->add_ticket(['status' => 'trash']);

        $error = $this->rest->apply_workflow($this->request(['id' => $ticket['id'], 'action' => 'archive']));

        self::assertInstanceOf(WP_Error::class, $error);
        self::assertSame(409, $error->get_error_data()['status']);
        self::assertSame('trash', $error->get_error_data()['ticket_status']);
    }

    public function test_workflow_success_returns_updated_ticket(): void
    {
        $ticket = $this->store->add_ticket(['status' => 'archived']);

        $data = $this->rest->apply_workflow($this->request(['id' => $ticket['id'], 'action' => 'unarchive']))->get_data();

        self::assertSame('open', $data['status']);
    }

    public function test_assign_and_note(): void
    {
        $ticket = $this->store->add_ticket([]);

        $data = $this->rest->assign_ticket($this->request(['id' => $ticket['id'], 'user_id' => 8]))->get_data();
        self::assertSame(['id' => 8, 'name' => 'Max Wehr'], $data['assigned_user']);

        $data = $this->rest->add_note($this->request(['id' => $ticket['id'], 'body' => 'Bitte zurückrufen']))->get_data();
        self::assertCount(1, $data['notes']);
    }

    public function test_reply_refused_for_archived_ticket(): void
    {
        $ticket = $this->store->add_ticket(['status' => 'archived']);

        $error = $this->rest->reply($this->request(['id' => $ticket['id'], 'message' => 'Hallo']));

        self::assertInstanceOf(WP_Error::class, $error);
        self::assertSame('feuer_ticket_on_hold', $error->get_error_code());
        self::assertSame([], $this->store->messages);
    }

    public function test_meta_contains_counts_and_permissions(): void
    {
        $this->store->add_ticket([]);
        $this->store->add_ticket(['status' => 'archived']);

        $data = $this->rest->get_meta($this->request([]))->get_data();

        self::assertSame(['active' => 1, 'spam' => 0, 'trash' => 0, 'archived' => 1], $data['counts']);
        self::assertTrue($data['current_user']['can_reply']);
        self::assertFalse($data['current_user']['is_admin']);
        self::assertSame('Max Wehr', $data['users'][1]['name']);
    }

    private function request(array $params): WP_REST_Request
    {
        return new WP_REST_Request($params + [
            'page' => 1, 'per_page' => 25, 'search' => '', 'view' => 'active', 'status' => '',
            'department_id' => 0, 'topic_id' => 0, 'assigned' => '', 'date_from' => '', 'date_to' => '',
            'order' => 'newest', 'orderby' => 'created', 'priority' => '', 'tag' => '', 'overdue' => false,
        ]);
    }

    public function test_detail_contains_priority_tags_events_and_attachments(): void
    {
        $ticket = $this->store->add_ticket(['priority' => 'high', 'due_at' => '2026-12-01 18:00:00', 'status' => 'open']);
        $this->store->tags[$ticket['id']] = ['fahrzeug'];
        $this->store->add_event($ticket['id'], 7, 'status', ['from' => 'open', 'to' => 'in_progress']);
        $this->store->attachments[$ticket['id']] = [['id' => 5, 'message_id' => 1, 'file_name' => 'plan.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => 1200, 'stored_path' => '/secret/path']];

        $data = $this->rest->get_ticket($this->request(['id' => $ticket['id']]))->get_data();

        self::assertSame('high', $data['priority']);
        self::assertSame('Hoch', $data['priority_label']);
        self::assertTrue($data['overdue']);
        self::assertSame(['fahrzeug'], $data['tags']);
        self::assertSame('status', $data['events'][0]['type']);
        self::assertSame('plan.pdf', $data['attachments'][0]['name']);
        self::assertStringNotContainsString('secret', json_encode($data));
    }

    public function test_priority_and_tags_routes(): void
    {
        $ticket = $this->store->add_ticket([]);

        $data = $this->rest->set_priority($this->request(['id' => $ticket['id'], 'priority' => 'urgent']))->get_data();
        self::assertSame('urgent', $data['priority']);

        $data = $this->rest->set_tags($this->request(['id' => $ticket['id'], 'tags' => ['Atemschutz', 'atemschutz']]))->get_data();
        self::assertSame(['atemschutz'], $data['tags']);

        self::assertSame(404, $this->rest->set_tags($this->request(['id' => 99, 'tags' => []]))->get_error_data()['status']);
    }

    public function test_list_passes_new_filters(): void
    {
        $this->rest->list_tickets($this->request(['priority' => 'high', 'tag' => 'x', 'overdue' => true, 'orderby' => 'due', 'status' => 'pending']));
        $filters = $this->store->last_query['filters'];

        self::assertSame('high', $filters['priority']);
        self::assertSame('x', $filters['tag']);
        self::assertTrue($filters['overdue']);
        self::assertSame('due', $filters['orderby']);
        self::assertSame('pending', $filters['status']);
    }
}
