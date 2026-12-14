<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class MimeMessageTest extends TestCase
{
    private function crlf(string $text): string
    {
        return str_replace("\n", "\r\n", $text);
    }

    public function test_simple_plain_message_with_encoded_headers(): void
    {
        $mail = Feuer_Kontaktform_Support_Mime_Message::parse($this->crlf(<<<'MAIL'
From: =?UTF-8?Q?J=C3=BCrgen_M=C3=BCller?= <Juergen@Example.org>
To: "Feuerwehr, Anfragen" <anfrage+fkt-12345678-0123456789abcdef@feuerwehr.de>, info@feuerwehr.de
Cc: kasse@feuerwehr.de
Subject: =?ISO-8859-1?Q?Re:_[Anfrage_Nr._12345678]_Gr=FC=DFe?=
 aus der Wache
Message-ID: <abc.123@mail.example.org>
In-Reply-To: <first@example.org>
References: <root@example.org> <first@example.org>
Content-Type: text/plain; charset=utf-8
Content-Transfer-Encoding: quoted-printable

Hallo Feuerwehr,=0Avielen Dank f=C3=BCr die Antwort.
MAIL));

        self::assertSame(['email' => 'juergen@example.org', 'name' => 'Jürgen Müller'], $mail->from());
        self::assertSame('Re: [Anfrage Nr. 12345678] Grüße aus der Wache', $mail->subject());
        self::assertSame('<abc.123@mail.example.org>', $mail->message_id());
        self::assertSame(['<first@example.org>', '<root@example.org>'], $mail->referenced_ids());
        self::assertSame(['anfrage+fkt-12345678-0123456789abcdef@feuerwehr.de', 'info@feuerwehr.de', 'kasse@feuerwehr.de'], $mail->recipient_emails());
        self::assertSame("Hallo Feuerwehr,\nvielen Dank für die Antwort.", $mail->text_body());
        self::assertFalse($mail->is_automated());
    }

    public function test_multipart_alternative_with_attachment_and_rfc2231_filename(): void
    {
        $pdf = base64_encode('%PDF-1.4 test');
        $mail = Feuer_Kontaktform_Support_Mime_Message::parse($this->crlf(<<<MAIL
From: anna@example.org
To: anfrage@feuerwehr.de
Subject: Plan
Content-Type: multipart/mixed; boundary="outer"

--outer
Content-Type: multipart/alternative; boundary=inner

--inner
Content-Type: text/plain; charset=windows-1252
Content-Transfer-Encoding: 8bit

Gr\xFC\xDFe
--inner
Content-Type: text/html; charset=utf-8

<p>Grüße</p>
--inner--
--outer
Content-Type: application/pdf
Content-Disposition: attachment; filename*=UTF-8''Einsatzplan%20M%C3%A4rz.pdf
Content-Transfer-Encoding: base64

{$pdf}
--outer
Content-Type: image/png; name="logo.png"
Content-Disposition: inline
Content-Transfer-Encoding: base64

iVBORw0KGgo=
--outer--
MAIL));

        self::assertSame('Grüße', $mail->text_body());
        self::assertSame('<p>Grüße</p>', $mail->html_body());
        $attachments = $mail->attachments();
        self::assertCount(2, $attachments);
        self::assertSame('Einsatzplan März.pdf', $attachments[0]['name']);
        self::assertSame('application/pdf', $attachments[0]['mime_type']);
        self::assertSame('%PDF-1.4 test', $attachments[0]['content']);
        self::assertFalse($attachments[0]['inline']);
        self::assertSame('logo.png', $attachments[1]['name']);
        self::assertTrue($attachments[1]['inline']);
    }

    public function test_html_only_message_is_converted_to_text(): void
    {
        $mail = Feuer_Kontaktform_Support_Mime_Message::parse($this->crlf(<<<'MAIL'
From: a@example.org
Content-Type: text/html; charset=utf-8

<html><head><style>p{color:red}</style></head><body><p>Erste&nbsp;Zeile</p><p>Zweite<br>Dritte &amp; mehr</p><script>alert(1)</script></body></html>
MAIL));

        self::assertSame("Erste Zeile\nZweite\nDritte & mehr", $mail->text_body());
    }

    public function test_automated_messages_are_detected(): void
    {
        foreach ([
            "Auto-Submitted: auto-replied\n",
            "Precedence: bulk\n",
            "X-Autoreply: yes\n",
            "Content-Type: multipart/report; report-type=delivery-status; boundary=x\n",
        ] as $header) {
            $mail = Feuer_Kontaktform_Support_Mime_Message::parse("From: a@example.org\n" . $header . "\nText");
            self::assertTrue($mail->is_automated(), $header);
        }
        self::assertFalse(Feuer_Kontaktform_Support_Mime_Message::parse("From: a@example.org\nAuto-Submitted: no\n\nText")->is_automated());
    }

    public function test_message_id_cleaning_keeps_angle_brackets(): void
    {
        self::assertSame('<CAF+x=1@mail.gmail.com>', Feuer_Kontaktform_Support_Mime_Message::clean_message_id(" <CAF+x=1@mail.gmail.com>\r\n"));
    }

    public function test_invalid_addresses_are_skipped(): void
    {
        $mail = Feuer_Kontaktform_Support_Mime_Message::parse("From: kaputt\nTo: Undisclosed recipients:;\n\nText");
        self::assertSame(['email' => '', 'name' => ''], $mail->from());
        self::assertSame([], $mail->recipient_emails());
    }
}
