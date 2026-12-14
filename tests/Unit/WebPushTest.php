<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** Checks the RFC 8291 encryption by decrypting with the receiver's key, as a browser would. */
final class WebPushTest extends TestCase
{
    private static function point($key): string
    {
        $d = openssl_pkey_get_details($key);
        return "\x04" . str_pad($d['ec']['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['ec']['y'], 32, "\0", STR_PAD_LEFT);
    }

    public function test_payload_decrypts_on_the_receiver_side(): void
    {
        $receiver = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $ua_public = self::point($receiver);
        $auth = random_bytes(16);
        $payload = '{"title":"Neue Anfrage #12345678","body":"Übung"}';

        $body = Feuer_Kontaktform_Support_Web_Push::encrypt($payload, Feuer_Kontaktform_Support_Web_Push::b64url_encode($ua_public), Feuer_Kontaktform_Support_Web_Push::b64url_encode($auth));

        $salt = substr($body, 0, 16);
        self::assertSame(4096, unpack('N', substr($body, 16, 4))[1]);
        self::assertSame(65, ord($body[20]));
        $as_public = substr($body, 21, 65);
        $cipher = substr($body, 86, -16);
        $tag = substr($body, -16);

        $as_pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode(hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $as_public), 64, "\n") . "-----END PUBLIC KEY-----\n";
        $shared = openssl_pkey_derive(openssl_pkey_get_public($as_pem), $receiver, 32);
        $ikm = hash_hkdf('sha256', $shared, 32, "WebPush: info\0" . $ua_public . $as_public, $auth);
        $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
        $plain = openssl_decrypt($cipher, 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);

        self::assertSame($payload . "\x02", $plain);
    }

    public function test_vapid_token_is_a_valid_es256_jwt(): void
    {
        $keys = Feuer_Kontaktform_Support_Web_Push::generate_vapid_keys();
        $jwt = Feuer_Kontaktform_Support_Web_Push::vapid_jwt('https://updates.push.services.mozilla.com/wpush/v2/abc', $keys['private_pem'], 'mailto:admin@example.org', 1000);
        [$header, $claims, $signature] = explode('.', $jwt);

        $decoded = json_decode(Feuer_Kontaktform_Support_Web_Push::b64url_decode($claims), true);
        self::assertSame('https://updates.push.services.mozilla.com', $decoded['aud']);
        self::assertSame(1000 + 12 * 3600, $decoded['exp']);

        $raw = Feuer_Kontaktform_Support_Web_Push::b64url_decode($signature);
        self::assertSame(64, strlen($raw));
        $der = self::raw_to_der($raw);
        $public = openssl_pkey_get_details(openssl_pkey_get_private($keys['private_pem']))['key'];
        self::assertSame(1, openssl_verify($header . '.' . $claims, $der, $public, OPENSSL_ALGO_SHA256));
    }

    private static function raw_to_der(string $raw): string
    {
        $int = static function (string $v): string {
            $v = ltrim($v, "\0");
            if ($v === '' || ord($v[0]) & 0x80) {
                $v = "\0" . $v;
            }
            return "\x02" . chr(strlen($v)) . $v;
        };
        $seq = $int(substr($raw, 0, 32)) . $int(substr($raw, 32));
        return "\x30" . chr(strlen($seq)) . $seq;
    }

    public function test_only_https_endpoints(): void
    {
        self::assertTrue(Feuer_Kontaktform_Support_Web_Push::is_valid_endpoint('https://fcm.googleapis.com/fcm/send/x'));
        self::assertFalse(Feuer_Kontaktform_Support_Web_Push::is_valid_endpoint('http://fcm.googleapis.com/fcm/send/x'));
        self::assertFalse(Feuer_Kontaktform_Support_Web_Push::is_valid_endpoint('file:///etc/passwd'));
    }
}
