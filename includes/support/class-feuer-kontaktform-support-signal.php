<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Optional Signal adapter. Signal has no official interface for programs, so
 * this talks to a self-hosted signal-cli REST server
 * (https://github.com/bbernhard/signal-cli-rest-api, endpoint POST /v2/send).
 *
 * Risk: this is unofficial software. Signal can block the sending number at
 * any time. Off by default; the admin must confirm the risk to switch it on.
 */
final class Feuer_Kontaktform_Support_Signal
{
    public const RISK_TEXT = 'Signal bietet keine offizielle Schnittstelle. Der Versand läuft über das inoffizielle Programm signal-cli auf einem eigenen Server. Signal kann die Absendernummer jederzeit sperren. Verwenden Sie eine eigene Nummer nur für Benachrichtigungen, nie Ihre private Nummer.';

    /** E.164: plus sign and 8 to 15 digits. */
    public static function normalize_phone(string $phone): string
    {
        $digits = preg_replace('/[^\d+]/', '', $phone) ?? '';
        if (str_starts_with($digits, '00')) {
            $digits = '+' . substr($digits, 2);
        }
        return preg_match('/^\+[1-9]\d{7,14}$/', $digits) ? $digits : '';
    }

    public static function is_valid_api_url(string $url): bool
    {
        $parts = wp_parse_url($url);
        return is_array($parts) && in_array($parts['scheme'] ?? '', ['http', 'https'], true) && ! empty($parts['host']);
    }

    /** @param array{enabled?:bool,api_url?:string,sender?:string,accepted_risk?:bool} $config */
    public static function is_ready(array $config): bool
    {
        return ! empty($config['enabled']) && ! empty($config['accepted_risk'])
            && self::is_valid_api_url((string) ($config['api_url'] ?? ''))
            && self::normalize_phone((string) ($config['sender'] ?? '')) !== '';
    }

    /** @return array{success:bool,message:string} */
    public static function send(array $config, string $recipient, string $text): array
    {
        $recipient = self::normalize_phone($recipient);
        if (! self::is_ready($config) || $recipient === '') {
            return ['success' => false, 'message' => 'Signal ist nicht eingerichtet oder die Telefonnummer ist ungültig.'];
        }

        $response = wp_remote_post(rtrim((string) $config['api_url'], '/') . '/v2/send', [
            'timeout' => 10,
            'headers' => ['Content-Type' => 'application/json'],
            'body' => (string) wp_json_encode([
                'message' => $text,
                'number' => self::normalize_phone((string) $config['sender']),
                'recipients' => [$recipient],
            ]),
        ]);
        if (is_wp_error($response)) {
            return ['success' => false, 'message' => $response->get_error_message()];
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code < 200 || $code >= 300) {
            return ['success' => false, 'message' => 'Der Signal-Server antwortete mit HTTP ' . $code . '.'];
        }

        return ['success' => true, 'message' => 'Gesendet.'];
    }
}
