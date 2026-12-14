<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Minimal RFC 5322 / MIME parser for incoming ticket mail.
 *
 * Reads a raw message as fetched over IMAP and offers decoded headers,
 * addresses, the readable text body (plain text preferred, HTML converted)
 * and attachments. No PHP extension besides iconv/mbstring is required.
 */
final class Feuer_Kontaktform_Support_Mime_Message
{
    /** @var array<string,string[]> Lower-case header name => raw (unfolded) values. */
    private array $headers = [];
    private string $raw_headers = '';
    private string $text = '';
    private string $html = '';
    /** @var array<int,array{name:string,mime_type:string,content:string,inline:bool}> */
    private array $attachments = [];

    public static function parse(string $raw): self
    {
        $message = new self();
        $raw = str_replace("\r\n", "\n", $raw);
        [$message->raw_headers, $body] = self::split_head_body($raw);
        $message->headers = self::parse_headers($message->raw_headers);
        $message->walk($message->headers, $body, 0);

        return $message;
    }

    public function raw_headers(): string
    {
        return $this->raw_headers;
    }

    /** First value of a header, RFC 2047-decoded. */
    public function header(string $name): string
    {
        $values = $this->headers[strtolower($name)] ?? [];
        return $values === [] ? '' : self::decode_words($values[0]);
    }

    public function has_header(string $name): bool
    {
        return isset($this->headers[strtolower($name)]);
    }

    public function subject(): string
    {
        return trim($this->header('subject'));
    }

    public function message_id(): string
    {
        $ids = self::extract_message_ids($this->header('message-id'));
        return $ids[0] ?? '';
    }

    /** Message-IDs from In-Reply-To and References, newest first. */
    public function referenced_ids(): array
    {
        $ids = array_merge(
            self::extract_message_ids($this->header('in-reply-to')),
            array_reverse(self::extract_message_ids($this->header('references')))
        );
        return array_slice(array_values(array_unique($ids)), 0, 20);
    }

    /** @return array<int,array{email:string,name:string}> */
    public function addresses(string $header): array
    {
        $out = [];
        foreach ($this->headers[strtolower($header)] ?? [] as $value) {
            foreach (self::parse_address_list($value) as $address) {
                $out[] = $address;
            }
        }
        return $out;
    }

    public function from(): array
    {
        return $this->addresses('from')[0] ?? ['email' => '', 'name' => ''];
    }

    /** All addresses from To, Cc and Delivered-To / X-Original-To, lower-case and unique. */
    public function recipient_emails(): array
    {
        $emails = [];
        foreach (['to', 'cc', 'delivered-to', 'x-original-to'] as $header) {
            foreach ($this->addresses($header) as $address) {
                $emails[] = strtolower($address['email']);
            }
        }
        return array_values(array_unique(array_filter($emails)));
    }

    /** Readable body: the plain-text part, or the HTML part converted to text. */
    public function text_body(): string
    {
        if (trim($this->text) !== '') {
            return trim($this->text);
        }
        return $this->html !== '' ? self::html_to_text($this->html) : '';
    }

    public function html_body(): string
    {
        return $this->html;
    }

    /** @return array<int,array{name:string,mime_type:string,content:string,inline:bool}> */
    public function attachments(): array
    {
        return $this->attachments;
    }

    /** Auto replies, bounces and bulk mail (RFC 3834 and common vendor headers). */
    public function is_automated(): bool
    {
        $auto = strtolower(trim($this->header('auto-submitted')));
        if ($auto !== '' && $auto !== 'no') {
            return true;
        }
        if (preg_match('/^(bulk|junk|list)$/i', trim($this->header('precedence')))) {
            return true;
        }
        foreach (['x-autoreply', 'x-autorespond', 'x-auto-response-suppress'] as $header) {
            if ($this->has_header($header)) {
                return true;
            }
        }
        $type = strtolower($this->header('content-type'));
        return str_contains($type, 'multipart/report') || str_contains($type, 'message/delivery-status');
    }

    private function walk(array $headers, string $body, int $depth): void
    {
        if ($depth > 10) {
            return;
        }
        [$type, $params] = self::parse_header_params($headers['content-type'][0] ?? 'text/plain');
        $type = strtolower($type !== '' ? $type : 'text/plain');
        [$disposition, $dparams] = self::parse_header_params($headers['content-disposition'][0] ?? '');
        $disposition = strtolower($disposition);
        $filename = self::param_value($dparams, 'filename') ?: self::param_value($params, 'name');

        if (str_starts_with($type, 'multipart/')) {
            $boundary = self::param_value($params, 'boundary');
            if ($boundary === '') {
                return;
            }
            foreach (self::split_multipart($body, $boundary) as $part) {
                [$part_head, $part_body] = self::split_head_body($part);
                $this->walk(self::parse_headers($part_head), $part_body, $depth + 1);
            }
            return;
        }

        $encoding = strtolower(trim($headers['content-transfer-encoding'][0] ?? ''));
        $content = self::decode_transfer($body, $encoding);
        $is_attachment = $disposition === 'attachment' || ($filename !== '' && ! in_array($type, ['text/plain', 'text/html'], true));

        if (! $is_attachment && $type === 'text/plain' && $this->text === '') {
            $this->text = self::to_utf8($content, self::param_value($params, 'charset'));
            return;
        }
        if (! $is_attachment && $type === 'text/html' && $this->html === '') {
            $this->html = self::to_utf8($content, self::param_value($params, 'charset'));
            return;
        }
        if ($type === 'message/rfc822' && $filename === '') {
            $filename = 'weitergeleitete-nachricht.eml';
        }
        if ($filename === '' && ($disposition === 'inline' || $is_attachment || ! str_starts_with($type, 'text/'))) {
            $filename = 'anhang-' . (count($this->attachments) + 1) . self::extension_for($type);
        }
        if ($filename !== '' && $content !== '') {
            $this->attachments[] = [
                'name' => $filename,
                'mime_type' => $type,
                'content' => $content,
                'inline' => $disposition === 'inline',
            ];
        }
    }

    /** @return array{0:string,1:string} */
    private static function split_head_body(string $raw): array
    {
        $raw = ltrim($raw, "\n");
        $pos = strpos($raw, "\n\n");
        if ($pos === false) {
            return [$raw, ''];
        }
        return [substr($raw, 0, $pos), substr($raw, $pos + 2)];
    }

    /** @return array<string,string[]> */
    private static function parse_headers(string $head): array
    {
        $headers = [];
        $unfolded = preg_replace("/\n[ \t]+/", ' ', $head) ?? $head;
        foreach (explode("\n", $unfolded) as $line) {
            $colon = strpos($line, ':');
            if ($colon === false || $colon === 0) {
                continue;
            }
            $name = strtolower(trim(substr($line, 0, $colon)));
            $headers[$name][] = trim(substr($line, $colon + 1));
        }
        return $headers;
    }

    /** @return string[] */
    private static function split_multipart(string $body, string $boundary): array
    {
        $parts = [];
        $delimiter = '--' . $boundary;
        $lines = explode("\n", $body);
        $current = null;
        foreach ($lines as $line) {
            $trimmed = rtrim($line, "\r \t");
            if ($trimmed === $delimiter . '--') {
                if ($current !== null) {
                    $parts[] = implode("\n", $current);
                }
                $current = null;
                break;
            }
            if ($trimmed === $delimiter) {
                if ($current !== null) {
                    $parts[] = implode("\n", $current);
                }
                $current = [];
                continue;
            }
            if ($current !== null) {
                $current[] = $line;
            }
        }
        if ($current !== null && $current !== []) {
            $parts[] = implode("\n", $current);
        }
        return array_slice($parts, 0, 100);
    }

    /**
     * Splits "type/sub; a=b; c*=utf-8''x" into the value and its parameters
     * (RFC 2231 continuations and charsets supported).
     *
     * @return array{0:string,1:array<string,string>}
     */
    private static function parse_header_params(string $value): array
    {
        $segments = [];
        $buffer = '';
        $quoted = false;
        $length = strlen($value);
        for ($i = 0; $i < $length; $i++) {
            $char = $value[$i];
            if ($char === '"' && ($i === 0 || $value[$i - 1] !== '\\')) {
                $quoted = ! $quoted;
            }
            if ($char === ';' && ! $quoted) {
                $segments[] = $buffer;
                $buffer = '';
                continue;
            }
            $buffer .= $char;
        }
        $segments[] = $buffer;

        $main = trim((string) array_shift($segments));
        $params = [];
        $extended = [];
        foreach ($segments as $segment) {
            $eq = strpos($segment, '=');
            if ($eq === false) {
                continue;
            }
            $key = strtolower(trim(substr($segment, 0, $eq)));
            $val = trim(substr($segment, $eq + 1));
            if (strlen($val) >= 2 && $val[0] === '"' && substr($val, -1) === '"') {
                $val = stripcslashes(substr($val, 1, -1));
            }
            if (preg_match('/^([a-z0-9_.-]+)\*(\d+)?(\*)?$/', $key, $m)) {
                $extended[$m[1]][(int) ($m[2] ?? 0)] = [$val, isset($m[3]) || ! isset($m[2])];
                continue;
            }
            $params[$key] = $val;
        }
        foreach ($extended as $key => $pieces) {
            ksort($pieces);
            $joined = '';
            $charset = '';
            foreach ($pieces as $index => [$piece, $encoded]) {
                if ($encoded) {
                    if ($index === 0 && preg_match("/^([^']*)'[^']*'(.*)$/s", $piece, $m)) {
                        $charset = $m[1];
                        $piece = $m[2];
                    }
                    $piece = rawurldecode($piece);
                }
                $joined .= $piece;
            }
            $params[$key] = self::to_utf8($joined, $charset);
        }

        return [$main, $params];
    }

    private static function param_value(array $params, string $name): string
    {
        $value = (string) ($params[$name] ?? '');
        return $value === '' ? '' : self::decode_words($value);
    }

    private static function decode_transfer(string $body, string $encoding): string
    {
        if ($encoding === 'base64') {
            return (string) base64_decode((string) preg_replace('/[^A-Za-z0-9+\/=]/', '', $body));
        }
        if ($encoding === 'quoted-printable') {
            return quoted_printable_decode(str_replace("\n", "\r\n", $body));
        }
        return $body;
    }

    public static function to_utf8(string $value, string $charset): string
    {
        $charset = strtoupper(trim($charset, " \"'"));
        if ($charset === '' || $charset === 'UTF-8' || $charset === 'UTF8' || $charset === 'US-ASCII') {
            return self::fix_utf8($value);
        }
        if ($charset === 'ISO-8859-1' || $charset === 'LATIN1') {
            $charset = 'WINDOWS-1252';
        }
        $converted = function_exists('iconv') ? @iconv($charset, 'UTF-8//IGNORE', $value) : false;
        if (! is_string($converted) && function_exists('mb_convert_encoding')) {
            try {
                $converted = mb_convert_encoding($value, 'UTF-8', $charset);
            } catch (Throwable $e) {
                $converted = false;
            }
        }
        return is_string($converted) ? $converted : self::fix_utf8($value);
    }

    private static function fix_utf8(string $value): string
    {
        if ($value === '' || preg_match('//u', $value)) {
            return $value;
        }
        $converted = function_exists('mb_convert_encoding') ? mb_convert_encoding($value, 'UTF-8', 'WINDOWS-1252') : false;
        return is_string($converted) ? $converted : $value;
    }

    /** Decodes RFC 2047 encoded words (=?charset?B|Q?...?=). */
    public static function decode_words(string $value): string
    {
        if (! str_contains($value, '=?')) {
            return self::fix_utf8($value);
        }
        // Whitespace between two encoded words is not displayed.
        $value = (string) preg_replace('/(\?=)\s+(=\?)/', '$1$2', $value);
        return (string) preg_replace_callback(
            '/=\?([^?]+)\?([BbQq])\?([^?]*)\?=/',
            static function (array $m): string {
                $charset = (string) preg_replace('/\*.*$/', '', $m[1]);
                $text = strtoupper($m[2]) === 'B'
                    ? (string) base64_decode($m[3])
                    : quoted_printable_decode(str_replace('_', ' ', $m[3]));
                return self::to_utf8($text, $charset);
            },
            $value
        );
    }

    /** @return array<int,array{email:string,name:string}> */
    private static function parse_address_list(string $value): array
    {
        $out = [];
        $buffer = '';
        $quoted = false;
        $angle = 0;
        $length = strlen($value);
        for ($i = 0; $i < $length; $i++) {
            $char = $value[$i];
            if ($char === '"' && ($i === 0 || $value[$i - 1] !== '\\')) {
                $quoted = ! $quoted;
            } elseif (! $quoted && $char === '<') {
                $angle++;
            } elseif (! $quoted && $char === '>') {
                $angle = max(0, $angle - 1);
            }
            if ($char === ',' && ! $quoted && $angle === 0) {
                $out[] = $buffer;
                $buffer = '';
                continue;
            }
            $buffer .= $char;
        }
        $out[] = $buffer;

        $addresses = [];
        foreach ($out as $item) {
            $item = trim($item);
            if ($item === '') {
                continue;
            }
            if (preg_match('/^(.*)<([^>]+)>\s*$/s', $item, $m)) {
                $name = trim($m[1], " \t\"");
                $email = trim($m[2]);
            } else {
                $name = '';
                $email = trim((string) preg_replace('/\(.*\)/', '', $item));
            }
            $email = strtolower($email);
            if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                continue;
            }
            $addresses[] = ['email' => $email, 'name' => trim(self::decode_words(stripcslashes($name)))];
        }
        return $addresses;
    }

    /** @return string[] */
    private static function extract_message_ids(string $value): array
    {
        preg_match_all('/<([^<>\s]+)>/', $value, $m);
        return array_map(static fn (string $id): string => '<' . $id . '>', $m[1] ?? []);
    }

    /**
     * Normalises a Message-ID or other external message reference for storage.
     * (sanitize_text_field() would strip "<id@host>" as if it were an HTML tag.)
     */
    public static function clean_message_id(string $id): string
    {
        $id = trim((string) preg_replace('/[^\x21-\x7e]/', '', $id));
        return substr($id, 0, 255);
    }

    public static function html_to_text(string $html): string
    {
        $html = (string) preg_replace('#<(script|style|head)\b[^>]*>.*?</\1>#is', '', $html);
        $html = (string) preg_replace('#<br\s*/?>#i', "\n", $html);
        $html = (string) preg_replace('#</(p|div|li|tr|h[1-6]|blockquote)>#i', "\n", $html);
        $html = (string) preg_replace('#<li\b[^>]*>#i', '- ', $html);
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace("\u{00A0}", ' ', $text);
        $text = (string) preg_replace("/[ \t]+\n/", "\n", $text);
        $text = (string) preg_replace("/\n{3,}/", "\n\n", $text);
        return trim($text);
    }

    private static function extension_for(string $type): string
    {
        return match ($type) {
            'image/jpeg' => '.jpg',
            'image/png' => '.png',
            'image/gif' => '.gif',
            'application/pdf' => '.pdf',
            'message/rfc822' => '.eml',
            default => '.bin',
        };
    }
}
