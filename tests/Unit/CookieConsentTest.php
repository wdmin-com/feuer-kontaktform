<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class CookieConsentTest extends TestCase
{
    protected function setUp(): void
    {
        feuer_test_reset();
    }

    private function cookie_url(string $url): void
    {
        $GLOBALS['feuer_test']['filters']['feuer_cookie_privacy_url'] = static fn () => $url;
    }

    public function test_only_new_installs_take_the_link_from_feuer_cookie(): void
    {
        self::assertSame(1, Feuer_Kontaktform_Support_DB::initial_settings('')['privacy_url_from_cookie']);
        self::assertSame(0, Feuer_Kontaktform_Support_DB::initial_settings('3.10.0')['privacy_url_from_cookie']);
        self::assertSame(0, Feuer_Kontaktform_Support_DB::default_settings()['privacy_url_from_cookie']);
    }

    public function test_privacy_url_prefers_feuer_cookie_only_when_switched_on(): void
    {
        $this->cookie_url('https://example.org/cookie-datenschutz/');
        $own = ['privacy_url' => 'https://example.org/datenschutz/'];

        self::assertSame('https://example.org/datenschutz/', Feuer_Kontaktform_Support_DB::privacy_url($own));
        self::assertSame(
            'https://example.org/cookie-datenschutz/',
            Feuer_Kontaktform_Support_DB::privacy_url($own + ['privacy_url_from_cookie' => 1])
        );
    }

    public function test_privacy_url_falls_back_without_usable_cookie_link(): void
    {
        $settings = ['privacy_url' => 'https://example.org/datenschutz/', 'privacy_url_from_cookie' => 1];
        self::assertSame('https://example.org/datenschutz/', Feuer_Kontaktform_Support_DB::privacy_url($settings));

        $this->cookie_url('javascript:alert(1)');
        self::assertSame('https://example.org/datenschutz/', Feuer_Kontaktform_Support_DB::privacy_url($settings));
    }

    public function test_external_captcha_needs_a_site_key_and_prefers_turnstile(): void
    {
        self::assertSame([], Feuer_Kontaktform_Support_Frontend::external_captcha([]));
        self::assertSame([], Feuer_Kontaktform_Support_Frontend::external_captcha(['turnstile_enabled' => 1, 'turnstile_site_key' => '']));

        $both = ['turnstile_enabled' => 1, 'turnstile_site_key' => 'a', 'recaptcha_enabled' => 1, 'recaptcha_site_key' => 'b'];
        self::assertSame('cloudflare-turnstile', Feuer_Kontaktform_Support_Frontend::external_captcha($both)['resource']);

        unset($both['turnstile_enabled']);
        self::assertSame('google-recaptcha', Feuer_Kontaktform_Support_Frontend::external_captcha($both)['resource']);
    }
}
