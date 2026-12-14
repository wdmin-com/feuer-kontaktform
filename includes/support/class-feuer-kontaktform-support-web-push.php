<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Standard Web Push (RFC 8030) with VAPID (RFC 8292) and payload encryption
 * (RFC 8291, aes128gcm). Needs only PHP's OpenSSL extension, no libraries.
 *
 * Browsers deliver the message through their own push service (Google, Mozilla,
 * Apple, Microsoft). Delivery is best effort: a closed browser receives the
 * notice when it starts again, as long as the TTL has not run out.
 */
final class Feuer_Kontaktform_Support_Web_Push
{
    /** DER prefix of a P-256 SubjectPublicKeyInfo; the 65-byte public point follows. */
    private const P256_SPKI_PREFIX = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    public static function is_supported(): bool
    {
        return function_exists('openssl_pkey_new') && function_exists('openssl_pkey_derive') && function_exists('hash_hkdf')
            && in_array('aes-128-gcm', openssl_get_cipher_methods(), true);
    }

    public static function b64url_encode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    public static function b64url_decode(string $data): string
    {
        $data = strtr(trim($data), '-_', '+/');
        $decoded = base64_decode($data . str_repeat('=', (4 - strlen($data) % 4) % 4), true);
        return $decoded === false ? '' : $decoded;
    }

    /**
     * New VAPID key pair.
     *
     * @return array{public_key:string,private_pem:string} public_key is base64url of the uncompressed point.
     */
    public static function generate_vapid_keys(): array
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        if ($key === false || ! openssl_pkey_export($key, $pem)) {
            throw new RuntimeException('Der VAPID-Schlüssel konnte nicht erzeugt werden (OpenSSL).');
        }

        return ['public_key' => self::b64url_encode(self::public_point($key)), 'private_pem' => (string) $pem];
    }

    /** 65-byte uncompressed public point (0x04 || X || Y) of an EC key. */
    private static function public_point($key): string
    {
        $details = openssl_pkey_get_details($key);
        $x = str_pad((string) ($details['ec']['x'] ?? ''), 32, "\0", STR_PAD_LEFT);
        $y = str_pad((string) ($details['ec']['y'] ?? ''), 32, "\0", STR_PAD_LEFT);
        return "\x04" . $x . $y;
    }

    private static function public_key_from_point(string $point)
    {
        if (strlen($point) !== 65 || $point[0] !== "\x04") {
            return false;
        }
        $der = hex2bin(self::P256_SPKI_PREFIX) . $point;
        $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
        return openssl_pkey_get_public($pem);
    }

    /**
     * Encrypts a payload for one subscription (RFC 8291, a single aes128gcm record).
     *
     * @param string|null $salt   Only for tests; random otherwise.
     * @param mixed       $sender Only for tests: the sender's EC key; a fresh one otherwise.
     */
    public static function encrypt(string $payload, string $p256dh, string $auth, ?string $salt = null, $sender = null): string
    {
        $ua_public = self::b64url_decode($p256dh);
        $auth_secret = self::b64url_decode($auth);
        $ua_key = self::public_key_from_point($ua_public);
        if ($ua_key === false || strlen($auth_secret) < 16) {
            throw new InvalidArgumentException('Ungültige Schlüssel des Browser-Abos.');
        }

        $sender = $sender ?: openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $as_public = self::public_point($sender);
        $shared = openssl_pkey_derive($ua_key, $sender, 32);
        if ($shared === false || strlen($shared) !== 32) {
            throw new RuntimeException('Schlüsselaustausch (ECDH) fehlgeschlagen.');
        }

        $ikm = hash_hkdf('sha256', $shared, 32, "WebPush: info\0" . $ua_public . $as_public, $auth_secret);
        $salt ??= random_bytes(16);
        $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);

        $tag = '';
        $cipher = openssl_encrypt($payload . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
        if ($cipher === false) {
            throw new RuntimeException('Verschlüsselung fehlgeschlagen.');
        }

        return $salt . pack('N', 4096) . chr(65) . $as_public . $cipher . $tag;
    }

    /** VAPID token (ES256 JWT) for the push service that hosts the endpoint. */
    public static function vapid_jwt(string $endpoint, string $private_pem, string $subject, int $now): string
    {
        $parts = wp_parse_url($endpoint);
        $audience = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $header = self::b64url_encode((string) wp_json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
        $claims = self::b64url_encode((string) wp_json_encode(['aud' => $audience, 'exp' => $now + 12 * HOUR_IN_SECONDS, 'sub' => $subject]));
        $input = $header . '.' . $claims;

        $key = openssl_pkey_get_private($private_pem);
        if ($key === false || ! openssl_sign($input, $der, $key, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('VAPID-Signatur fehlgeschlagen.');
        }

        return $input . '.' . self::b64url_encode(self::der_to_raw_signature((string) $der));
    }

    /** OpenSSL returns ECDSA signatures as DER; JWT needs the 64-byte r||s form. */
    public static function der_to_raw_signature(string $der): string
    {
        $offset = 2;
        if (ord($der[1]) & 0x80) {
            $offset += ord($der[1]) & 0x7f;
        }
        $out = '';
        for ($i = 0; $i < 2; $i++) {
            $length = ord($der[$offset + 1]);
            $int = substr($der, $offset + 2, $length);
            $out .= str_pad(ltrim($int, "\0"), 32, "\0", STR_PAD_LEFT);
            $offset += 2 + $length;
        }
        return $out;
    }

    /**
     * Sends one notification.
     *
     * @param array{endpoint:string,p256dh:string,auth:string} $subscription
     * @param array{public_key:string,private_pem:string}      $vapid
     * @return int HTTP status of the push service (0 on network errors). 404/410 mean the subscription is gone.
     */
    public static function send(array $subscription, array $payload, array $vapid, string $subject): int
    {
        $endpoint = (string) ($subscription['endpoint'] ?? '');
        if (! self::is_valid_endpoint($endpoint)) {
            return 410;
        }
        $body = self::encrypt((string) wp_json_encode($payload), (string) $subscription['p256dh'], (string) $subscription['auth']);
        $jwt = self::vapid_jwt($endpoint, (string) $vapid['private_pem'], $subject, time());

        $response = wp_remote_post($endpoint, [
            'timeout' => 10,
            'headers' => [
                'Authorization' => 'vapid t=' . $jwt . ', k=' . (string) $vapid['public_key'],
                'Content-Encoding' => 'aes128gcm',
                'Content-Type' => 'application/octet-stream',
                'TTL' => (string) DAY_IN_SECONDS,
                'Urgency' => 'normal',
            ],
            'body' => $body,
        ]);

        return is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
    }

    /** Only https endpoints; push services never use other schemes. */
    public static function is_valid_endpoint(string $endpoint): bool
    {
        $parts = wp_parse_url($endpoint);
        return is_array($parts) && ($parts['scheme'] ?? '') === 'https' && ! empty($parts['host']) && strlen($endpoint) <= 1000;
    }
}
