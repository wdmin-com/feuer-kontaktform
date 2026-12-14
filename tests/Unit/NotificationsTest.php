<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class NotificationsTest extends TestCase
{
    public function test_recipients_per_event(): void
    {
        $assigned = ['assigned_user_id' => 8];
        $unassigned = ['assigned_user_id' => 0];

        self::assertSame([3, 8], Feuer_Kontaktform_Support_Notifications::recipients('new_ticket', $unassigned, 0, [8, 3, 3], [5]));
        self::assertSame([8], Feuer_Kontaktform_Support_Notifications::recipients('assigned', $assigned, 7, [], [5]));
        self::assertSame([], Feuer_Kontaktform_Support_Notifications::recipients('assigned', $assigned, 8, [], [5]), 'Wer sich selbst zuweist, bekommt keine Nachricht');
        self::assertSame([8], Feuer_Kontaktform_Support_Notifications::recipients('customer_reply', $assigned, 0, [], [5]));
        self::assertSame([5, 6], Feuer_Kontaktform_Support_Notifications::recipients('overdue', $unassigned, 0, [], [6, 5, 0]));
        self::assertSame([], Feuer_Kontaktform_Support_Notifications::recipients('unbekannt', $assigned, 0, [1], [1]));
    }

    public function test_preferences_are_sanitised_with_defaults(): void
    {
        $prefs = Feuer_Kontaktform_Support_Notifications::sanitize_prefs([
            'channels' => ['email' => ['new_ticket', 'hack'], 'webpush' => 'kaputt', 'whatsapp' => ['new_ticket']],
            'signal_phone' => '0049 170 1234567',
        ]);

        self::assertSame(['new_ticket'], $prefs['channels']['email']);
        self::assertSame([], $prefs['channels']['webpush']);
        self::assertSame(['customer_reply', 'assigned', 'overdue'], $prefs['channels']['telegram'], 'Nicht gesendete Kanäle behalten die Vorgabe');
        self::assertArrayNotHasKey('whatsapp', $prefs['channels']);
        self::assertSame('+491701234567', $prefs['signal_phone']);
        self::assertTrue(Feuer_Kontaktform_Support_Notifications::wants($prefs, 'email', 'new_ticket'));
        self::assertFalse(Feuer_Kontaktform_Support_Notifications::wants($prefs, 'signal', 'assigned'));
    }

    public function test_message_has_no_personal_data(): void
    {
        $message = Feuer_Kontaktform_Support_Notifications::build_message('customer_reply', [
            'ticket_code' => '12345678', 'subject' => 'Brandschutzerziehung', 'department_name' => 'Jugend',
            'sender_email' => 'anna@example.org', 'sender_name' => 'Anna', 'message' => 'Geheim',
        ]);
        self::assertSame('Neue Antwort zu #12345678', $message['title']);
        self::assertSame('Brandschutzerziehung · Jugend', $message['body']);
        self::assertStringNotContainsString('anna', strtolower(implode(' ', $message)));
    }

    public function test_push_subscriptions_are_validated_and_deduplicated(): void
    {
        $key = Feuer_Kontaktform_Support_Web_Push::b64url_encode("\x04" . str_repeat('a', 64));
        $auth = Feuer_Kontaktform_Support_Web_Push::b64url_encode(str_repeat('b', 16));
        $sub = ['endpoint' => 'https://push.example/abc', 'keys' => ['p256dh' => $key, 'auth' => $auth]];

        self::assertTrue(Feuer_Kontaktform_Support_Notifications::add_push_subscription(7, $sub, 'Firefox'));
        self::assertTrue(Feuer_Kontaktform_Support_Notifications::add_push_subscription(7, $sub, 'Firefox neu'));
        self::assertFalse(Feuer_Kontaktform_Support_Notifications::add_push_subscription(7, ['endpoint' => 'http://unsicher/x'] + $sub, 'x'));
        self::assertFalse(Feuer_Kontaktform_Support_Notifications::add_push_subscription(7, ['endpoint' => 'https://push.example/y', 'keys' => ['p256dh' => 'kurz', 'auth' => $auth]], 'x'));

        $list = Feuer_Kontaktform_Support_Notifications::get_push_subscriptions(7);
        self::assertCount(1, $list);
        self::assertSame('Firefox neu', $list[0]['label']);

        Feuer_Kontaktform_Support_Notifications::remove_push_subscription(7, 'https://push.example/abc');
        self::assertSame([], Feuer_Kontaktform_Support_Notifications::get_push_subscriptions(7));
    }

    public function test_signal_needs_confirmed_risk(): void
    {
        $saved = Feuer_Kontaktform_Support_Notifications::save_channels(['signal' => ['enabled' => true, 'api_url' => 'http://127.0.0.1:8080', 'sender' => '+4915112345678']]);
        self::assertFalse($saved['signal']['enabled'], 'Ohne Bestätigung des Risikos bleibt Signal aus');

        $saved = Feuer_Kontaktform_Support_Notifications::save_channels(['signal' => ['enabled' => true, 'accepted_risk' => true, 'api_url' => 'http://127.0.0.1:8080', 'sender' => '+4915112345678']]);
        self::assertTrue(Feuer_Kontaktform_Support_Signal::is_ready($saved['signal']));
        self::assertTrue(Feuer_Kontaktform_Support_Notifications::public_channels()['signal']['enabled']);
    }

    public function test_enabling_web_push_creates_keys_once_and_hides_private_key(): void
    {
        $first = Feuer_Kontaktform_Support_Notifications::save_channels(['webpush' => ['enabled' => true]]);
        self::assertSame(65, strlen(Feuer_Kontaktform_Support_Web_Push::b64url_decode($first['webpush']['public_key'])));
        $second = Feuer_Kontaktform_Support_Notifications::save_channels(['webpush' => ['enabled' => true]]);
        self::assertSame($first['webpush']['public_key'], $second['webpush']['public_key']);

        $public = Feuer_Kontaktform_Support_Notifications::public_channels();
        self::assertArrayNotHasKey('private_pem', $public['webpush']);
        self::assertStringNotContainsString('PRIVATE', json_encode($public));
    }

    public function test_signal_phone_normalisation(): void
    {
        self::assertSame('+4915112345678', Feuer_Kontaktform_Support_Signal::normalize_phone('+49 151 1234-5678'));
        self::assertSame('', Feuer_Kontaktform_Support_Signal::normalize_phone('0151 12345678'), 'Ohne Ländervorwahl ungültig');
        self::assertSame('', Feuer_Kontaktform_Support_Signal::normalize_phone('+49'));
    }
}
