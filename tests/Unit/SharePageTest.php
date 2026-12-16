<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class SharePageTest extends TestCase
{
    private const NOW = 1796000000;

    private Feuer_Test_In_Memory_Store $store;
    private Feuer_Kontaktform_Support_Share_Page $page;

    protected function setUp(): void
    {
        feuer_test_reset();
        $this->store = new Feuer_Test_In_Memory_Store();
        $access = new Feuer_Kontaktform_Support_Access($this->store);
        $tickets = new Feuer_Kontaktform_Support_Ticket_Service($this->store, []);
        $this->page = new Feuer_Kontaktform_Support_Share_Page($this->store, $access, $tickets, new Feuer_Kontaktform_Support_Rest($this->store, $access, $tickets));
        $this->store->add_ticket(['id' => 5, 'sender_phone' => '0171 234', 'message' => "Hallo <b>Team</b>", 'fields' => ['email' => 'anna@example.org', 'wunsch_termin' => 'Montag']]);
    }

    private function token(int $ticket_id = 5): string
    {
        parse_str((string) parse_url($this->page->create_url($ticket_id, self::NOW), PHP_URL_QUERY), $query);
        return (string) $query['schluessel'];
    }

    private function as_team(bool $reply = true): void
    {
        $this->store->settings['role_access'] = ['editor' => ['tickets_view' => 1] + ($reply ? ['tickets_reply' => 1] : [])];
    }

    private function as_guest(): void
    {
        $GLOBALS['feuer_test']['logged_in'] = false;
    }

    public function test_link_is_random_and_only_the_hash_is_stored(): void
    {
        $token = $this->token();
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $token);
        self::assertTrue($token !== $this->token());
        self::assertArrayNotHasKey($token, $this->store->share_links);
        self::assertStringNotContainsString($token, (string) json_encode([$this->store->share_links, $this->store->logs]));
        self::assertSame('', $this->page->create_url(0));
    }

    public function test_mail_link_is_open_for_twelve_hours_then_needs_login(): void
    {
        $this->as_guest();
        $token = $this->token();
        $end = self::NOW + 12 * HOUR_IN_SECONDS;

        self::assertSame(5, $this->page->resolve($token, $end - 1)['ticket']['id']);
        self::assertNull($this->page->resolve($token, $end));
        $GLOBALS['feuer_test']['logged_in'] = true;
        self::assertNull($this->page->resolve($token, $end));
        $this->as_team(false);
        self::assertSame(5, $this->page->resolve($token, $end)['ticket']['id']);
        $this->as_guest();
        self::assertNull($this->page->resolve(str_repeat('a', 64), self::NOW));
        self::assertNull($this->page->resolve('', self::NOW));
    }

    public function test_spam_and_trash_are_only_visible_to_the_team(): void
    {
        $token = $this->token();
        $this->store->tickets[5]['status'] = 'trash';

        $this->as_team();
        self::assertSame(5, $this->page->resolve($token, self::NOW)['ticket']['id']);
        $this->as_guest();
        self::assertNull($this->page->resolve($token, self::NOW));
    }

    public function test_shared_link_is_read_only_without_permission(): void
    {
        $ticket = $this->store->get_ticket(5);
        foreach (['guest', 'viewer'] as $who) {
            $who === 'guest' ? $this->as_guest() : $this->as_team(false);
            self::assertSame([], $this->page->available_actions($ticket));
            foreach (['spam', 'archive', 'trash', 'resolve', 'reply'] as $operation) {
                self::assertSame('', $this->page->handle($ticket, $operation, 'Hallo')['done']);
            }
            $GLOBALS['feuer_test']['logged_in'] = true;
        }
        self::assertSame('open', $this->store->tickets[5]['status']);
        self::assertSame([], $this->store->workflow_calls);
    }

    public function test_guest_page_hides_contact_data_and_escapes(): void
    {
        $this->as_guest();
        $this->store->add_ticket_note(5, 7, 'Interne Info');
        $html = $this->page->ticket_html($this->store->get_ticket(5), 'abc', self::NOW);

        self::assertStringContainsString('Hallo &lt;b&gt;Team', $html);
        self::assertStringContainsString('Montag', $html);
        self::assertStringContainsString('Zum Bearbeiten anmelden', $html);
        self::assertStringContainsString(rawurlencode('#teilen'), $html);
        foreach (['anna@example.org', '0171 234', 'Interne Info', '<textarea', 'fk_operation'] as $hidden) {
            self::assertStringNotContainsString($hidden, $html);
        }
    }

    public function test_team_can_move_and_restore(): void
    {
        $this->as_team();
        $ticket = $this->store->get_ticket(5);
        self::assertSame(['resolve', 'archive', 'spam', 'trash'], $this->page->available_actions($ticket));
        self::assertStringContainsString('anna@example.org', $this->page->ticket_html($ticket, 'abc', self::NOW));

        self::assertSame('spam', $this->page->handle($ticket, 'spam')['done']);
        self::assertSame('spam', $this->store->tickets[5]['status']);
        $ticket = $this->store->get_ticket(5);
        self::assertFalse($this->page->can_reply($ticket));
        self::assertSame(['unspam', 'trash'], $this->page->available_actions($ticket));
        self::assertSame('unspam', $this->page->handle($ticket, 'unspam')['done']);
        self::assertSame('open', $this->store->tickets[5]['status']);
    }

    public function test_team_shares_for_a_chosen_time_and_can_end_it(): void
    {
        $this->as_team();
        $ticket = $this->store->get_ticket(5);
        $now = time();
        $tokens = [];
        foreach ([1, 168] as $hours) {
            $shared = $this->page->share($ticket, $hours, $now);
            self::assertSame('', $shared['error']);
            parse_str((string) parse_url($shared['url'], PHP_URL_QUERY), $query);
            $tokens[$hours] = (string) $query['schluessel'];
        }
        self::assertTrue($tokens[1] !== $tokens[168]);
        self::assertStringContainsString('end_share', $this->page->ticket_html($ticket, 'abc', 0));

        $this->as_guest();
        self::assertSame(5, $this->page->resolve($tokens[1], $now + HOUR_IN_SECONDS - 1)['ticket']['id']);
        self::assertNull($this->page->resolve($tokens[1], $now + HOUR_IN_SECONDS));
        self::assertSame(5, $this->page->resolve($tokens[168], $now + 6 * DAY_IN_SECONDS)['ticket']['id']);
        self::assertSame('', $this->page->handle($ticket, 'end_share', '', 2)['done']);

        $GLOBALS['feuer_test']['logged_in'] = true;
        self::assertSame('', $this->page->handle(['id' => 6] + $ticket, 'end_share', '', 2)['done']);
        self::assertSame('end_share', $this->page->handle($ticket, 'end_share', '', 2)['done']);
        $this->as_guest();
        self::assertNull($this->page->resolve($tokens[168], $now + 1));
    }

    public function test_sharing_needs_permission_a_listed_time_and_an_active_ticket(): void
    {
        $ticket = $this->store->get_ticket(5);
        $this->as_team(false);
        self::assertSame('', $this->page->share($ticket, 24)['url']);
        self::assertStringNotContainsString('fk_hours', $this->page->ticket_html($ticket, 'abc', 0));
        $this->as_team();
        self::assertSame('', $this->page->share($ticket, 9999)['url']);
        self::assertSame('', $this->page->share(['status' => 'spam'] + $ticket, 24)['url']);
        self::assertSame([], $this->store->share_links);
    }

    public function test_reply_errors_keep_the_status(): void
    {
        $this->as_team();
        $ticket = $this->store->get_ticket(5);
        self::assertSame('Der Antworttext fehlt.', $this->page->handle($ticket, 'reply', ' ')['error']);
        self::assertStringContainsString('zu lang', $this->page->handle($ticket, 'reply', str_repeat('x', 10001))['error']);
        self::assertSame('open', $this->store->tickets[5]['status']);
    }

    public function test_mail_text_with_and_without_preview_link(): void
    {
        $message = ['title' => 'Neue Anfrage #1', 'body' => 'Frage'];
        $with = Feuer_Kontaktform_Support_Notifications::email_body($message, 'https://desk', 'https://vorschau');
        self::assertStringContainsString('12 Stunden ohne Anmeldung', $with);
        self::assertStringContainsString('https://vorschau', $with);
        self::assertStringNotContainsString('12 Stunden', Feuer_Kontaktform_Support_Notifications::email_body($message, 'https://desk'));
    }

    public function test_excerpt_uses_the_latest_message_and_is_short(): void
    {
        self::assertSame('Alt', Feuer_Kontaktform_Support_Rest::excerpt(['message' => 'Alt']));
        self::assertSame('Neu und kurz', Feuer_Kontaktform_Support_Rest::excerpt(['message' => 'Alt', 'last_inbound_body' => "Neu\n\n und kurz"]));
        self::assertSame('äöü…', Feuer_Kontaktform_Support_Rest::excerpt(['message' => 'äöüß'], 3));
        self::assertSame('äöü', Feuer_Kontaktform_Support_Rest::excerpt(['message' => 'äöü'], 3));
    }
}
