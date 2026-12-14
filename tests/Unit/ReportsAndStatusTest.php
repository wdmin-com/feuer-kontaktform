<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class ReportsAndStatusTest extends TestCase
{
    public function test_report_counts_kpis_series_and_groups(): void
    {
        $tz = new DateTimeZone('Europe/Berlin');
        $rows = [
            ['status' => 'resolved', 'priority' => 'high', 'department_name' => 'Jugend', 'assigned_user_name' => 'Max', 'origin' => 'web_form',
                'created_at' => '2026-12-01 10:00:00', 'first_response_at' => '2026-12-01 11:00:00', 'due_at' => '2026-12-01 18:00:00', 'resolved_at' => '2026-12-02 09:00:00'],
            ['status' => 'open', 'priority' => 'normal', 'department_name' => 'Jugend', 'assigned_user_name' => '', 'origin' => 'direct_email',
                'created_at' => '2026-12-02 10:00:00', 'first_response_at' => '2026-12-03 10:00:00', 'due_at' => '2026-12-03 08:00:00', 'resolved_at' => null],
            ['status' => 'open', 'priority' => 'normal', 'department_name' => 'Verwaltung', 'assigned_user_name' => '', 'origin' => 'web_form',
                'created_at' => '2026-12-03 09:00:00', 'first_response_at' => null, 'due_at' => '2026-12-04 09:00:00', 'resolved_at' => null],
            ['status' => 'archived', 'priority' => 'low', 'department_name' => 'Jugend', 'assigned_user_name' => 'Max', 'origin' => 'web_form',
                'created_at' => '2026-11-01 10:00:00', 'first_response_at' => '2026-11-01 11:00:00', 'due_at' => null, 'resolved_at' => '2026-12-03 10:00:00'],
        ];
        $report = Feuer_Kontaktform_Support_Reports::build($rows, new DateTimeImmutable('2026-12-01 00:00:00', $tz), new DateTimeImmutable('2026-12-03 23:00:00', $tz));

        self::assertSame(3, $report['kpis']['created']);
        self::assertSame(2, $report['kpis']['resolved'], 'Auch vor dem Zeitraum eingegangene, jetzt erledigte Anfragen zählen');
        self::assertSame(750, $report['kpis']['first_response_median_minutes'], 'Median aus 60 und 1440 Minuten');
        self::assertSame(2, $report['kpis']['sla_total'], 'Offene Anfrage mit Frist in der Zukunft zählt noch nicht');
        self::assertSame(1, $report['kpis']['sla_met']);
        self::assertSame(50, $report['kpis']['sla_percent']);
        self::assertCount(3, $report['series']);
        self::assertSame(['date' => '2026-12-03', 'created' => 1, 'resolved' => 1], $report['series'][2]);
        self::assertSame(['name' => 'Jugend', 'created' => 2, 'open' => 1], $report['by_department'][0]);
        self::assertSame('Max', $report['by_assignee'][0]['name']);
        self::assertSame(2, $report['by_assignee'][0]['resolved']);
        self::assertSame(['name' => 'Kontaktformular', 'count' => 2], $report['by_origin'][0]);
        self::assertSame('urgent', $report['by_priority'][0]['key']);
    }

    public function test_overdue_unanswered_request_counts_as_missed(): void
    {
        $rows = [['status' => 'open', 'priority' => 'normal', 'department_name' => 'Jugend', 'assigned_user_name' => '', 'origin' => 'web_form',
            'created_at' => '2026-12-01 09:00:00', 'first_response_at' => null, 'due_at' => '2026-12-02 09:00:00', 'resolved_at' => null]];
        $report = Feuer_Kontaktform_Support_Reports::build($rows, new DateTimeImmutable('2026-12-01 00:00:00'), new DateTimeImmutable('2026-12-03 12:00:00'));
        self::assertSame(1, $report['kpis']['sla_total']);
        self::assertSame(0, $report['kpis']['sla_met']);
    }

    public function test_median_and_empty_report(): void
    {
        self::assertNull(Feuer_Kontaktform_Support_Reports::median([]));
        self::assertSame(5, Feuer_Kontaktform_Support_Reports::median([9, 1, 5]));
        $empty = Feuer_Kontaktform_Support_Reports::build([], new DateTimeImmutable('2026-12-01'), new DateTimeImmutable('2026-12-07 12:00'));
        self::assertCount(7, $empty['series']);
        self::assertNull($empty['kpis']['sla_percent']);
    }

    public function test_status_link_token_and_url(): void
    {
        $ticket = ['id' => 4, 'ticket_code' => '12345678', 'created_at' => '2026-12-01 10:00:00'];
        $token = Feuer_Kontaktform_Support_Status_Page::token($ticket);

        self::assertSame(32, strlen($token));
        self::assertTrue(Feuer_Kontaktform_Support_Status_Page::verify($ticket, $token));
        self::assertFalse(Feuer_Kontaktform_Support_Status_Page::verify(['ticket_code' => '12345679'] + $ticket, $token));
        self::assertFalse(Feuer_Kontaktform_Support_Status_Page::verify($ticket, ''));

        self::assertSame('', Feuer_Kontaktform_Support_Status_Page::url($ticket, ['status_page' => ['enabled' => false]]));
        self::assertSame(
            'https://example.org/wp-admin/admin-post.php?action=feuer_ticket_status&anfrage=12345678&schluessel=' . $token,
            Feuer_Kontaktform_Support_Status_Page::url($ticket, ['status_page' => ['enabled' => true, 'page_id' => 0]])
        );
        $GLOBALS['feuer_test']['permalinks'][12] = 'https://example.org/status/';
        self::assertSame(
            'https://example.org/status/?anfrage=12345678&schluessel=' . $token,
            Feuer_Kontaktform_Support_Status_Page::url($ticket, ['status_page' => ['enabled' => true, 'page_id' => 12]])
        );
    }

    public function test_desk_settings_status_page_defaults(): void
    {
        $settings = Feuer_Kontaktform_Support_Desk_Settings::sanitize(['status_page' => ['enabled' => '1', 'page_id' => '-3']]);
        self::assertSame(['enabled' => true, 'page_id' => 0, 'allow_reply' => true], $settings['status_page']);
        self::assertTrue($settings['overdue_alerts']);
        self::assertFalse(Feuer_Kontaktform_Support_Desk_Settings::sanitize(['overdue_alerts' => false])['overdue_alerts']);
    }

    public function test_reports_route_returns_counts_and_report(): void
    {
        $GLOBALS['feuer_test']['caps'] = ['manage_options'];
        $store = new Feuer_Test_In_Memory_Store();
        $rest = new Feuer_Kontaktform_Support_Rest_Desk($store, new Feuer_Kontaktform_Support_Access($store));
        $rest->register_routes();

        self::assertArrayHasKey('feuer-kontaktform/v1/reports', $GLOBALS['feuer_test']['routes']);
        self::assertArrayHasKey('feuer-kontaktform/v1/me/notifications', $GLOBALS['feuer_test']['routes']);
        $response = $rest->get_reports(new WP_REST_Request(['days' => 7]));
        self::assertSame(7, $response->data['days']);
        self::assertSame(1, $response->data['counts']['overdue']);
        self::assertCount(7, $response->data['report']['series']);
    }
}
