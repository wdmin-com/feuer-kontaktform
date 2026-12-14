<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TicketServiceTest extends TestCase
{
    private Feuer_Test_In_Memory_Store $store;
    private Feuer_Kontaktform_Support_Ticket_Service $service;

    protected function setUp(): void
    {
        feuer_test_reset();
        $this->store = new Feuer_Test_In_Memory_Store();
        $this->service = new Feuer_Kontaktform_Support_Ticket_Service($this->store);
    }

    /** @return array<string,array{string,string,bool}> */
    public static function transitions(): array
    {
        return [
            'spam from open' => ['open', 'spam', true],
            'spam from archived is refused' => ['archived', 'spam', false],
            'unspam from spam' => ['spam', 'unspam', true],
            'unspam from open is refused' => ['open', 'unspam', false],
            'trash from spam' => ['spam', 'trash', true],
            'trash twice is refused' => ['trash', 'trash', false],
            'untrash from trash' => ['trash', 'untrash', true],
            'archive from resolved' => ['resolved', 'archive', true],
            'archive from trash is refused' => ['trash', 'archive', false],
            'unarchive from archived' => ['archived', 'unarchive', true],
            'resolve from in_progress' => ['in_progress', 'resolve', true],
            'resolve when already resolved is refused' => ['resolved', 'resolve', false],
            'reopen from resolved' => ['resolved', 'open', true],
            'work status from quarantine is refused' => ['quarantined', 'in_progress', false],
            'work status from archive is refused' => ['archived', 'open', false],
            'unknown action is refused' => ['open', 'delete', false],
            'pending from in_progress' => ['in_progress', 'pending', true],
            'reopen from pending' => ['pending', 'open', true],
            'pending from spam is refused' => ['spam', 'pending', false],
        ];
    }

    #[DataProvider('transitions')]
    public function test_can_apply(string $status, string $action, bool $expected): void
    {
        self::assertSame($expected, $this->service->can_apply(['status' => $status], $action));
    }

    public function test_apply_updates_status_and_records_actor(): void
    {
        $ticket = $this->store->add_ticket(['status' => 'open']);

        $result = $this->service->apply($ticket['id'], 'archive', 7);

        self::assertTrue($result['success']);
        self::assertSame('archived', $result['status']);
        self::assertSame([[$ticket['id'], 'archived', 7, 'rest_archive']], $this->store->workflow_calls);
    }

    public function test_apply_reports_missing_and_refused(): void
    {
        $ticket = $this->store->add_ticket(['status' => 'spam']);

        self::assertSame('not_found', $this->service->apply(999, 'spam', 7)['code']);
        self::assertSame('not_allowed', $this->service->apply($ticket['id'], 'archive', 7)['code']);
        self::assertSame([], $this->store->workflow_calls);
    }

    public function test_bulk_skips_disallowed_and_caps_at_200(): void
    {
        $open = $this->store->add_ticket(['status' => 'open']);
        $spam = $this->store->add_ticket(['status' => 'spam']);

        $result = $this->service->apply_bulk([$open['id'], $spam['id'], $open['id'], 0, 999], 'spam', 7);

        self::assertSame([$open['id']], $result['changed']);
        self::assertSame([$spam['id'], 999], $result['skipped']);

        $many = $this->service->apply_bulk(range(1000, 1300), 'spam', 7);
        self::assertCount(200, $many['skipped']);
    }

    public function test_restore_returns_ticket_to_status_before_hold(): void
    {
        $ticket = $this->store->add_ticket(['status' => 'in_progress']);
        $this->service->apply($ticket['id'], 'archive', 7);
        self::assertSame('in_progress', $this->store->tickets[$ticket['id']]['held_status']);

        $result = $this->service->apply($ticket['id'], 'unarchive', 7);

        self::assertSame('in_progress', $result['status']);
        self::assertSame('in_progress', $this->store->tickets[$ticket['id']]['status']);
    }

    public function test_restore_falls_back_to_open_for_old_tickets(): void
    {
        $ticket = $this->store->add_ticket(['status' => 'trash', 'held_status' => '']);

        self::assertSame('open', $this->service->apply($ticket['id'], 'untrash', 7)['status']);
    }

    public function test_spam_then_trash_keeps_original_status(): void
    {
        $ticket = $this->store->add_ticket(['status' => 'pending']);
        $this->service->apply($ticket['id'], 'spam', 7);
        $this->service->apply($ticket['id'], 'trash', 7);

        self::assertSame('pending', $this->service->apply($ticket['id'], 'untrash', 7)['status']);
    }

    public function test_set_priority_recalculates_due_date_until_first_response(): void
    {
        $service = new Feuer_Kontaktform_Support_Ticket_Service($this->store, Feuer_Kontaktform_Support_Desk_Settings::defaults());
        $ticket = $this->store->add_ticket(['created_at' => '2026-12-01 10:00:00']);

        self::assertTrue($service->set_priority($ticket['id'], 'urgent', 7));
        self::assertSame('urgent', $this->store->tickets[$ticket['id']]['priority']);
        self::assertSame('2026-12-01 12:00:00', $this->store->tickets[$ticket['id']]['due_at']);
        self::assertSame(['from' => 'normal', 'to' => 'urgent'], $this->store->events[$ticket['id']][0]['data']);

        $this->store->tickets[$ticket['id']]['first_response_at'] = '2026-12-01 11:00:00';
        $service->set_priority($ticket['id'], 'low', 7);
        self::assertSame('2026-12-01 12:00:00', $this->store->tickets[$ticket['id']]['due_at'], 'nach erster Antwort bleibt die Frist');
    }

    public function test_set_priority_rejects_unknown_values(): void
    {
        $ticket = $this->store->add_ticket([]);
        self::assertFalse($this->service->set_priority($ticket['id'], 'sofort', 7));
        self::assertFalse($this->service->set_priority(999, 'high', 7));
    }

    public function test_set_tags_normalises_and_records_diff(): void
    {
        $ticket = $this->store->add_ticket([]);
        $this->store->tags[$ticket['id']] = ['alt'];

        $tags = $this->service->set_tags($ticket['id'], ['Neu', 'alt', 'neu'], 7);

        self::assertSame(['alt', 'neu'], $tags);
        self::assertSame(['added' => ['neu'], 'removed' => []], $this->store->events[$ticket['id']][0]['data']);
        self::assertNull($this->service->set_tags(999, ['x'], 7));
    }

    public function test_customer_message_reopens_waiting_resolved_and_archived_tickets(): void
    {
        foreach (['pending' => true, 'resolved' => true, 'archived' => true, 'in_progress' => false, 'spam' => false, 'trash' => false] as $status => $reopens) {
            $ticket = $this->store->add_ticket(['status' => $status]);
            self::assertSame($reopens, $this->service->handle_customer_message($ticket['id']), $status);
            self::assertSame($reopens ? 'open' : $status, $this->store->tickets[$ticket['id']]['status'], $status);
        }
    }
}
