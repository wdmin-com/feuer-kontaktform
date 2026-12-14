<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Source of incoming mail for the ticket import. Message ids are IMAP UIDs.
 */
interface Feuer_Kontaktform_Support_Mail_Source
{
    /** @throws RuntimeException when the connection or login fails. */
    public function open(array $mailbox): void;

    /** UIDVALIDITY of the selected folder (changes when UIDs were reassigned). */
    public function uid_validity(): string;

    /** @return int[] UIDs greater than $after_uid, ascending. */
    public function uids_after(int $after_uid): array;

    /** @return int[] UIDs of unseen messages, ascending. */
    public function unseen_uids(): array;

    /** Full raw RFC 822 message, without setting \Seen. */
    public function fetch(int $uid): string;

    /** Sets \Seen, unless the mailbox was opened read-only (then a no-op). */
    public function mark_seen(int $uid): void;

    public function close(): void;
}

/**
 * IMAP4rev1 client on plain PHP sockets (TLS via OpenSSL), so the import works
 * without ext-imap, which is no longer bundled with PHP 8.4.
 *
 * Supports the handful of commands the import needs: LOGIN, SELECT,
 * UID SEARCH, UID FETCH BODY.PEEK[], UID STORE and LOGOUT.
 *
 * With $mailbox['read_only'] the folder is opened with EXAMINE: the server
 * then guarantees that no flag changes, so imported mail stays unread in the
 * mail client of the team.
 */
final class Feuer_Kontaktform_Support_Imap_Client implements Feuer_Kontaktform_Support_Mail_Source
{
    /** @var resource|null */
    private $socket = null;
    private int $tag = 0;
    private string $uid_validity = '';
    private bool $read_only = false;
    private int $timeout;
    private int $max_message_bytes;

    public function __construct(int $timeout = 30, int $max_message_bytes = 26214400)
    {
        $this->timeout = $timeout;
        $this->max_message_bytes = $max_message_bytes;
    }

    public function open(array $mailbox): void
    {
        $host = trim((string) ($mailbox['host'] ?? ''));
        $port = max(1, (int) ($mailbox['port'] ?? 993));
        $encryption = (string) ($mailbox['encryption'] ?? 'ssl');
        if ($host === '') {
            throw new RuntimeException('Kein IMAP-Server angegeben.');
        }

        $context = stream_context_create(['ssl' => apply_filters('feuer_kontaktform_imap_ssl_options', [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'peer_name' => $host,
            'SNI_enabled' => true,
        ], $mailbox)]);
        $scheme = $encryption === 'ssl' ? 'ssl' : 'tcp';
        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client($scheme . '://' . $host . ':' . $port, $errno, $errstr, $this->timeout, STREAM_CLIENT_CONNECT, $context);
        if (! is_resource($socket)) {
            throw new RuntimeException(sprintf('Verbindung zu %s:%d fehlgeschlagen: %s', $host, $port, $errstr !== '' ? $errstr : 'unbekannter Fehler'));
        }
        stream_set_timeout($socket, $this->timeout);
        $this->socket = $socket;

        $greeting = $this->read_line();
        if (! preg_match('/^\* (OK|PREAUTH)/i', $greeting)) {
            $this->close();
            throw new RuntimeException('Unerwartete Begrüßung des IMAP-Servers.');
        }

        if ($encryption === 'tls') {
            $this->command('STARTTLS');
            if (! @stream_socket_enable_crypto($this->socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT | (defined('STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT') ? STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT : 0) | (defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT') ? STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT : 0))) {
                $this->close();
                throw new RuntimeException('STARTTLS konnte nicht aufgebaut werden.');
            }
        }

        if (! preg_match('/^\* PREAUTH/i', $greeting)) {
            $this->command(['LOGIN ', $this->astring((string) ($mailbox['username'] ?? '')), ' ', $this->astring((string) ($mailbox['password'] ?? ''))], 'Anmeldung am IMAP-Server fehlgeschlagen.');
        }

        $folder = (string) ($mailbox['folder'] ?? 'INBOX');
        $this->read_only = ! empty($mailbox['read_only']);
        $lines = $this->command([$this->read_only ? 'EXAMINE ' : 'SELECT ', $this->astring($this->encode_folder($folder !== '' ? $folder : 'INBOX'))], 'Ordner konnte nicht geöffnet werden.');
        foreach ($lines as $line) {
            if (preg_match('/\[UIDVALIDITY (\d+)\]/i', $line, $m)) {
                $this->uid_validity = $m[1];
            }
        }
    }

    public function uid_validity(): string
    {
        return $this->uid_validity;
    }

    public function uids_after(int $after_uid): array
    {
        // "n:*" always matches the highest UID, even below n, so filter afterwards.
        $uids = $this->search('UID ' . ($after_uid + 1) . ':*');
        return array_values(array_filter($uids, static fn (int $uid): bool => $uid > $after_uid));
    }

    public function unseen_uids(): array
    {
        return $this->search('UNSEEN');
    }

    public function fetch(int $uid): string
    {
        $lines = $this->command('UID FETCH ' . $uid . ' (BODY.PEEK[])', 'Nachricht konnte nicht geladen werden.');
        foreach ($lines as $line) {
            if (is_array($line)) {
                return $line['literal'];
            }
        }
        return '';
    }

    public function mark_seen(int $uid): void
    {
        if ($this->read_only) {
            return;
        }
        $this->command('UID STORE ' . $uid . ' +FLAGS.SILENT (\\Seen)');
    }

    public function close(): void
    {
        if (is_resource($this->socket)) {
            try {
                $this->write('a' . (++$this->tag) . " LOGOUT\r\n");
            } catch (Throwable $e) {
                // Connection already gone.
            }
            fclose($this->socket);
        }
        $this->socket = null;
    }

    /** @return int[] */
    private function search(string $criteria): array
    {
        $uids = [];
        foreach ($this->command('UID SEARCH ' . $criteria) as $line) {
            if (is_string($line) && preg_match('/^\* SEARCH\b(.*)$/i', $line, $m)) {
                foreach (preg_split('/\s+/', trim($m[1])) ?: [] as $uid) {
                    if (ctype_digit($uid)) {
                        $uids[] = (int) $uid;
                    }
                }
            }
        }
        sort($uids);
        return array_values(array_unique($uids));
    }

    /**
     * Sends a command and collects untagged lines until the tagged reply.
     * A line followed by a literal is returned as ['line' => ..., 'literal' => ...].
     * Command parts given as ['literal' => value] are sent as synchronising literals.
     *
     * @param string|array<int,string|array{literal:string}> $command
     * @return array<int,string|array{line:string,literal:string}>
     */
    private function command($command, string $error = 'IMAP-Befehl fehlgeschlagen.'): array
    {
        $tag = 'a' . (++$this->tag);
        $buffer = $tag . ' ';
        foreach ((array) $command as $part) {
            if (is_array($part)) {
                $this->write($buffer . '{' . strlen($part['literal']) . "}\r\n");
                $continuation = $this->read_line();
                if (! str_starts_with($continuation, '+')) {
                    throw new RuntimeException($error);
                }
                $buffer = $part['literal'];
                continue;
            }
            $buffer .= $part;
        }
        $this->write($buffer . "\r\n");
        $lines = [];
        for ($guard = 0; $guard < 100000; $guard++) {
            $line = $this->read_line();
            if (str_starts_with($line, $tag . ' ')) {
                if (! preg_match('/^' . $tag . ' OK/i', $line)) {
                    $detail = trim((string) preg_replace('/^' . $tag . ' (NO|BAD)\s*/i', '', $line));
                    throw new RuntimeException($error . ($detail !== '' ? ' (' . $detail . ')' : ''));
                }
                return $lines;
            }
            if (preg_match('/\{(\d+)\}$/', $line, $m)) {
                $size = (int) $m[1];
                if ($size > $this->max_message_bytes) {
                    throw new RuntimeException('Nachricht ist zu groß für den Import.');
                }
                $literal = $this->read_bytes($size);
                $rest = $this->read_line();
                $lines[] = ['line' => $line . $rest, 'literal' => $literal];
                continue;
            }
            $lines[] = $line;
        }
        throw new RuntimeException('Zu viele Antwortzeilen vom IMAP-Server.');
    }

    private function write(string $data): void
    {
        if (! is_resource($this->socket) || @fwrite($this->socket, $data) === false) {
            throw new RuntimeException('Die IMAP-Verbindung ist unterbrochen.');
        }
    }

    private function read_line(): string
    {
        if (! is_resource($this->socket)) {
            throw new RuntimeException('Die IMAP-Verbindung ist unterbrochen.');
        }
        $line = fgets($this->socket, 65536);
        if ($line === false) {
            $meta = stream_get_meta_data($this->socket);
            throw new RuntimeException(! empty($meta['timed_out']) ? 'Zeitüberschreitung beim IMAP-Server.' : 'Die IMAP-Verbindung wurde getrennt.');
        }
        return rtrim($line, "\r\n");
    }

    private function read_bytes(int $size): string
    {
        $data = '';
        while (strlen($data) < $size) {
            $chunk = fread($this->socket, min(65536, $size - strlen($data)));
            if ($chunk === false || $chunk === '') {
                $meta = stream_get_meta_data($this->socket);
                if (! empty($meta['timed_out']) || feof($this->socket)) {
                    throw new RuntimeException('Nachricht wurde unvollständig übertragen.');
                }
                continue;
            }
            $data .= $chunk;
        }
        return $data;
    }

    /**
     * Quoted string; values with line breaks or 8-bit characters cannot be quoted in IMAP, so they become a literal.
     *
     * @return string|array{literal:string}
     */
    private function astring(string $value)
    {
        if (preg_match('/[\r\n\x80-\xff]/', $value)) {
            return ['literal' => $value];
        }
        return '"' . addcslashes($value, '"\\') . '"';
    }

    private function encode_folder(string $folder): string
    {
        if (preg_match('/[\x80-\xff]/', $folder) && function_exists('mb_convert_encoding')) {
            return (string) mb_convert_encoding($folder, 'UTF7-IMAP', 'UTF-8');
        }
        return $folder;
    }
}

/**
 * Fallback source using ext-imap, for servers where it is still installed and
 * the socket client cannot connect (for example because of local TLS setups).
 */
final class Feuer_Kontaktform_Support_Ext_Imap_Source implements Feuer_Kontaktform_Support_Mail_Source
{
    /** @var resource|object|null */
    private $stream = null;
    private bool $read_only = false;

    public static function available(): bool
    {
        return function_exists('imap_open');
    }

    public function open(array $mailbox): void
    {
        $encryption = (string) ($mailbox['encryption'] ?? 'ssl');
        $flags = $encryption === 'ssl' ? '/imap/ssl' : ($encryption === 'tls' ? '/imap/tls' : '/imap/notls');
        $path = sprintf('{%s:%d%s}%s', (string) $mailbox['host'], max(1, (int) ($mailbox['port'] ?? 993)), $flags, (string) ($mailbox['folder'] ?? 'INBOX'));
        $this->read_only = ! empty($mailbox['read_only']);
        $stream = @imap_open($path, (string) $mailbox['username'], (string) $mailbox['password'], $this->read_only ? OP_READONLY : 0, 1);
        if ($stream === false) {
            $errors = function_exists('imap_errors') ? (array) imap_errors() : [];
            throw new RuntimeException($errors !== [] ? implode(' | ', array_map('strval', $errors)) : 'Die IMAP-Verbindung konnte nicht geöffnet werden.');
        }
        $this->stream = $stream;
    }

    public function uid_validity(): string
    {
        $status = @imap_status($this->stream, (string) imap_check($this->stream)->Mailbox, SA_UIDVALIDITY);
        return is_object($status) ? (string) ($status->uidvalidity ?? '') : '';
    }

    public function uids_after(int $after_uid): array
    {
        $uids = array_map('intval', (array) (imap_search($this->stream, 'ALL', SE_UID) ?: []));
        $uids = array_values(array_filter($uids, static fn (int $uid): bool => $uid > $after_uid));
        sort($uids);
        return $uids;
    }

    public function unseen_uids(): array
    {
        $uids = array_map('intval', (array) (imap_search($this->stream, 'UNSEEN', SE_UID) ?: []));
        sort($uids);
        return $uids;
    }

    public function fetch(int $uid): string
    {
        return (string) imap_fetchheader($this->stream, $uid, FT_UID) . (string) imap_body($this->stream, $uid, FT_UID | FT_PEEK);
    }

    public function mark_seen(int $uid): void
    {
        if ($this->read_only) {
            return;
        }
        imap_setflag_full($this->stream, (string) $uid, '\\Seen', ST_UID);
    }

    public function close(): void
    {
        if ($this->stream) {
            imap_close($this->stream);
        }
        $this->stream = null;
    }
}
