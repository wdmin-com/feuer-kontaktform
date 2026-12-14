<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class AutomationTest extends TestCase
{
    private Feuer_Test_In_Memory_Store $store;
    private array $mails = [];

    protected function setUp(): void
    {
        $this->store = new Feuer_Test_In_Memory_Store();
        $this->mails = [];
    }

    private function automation(array $settings): Feuer_Kontaktform_Support_Automation
    {
        $settings = Feuer_Kontaktform_Support_Desk_Settings::sanitize($settings);
        $service = new Feuer_Kontaktform_Support_Ticket_Service($this->store, $settings);
        return new Feuer_Kontaktform_Support_Automation($this->store, $service, function (string $to, string $subject, string $body): bool {
            $this->mails[] = [$to, $subject, $body];
            return true;
        }, $settings);
    }

    private function rule(array $override = []): array
    {
        return $override + [
            'name' => 'Spenden', 'trigger' => 'ticket_created', 'match' => 'all',
            'conditions' => [['field' => 'subject', 'operator' => 'contains', 'value' => 'spende']],
            'actions' => [['type' => 'add_tag', 'value' => 'Spende'], ['type' => 'set_priority', 'value' => 'high'], ['type' => 'assign', 'value' => '8']],
        ];
    }

    public function test_conditions_are_case_insensitive_and_support_all_operators(): void
    {
        $ticket = ['subject' => 'Frage zur SPENDENQUITTUNG', 'sender_email' => 'kasse@verein.de', 'department_id' => 3];
        $match = static fn (string $field, string $op, string $value): bool => Feuer_Kontaktform_Support_Automation::condition_matches(['field' => $field, 'operator' => $op, 'value' => $value], $ticket);

        self::assertTrue($match('subject', 'contains', 'spende'));
        self::assertFalse($match('subject', 'not_contains', 'Spende'));
        self::assertTrue($match('sender_email', 'ends_with', '@VEREIN.de'));
        self::assertTrue($match('department_id', 'equals', '3'));
        self::assertFalse($match('department_id', 'equals', '4'));
        self::assertFalse($match('subject', 'contains', ''), 'Leere Bedingung trifft nie zu');
    }

    public function test_match_any_all_and_disabled_rules(): void
    {
        $ticket = ['subject' => 'Spende', 'message' => 'Hallo'];
        $rule = Feuer_Kontaktform_Support_Desk_Settings::sanitize(['rules' => [$this->rule([
            'conditions' => [['field' => 'subject', 'operator' => 'contains', 'value' => 'spende'], ['field' => 'message', 'operator' => 'contains', 'value' => 'zelt']],
        ])]])['rules'][0];

        self::assertFalse(Feuer_Kontaktform_Support_Automation::rule_matches($rule, $ticket, 'ticket_created'));
        self::assertTrue(Feuer_Kontaktform_Support_Automation::rule_matches(['match' => 'any'] + $rule, $ticket, 'ticket_created'));
        self::assertFalse(Feuer_Kontaktform_Support_Automation::rule_matches(['match' => 'any'] + $rule, $ticket, 'customer_reply'), 'Anderer Auslöser');
        self::assertFalse(Feuer_Kontaktform_Support_Automation::rule_matches(['enabled' => false, 'match' => 'any'] + $rule, $ticket, 'ticket_created'));
    }

    public function test_apply_rules_changes_ticket_and_records_event(): void
    {
        $this->store->add_ticket(['id' => 1, 'subject' => 'Spende für die Jugend']);
        $applied = $this->automation(['rules' => [$this->rule(), $this->rule(['name' => 'Zweite', 'actions' => [['type' => 'add_tag', 'value' => 'zwei']]])]])->apply_rules(1, 'ticket_created');

        self::assertSame(['Spenden', 'Zweite'], $applied);
        self::assertSame(['spende', 'zwei'], $this->store->get_tags(1));
        self::assertSame('high', $this->store->tickets[1]['priority']);
        self::assertSame(8, $this->store->tickets[1]['assigned_user_id']);
        $rule_events = array_values(array_filter($this->store->events[1], static fn (array $e): bool => $e['type'] === 'rule'));
        self::assertSame('Spenden', $rule_events[0]['data']['name']);
    }

    public function test_stop_flag_and_spam_end_rule_processing(): void
    {
        $this->store->add_ticket(['id' => 1, 'subject' => 'Spende']);
        $applied = $this->automation(['rules' => [
            $this->rule(['stop' => true, 'actions' => [['type' => 'add_tag', 'value' => 'a']]]),
            $this->rule(['name' => 'Nie', 'actions' => [['type' => 'add_tag', 'value' => 'b']]]),
        ]])->apply_rules(1, 'ticket_created');
        self::assertSame(['Spenden'], $applied);

        $this->store->add_ticket(['id' => 2, 'subject' => 'Spende']);
        $applied = $this->automation(['rules' => [
            $this->rule(['actions' => [['type' => 'set_status', 'value' => 'spam']]]),
            $this->rule(['name' => 'Nie', 'actions' => [['type' => 'add_tag', 'value' => 'b']]]),
        ]])->apply_rules(2, 'ticket_created');
        self::assertSame(['Spenden'], $applied);
        self::assertSame('spam', $this->store->tickets[2]['status']);
    }

    public function test_follow_up_detection(): void
    {
        self::assertFalse(Feuer_Kontaktform_Support_Automation::is_follow_up([['direction' => 'inbound']]));
        self::assertFalse(Feuer_Kontaktform_Support_Automation::is_follow_up([['direction' => 'inbound'], ['direction' => 'outbound']]));
        self::assertTrue(Feuer_Kontaktform_Support_Automation::is_follow_up([['direction' => 'inbound'], ['direction' => 'outbound'], ['direction' => 'inbound']]));
    }

    public function test_out_of_office_only_outside_business_hours_and_limited_per_day(): void
    {
        $settings = [
            'business_hours' => ['enabled' => true, 'days' => [1, 2, 3, 4, 5], 'start' => '08:00', 'end' => '16:00'],
            'out_of_office' => ['enabled' => true, 'subject' => 'Eingang {ticket_code}', 'body' => 'Hallo {name}'],
            'auto_reply_limit_per_day' => 2,
        ];
        $automation = $this->automation($settings);
        $inside = new DateTimeImmutable('2026-12-02 10:00:00', new DateTimeZone('Europe/Berlin'));
        $outside = new DateTimeImmutable('2026-12-05 10:00:00', new DateTimeZone('Europe/Berlin'));

        foreach ([1, 2, 3] as $id) {
            $this->store->add_ticket(['id' => $id]);
        }
        self::assertFalse($automation->maybe_out_of_office(1, $inside));
        self::assertTrue($automation->maybe_out_of_office(1, $outside));
        self::assertTrue($automation->maybe_out_of_office(2, $outside));
        self::assertFalse($automation->maybe_out_of_office(3, $outside), 'Tageslimit erreicht');

        self::assertCount(2, $this->mails);
        self::assertSame('Eingang 10000001', $this->mails[0][1]);
        self::assertSame('Hallo Anna Beispiel', $this->mails[0][2]);
        self::assertSame('outbound', $this->store->messages[1][0]['direction']);
        self::assertSame('out_of_office', json_decode($this->store->messages[1][0]['raw_json'], true)['source']);
        self::assertSame('limit', $this->store->events[3][0]['data']['skipped']);
    }

    public function test_timers_close_archive_purge_and_report_overdue_once(): void
    {
        $this->store->add_ticket(['id' => 1, 'status' => 'pending', 'updated_at' => '2026-11-20 10:00:00']);
        $this->store->add_ticket(['id' => 2, 'status' => 'pending', 'updated_at' => '2026-12-02 10:00:00']);
        $this->store->add_ticket(['id' => 3, 'status' => 'resolved', 'resolved_at' => '2026-10-01 10:00:00']);
        $this->store->add_ticket(['id' => 4, 'status' => 'trash', 'updated_at' => '2026-10-01 10:00:00']);
        $this->store->add_ticket(['id' => 5, 'status' => 'open', 'due_at' => '2026-12-03 08:00:00']);
        $this->store->add_ticket(['id' => 6, 'status' => 'open', 'due_at' => '2026-12-03 08:00:00', 'first_response_at' => '2026-12-03 07:00:00']);

        $automation = $this->automation(['auto_close_pending_days' => 7, 'auto_archive_resolved_days' => 30, 'purge_trash_days' => 30]);
        $now = new DateTimeImmutable('2026-12-03 12:00:00', new DateTimeZone('Europe/Berlin'));
        $result = $automation->run_timers($now);

        self::assertSame(['closed' => 1, 'archived' => 1, 'purged' => 1, 'overdue' => 1], $result);
        self::assertSame('resolved', $this->store->tickets[1]['status']);
        self::assertSame('pending', $this->store->tickets[2]['status']);
        self::assertSame('archived', $this->store->tickets[3]['status']);
        self::assertArrayNotHasKey(4, $this->store->tickets);
        self::assertContains(['feuer_kontaktform_ticket_overdue', [5]], $GLOBALS['feuer_test']['fired']);

        self::assertSame(0, $automation->run_timers($now)['overdue'], 'Überfällig wird nur einmal gemeldet');
    }

    public function test_zero_days_disable_timers(): void
    {
        $this->store->add_ticket(['id' => 1, 'status' => 'trash', 'updated_at' => '2020-01-01 00:00:00']);
        $result = $this->automation(['auto_close_pending_days' => 0, 'auto_archive_resolved_days' => 0, 'purge_trash_days' => 0, 'overdue_alerts' => false])
            ->run_timers(new DateTimeImmutable('2026-12-03 12:00:00'));
        self::assertSame(['closed' => 0, 'archived' => 0, 'purged' => 0, 'overdue' => 0], $result);
        self::assertArrayHasKey(1, $this->store->tickets);
    }
}
