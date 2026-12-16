<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class BlocklistTest extends TestCase
{
    private Feuer_Test_In_Memory_Store $store;
    private Feuer_Kontaktform_Support_Blocklist $blocklist;

    protected function setUp(): void
    {
        feuer_test_reset();
        $this->store = new Feuer_Test_In_Memory_Store();
        $tickets = new Feuer_Kontaktform_Support_Ticket_Service($this->store, []);
        $this->blocklist = new Feuer_Kontaktform_Support_Blocklist($this->store, $tickets, static fn (string $email): bool => $email === 'team@example.org');
        $this->store->add_ticket(['id' => 5, 'sender_email' => 'Anna@Example.org']);
    }

    public function test_block_moves_the_ticket_to_spam_and_ignores_case(): void
    {
        self::assertFalse(Feuer_Kontaktform_Support_Blocklist::is_blocked('anna@example.org'));
        self::assertTrue($this->blocklist->block(5, 7)['success']);
        self::assertTrue(Feuer_Kontaktform_Support_Blocklist::is_blocked('ANNA@example.ORG'));
        self::assertFalse(Feuer_Kontaktform_Support_Blocklist::is_blocked('anna2@example.org'));
        self::assertSame('spam', $this->store->tickets[5]['status']);
    }

    public function test_unblock_keeps_the_ticket_where_it_is(): void
    {
        $this->blocklist->block(5, 7);
        self::assertTrue($this->blocklist->unblock('anna@example.org', 7));
        self::assertFalse($this->blocklist->unblock('anna@example.org', 7));
        self::assertFalse(Feuer_Kontaktform_Support_Blocklist::is_blocked('anna@example.org'));
        self::assertSame('spam', $this->store->tickets[5]['status']);
    }

    public function test_team_addresses_and_missing_addresses_are_refused(): void
    {
        $this->store->add_ticket(['id' => 6, 'sender_email' => 'team@example.org']);
        $this->store->add_ticket(['id' => 7, 'sender_email' => '']);
        foreach ([6, 7, 99] as $id) {
            self::assertFalse($this->blocklist->block($id, 7)['success']);
        }
        self::assertSame([], Feuer_Kontaktform_Support_Blocklist::all());
        self::assertFalse(Feuer_Kontaktform_Support_Blocklist::is_blocked(''));
        self::assertSame('open', $this->store->tickets[6]['status']);
    }

    public function test_notice_names_contact_and_keeps_sender_text_on_one_line(): void
    {
        $notice = Feuer_Kontaktform_Support_Blocklist::notice(
            ['sender_email' => 'anna@example.org', 'sender_name' => "Anna\nBcc: x@example.org", 'ticket_code' => '123', 'subject' => 'Frage'],
            'Feuerwehr',
            'Max',
            'https://desk'
        );
        self::assertSame('[Feuerwehr] Kontakt blockiert: anna@example.org', $notice['subject']);
        self::assertStringContainsString('Name: Anna Bcc: x@example.org', $notice['body']);
        self::assertStringContainsString('Blockiert von: Max', $notice['body']);
        self::assertStringContainsString('https://desk', $notice['body']);
    }
}
