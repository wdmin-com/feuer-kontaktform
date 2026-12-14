<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class AwaitingReplyTest extends TestCase
{
    public function test_new_request_awaits_reply(): void
    {
        $this->assertTrue(Feuer_Kontaktform_Support_Rest::awaiting_reply(['status' => 'open', 'first_response_at' => null]));
        $this->assertTrue(Feuer_Kontaktform_Support_Rest::awaiting_reply(['status' => 'quarantined', 'first_response_at' => '']));
    }

    public function test_customer_reply_after_answer_awaits_reply(): void
    {
        $this->assertTrue(Feuer_Kontaktform_Support_Rest::awaiting_reply([
            'status' => 'open',
            'first_response_at' => '2026-12-12 10:00:00',
            'last_agent_activity_at' => '2026-12-12 10:00:00',
            'last_customer_activity_at' => '2026-12-12 11:30:00',
        ]));
    }

    public function test_answered_request_does_not_await_reply(): void
    {
        $this->assertFalse(Feuer_Kontaktform_Support_Rest::awaiting_reply([
            'status' => 'in_progress',
            'first_response_at' => '2026-12-12 10:00:00',
            'last_agent_activity_at' => '2026-12-12 12:00:00',
            'last_customer_activity_at' => '2026-12-12 11:30:00',
        ]));
    }

    public function test_closed_states_never_await_reply(): void
    {
        foreach (['pending', 'resolved', 'archived', 'spam', 'trash'] as $status) {
            $this->assertFalse(Feuer_Kontaktform_Support_Rest::awaiting_reply(['status' => $status, 'first_response_at' => null]), $status);
        }
    }
}
