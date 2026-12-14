<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class DeskSettingsTest extends TestCase
{
    private function at(string $time): DateTimeImmutable
    {
        return new DateTimeImmutable($time, new DateTimeZone('Europe/Berlin'));
    }

    public function test_sanitize_fills_defaults_and_clamps_values(): void
    {
        $settings = Feuer_Kontaktform_Support_Desk_Settings::sanitize([
            'sla_hours' => ['urgent' => -5, 'high' => '12'],
            'auto_close_pending_days' => 9999,
            'holidays' => ['2026-12-24', 'kein Datum', '2026-12-24'],
            'business_hours' => ['enabled' => true, 'days' => [1, 9, 2], 'start' => '09:00', 'end' => '08:00'],
        ]);

        self::assertSame(0, $settings['sla_hours']['urgent']);
        self::assertSame(12, $settings['sla_hours']['high']);
        self::assertSame(24, $settings['sla_hours']['normal']);
        self::assertSame(365, $settings['auto_close_pending_days']);
        self::assertSame(['2026-12-24'], $settings['holidays']);
        self::assertSame([1, 2], $settings['business_hours']['days']);
        self::assertFalse($settings['business_hours']['enabled'], 'Start nach Ende schaltet Bürozeiten ab');
    }

    public function test_rules_without_valid_actions_are_dropped(): void
    {
        $settings = Feuer_Kontaktform_Support_Desk_Settings::sanitize(['rules' => [
            ['trigger' => 'ticket_created', 'actions' => [['type' => 'set_priority', 'value' => 'egal']]],
            ['trigger' => 'unknown', 'actions' => [['type' => 'add_tag', 'value' => 'x']]],
            ['name' => 'Spenden', 'trigger' => 'ticket_created', 'conditions' => [['field' => 'subject', 'operator' => 'contains', 'value' => 'Spende'], ['field' => 'ip', 'operator' => 'contains', 'value' => '1']],
                'actions' => [['type' => 'add_tag', 'value' => 'Spende'], ['type' => 'assign', 'value' => 'abc']]],
        ]]);

        self::assertCount(1, $settings['rules']);
        $rule = $settings['rules'][0];
        self::assertSame('Spenden', $rule['name']);
        self::assertCount(1, $rule['conditions']);
        self::assertSame([['type' => 'add_tag', 'value' => 'Spende']], $rule['actions']);
        self::assertTrue($rule['enabled']);
    }

    public function test_tags_are_normalised(): void
    {
        self::assertSame(
            ['fahrzeug', 'jugend feuerwehr'],
            Feuer_Kontaktform_Support_Desk_Settings::normalize_tags(['  Jugend   Feuerwehr ', 'Fahrzeug!', 'fahrzeug', '<b>'])
        );
    }

    public function test_due_at_without_business_hours_adds_plain_hours(): void
    {
        $settings = Feuer_Kontaktform_Support_Desk_Settings::defaults();
        $due = Feuer_Kontaktform_Support_Desk_Settings::due_at('high', $this->at('2026-12-04 17:30:00'), $settings);

        self::assertSame('2026-12-05 01:30', $due->format('Y-m-d H:i'));
    }

    public function test_due_at_counts_only_business_hours_and_skips_weekend_and_holidays(): void
    {
        $settings = Feuer_Kontaktform_Support_Desk_Settings::sanitize([
            'sla_hours' => ['high' => 8],
            'business_hours' => ['enabled' => true, 'days' => [1, 2, 3, 4, 5], 'start' => '08:00', 'end' => '16:00'],
            'holidays' => ['2026-12-07'],
        ]);

        // Freitag 14:00: 2 Stunden bis Feierabend, Wochenende, Montag Feiertag, Rest 6 Stunden am Dienstag.
        $due = Feuer_Kontaktform_Support_Desk_Settings::due_at('high', $this->at('2026-12-04 14:00:00'), $settings);
        self::assertSame('2026-12-08 14:00', $due->format('Y-m-d H:i'));

        // Eingang nachts: Zählung beginnt um 08:00.
        $due = Feuer_Kontaktform_Support_Desk_Settings::due_at('high', $this->at('2026-12-08 03:00:00'), $settings);
        self::assertSame('2026-12-08 16:00', $due->format('Y-m-d H:i'));
    }

    public function test_sla_of_zero_means_no_due_date(): void
    {
        $settings = Feuer_Kontaktform_Support_Desk_Settings::sanitize(['sla_hours' => ['low' => 0]]);
        self::assertNull(Feuer_Kontaktform_Support_Desk_Settings::due_at('low', $this->at('2026-12-04 10:00:00'), $settings));
    }

    public function test_business_time_check(): void
    {
        $settings = Feuer_Kontaktform_Support_Desk_Settings::sanitize(['business_hours' => ['enabled' => true]]);

        self::assertTrue(Feuer_Kontaktform_Support_Desk_Settings::is_business_time($this->at('2026-12-04 10:00'), $settings));
        self::assertFalse(Feuer_Kontaktform_Support_Desk_Settings::is_business_time($this->at('2026-12-04 16:00'), $settings));
        self::assertFalse(Feuer_Kontaktform_Support_Desk_Settings::is_business_time($this->at('2026-12-05 10:00'), $settings));
        self::assertTrue(Feuer_Kontaktform_Support_Desk_Settings::is_business_time($this->at('2026-12-05 10:00'), Feuer_Kontaktform_Support_Desk_Settings::defaults()));
    }

    public function test_render_replaces_macros(): void
    {
        self::assertSame(
            'Hallo Anna, Nr. 12345678 – Feuerwehr Musterstadt',
            Feuer_Kontaktform_Support_Desk_Settings::render('Hallo {name}, Nr. {ticket_code} – {site_name}', ['sender_name' => 'Anna', 'ticket_code' => '12345678'])
        );
    }
}
