<?php

declare(strict_types=1);

namespace Componenta\Mail\PHPMailer\Internal;

use Componenta\Mail\RecipientStatus;
use PHPMailer\PHPMailer\Exception;
use PHPMailer\PHPMailer\SMTP;

/**
 * Keep PHPMailer's protocol implementation, but fail closed on incomplete writes
 * and incomplete command replies. No SMTP command or DATA framing is reimplemented.
 * @internal
 */
class CheckedSmtp extends SMTP
{
    private RecipientStatus $dataStatus = RecipientStatus::TemporaryFailure;
    private bool $expectAuthChallenge = false;

    /**
     * @param string $data
     * @param string $command
     * @return int
     */
    public function client_send(#[\SensitiveParameter] $data, $command = ''): int
    {
        if (!is_resource($this->smtp_conn)) {
            throw new Exception('SMTP write requires an open connection.');
        }
        // The parent implementation restores its error handler only on the
        // normal path. Keep the application handler intact even when a stream
        // implementation throws, and never log the command or message bytes.
        set_error_handler(static fn(): bool => true, E_WARNING);
        try {
            $written = fwrite($this->smtp_conn, $data);
        } catch (\Throwable) {
            throw new Exception('SMTP write failed.');
        } finally {
            restore_error_handler();
        }
        if (!is_int($written) || $written !== strlen($data)) {
            throw new Exception('Incomplete SMTP write.');
        }
        return $written;
    }

    /**
     * @param string $command
     * @param string $commandstring
     * @param int|list<int> $expect
     * @return bool
     */
    protected function sendCommand($command, $commandstring, $expect)
    {
        $this->last_reply = '';
        // This client does not pipeline commands. A second response already
        // in PHP's read buffer cannot be a response to the next command.
        // Check before marking DATA END ambiguous: no terminator was written.
        $this->assertCommandBoundary();
        if ($command === 'DATA') {
            $this->dataStatus = RecipientStatus::TemporaryFailure;
        } elseif ($command === 'DATA END') {
            // Only this command can complete a submission. Mark ambiguity BEFORE
            // attempting to write the terminator; a lost reply cannot be retried.
            $this->dataStatus = RecipientStatus::Unknown;
        }

        $this->expectAuthChallenge = in_array(334, (array) $expect, true);
        try {
            $ok = parent::sendCommand($command, $commandstring, $expect);
        } finally {
            $this->expectAuthChallenge = false;
        }
        $code = $this->replyCode();

        if ($ok && $code === 334 && !AuthChallenge::isValid($this->last_reply)) {
            // RFC 4954: cancel a complete but invalid SASL challenge.
            // Never provide credentials or a digest calculated from it.
            $this->assertCommandBoundary();
            parent::sendCommand('AUTH cancel', '*', 501);
            return false;
        }
        $valid = $ok && $code !== null && in_array($code, (array) $expect, true);

        if ($command === 'DATA END') {
            $this->dataStatus = $valid
                ? RecipientStatus::Accepted
                : (Reply::rejection($code) ?? RecipientStatus::Unknown);
        } elseif ($command === 'DATA' && $valid) {
            // Do not start the body if an unsolicited reply is already
            // buffered behind the 354 prompt. No handoff has occurred.
            $this->assertCommandBoundary();
        } elseif ($command === 'DATA' && !$valid) {
            $this->dataStatus = Reply::rejection($code) ?? RecipientStatus::TemporaryFailure;
            // PHPMailer sets its state to DATA before reading the prompt.
            // A complete negative reply proves that no message body is
            // expected. Restore the command-mode state so QUIT is possible.
            if (Reply::rejection($code) !== null) {
                $this->state = '';
            }
        }
        return $valid;
    }

    /** Detect already-buffered unsolicited data, not a general network probe. */
    private function assertCommandBoundary(): void
    {
        if (is_resource($this->smtp_conn) && stream_get_meta_data($this->smtp_conn)['unread_bytes'] !== 0) {
            throw new Exception('Unexpected buffered SMTP response.');
        }
    }

    /** A new SMTP session is used for each message. */
    public function dataStatus(): RecipientStatus
    {
        return $this->dataStatus;
    }

    /** @param string $host */
    public function hello($host = ''): bool
    {
        // RFC 5321 §4.1.1.1 and §4.1.3: EHLO accepts an IPv4
        // address-literal, not a bare numeric address. Keep the configured
        // value intact for the legacy HELO fallback (Domain grammar).
        $ehlo = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
            ? '[' . $host . ']'
            : $host;
        if ($this->sendHello('EHLO', $ehlo)) {
            return true;
        }
        // Fall back only after an explicit, complete rejection of EHLO.
        // A malformed/truncated reply is not proof that the session is synchronized.
        if (!in_array($this->replyCode(), [500, 502, 504], true)) {
            return false;
        }
        return $this->sendHello('HELO', $host);
    }

    /** @param string $type */
    protected function parseHelloFields($type): void
    {
        $original = $this->helo_rply;
        if ($type === 'EHLO') {
            // RFC 5321 §4.1.1.1: EHLO extension keywords are case-insensitive.
            // Normalize only extension keywords, not greeting or parameters.
            $normalized = preg_replace_callback(
                '/(\r\n250[- ])([A-Za-z0-9][A-Za-z0-9-]*)(?=[ \r\n])/',
                static fn(array $match): string => $match[1] . strtoupper($match[2]),
                $original ?? '',
            );
        } else {
            // HELO negotiates no extensions. PHPMailer otherwise interprets
            // subsequent lines of a multiline HELO reply as EHLO capabilities.
            $normalized = explode("\r\n", $original ?? '', 2)[0];
        }
        if ($normalized === null) {
            throw new Exception('Unable to parse SMTP capabilities.');
        }
        $this->helo_rply = $normalized;
        try {
            parent::parseHelloFields($type);
        } finally {
            $this->helo_rply = $original;
        }
    }

    /** @param string $from */
    public function mail($from): bool
    {
        if (!$this->do_smtputf8) {
            return parent::mail($from);
        }
        // RFC 6531 requires 8BITMIME capability and its MAIL parameter.
        // The reverse path has already been validated by the core Address.
        return $this->sendCommand('MAIL FROM', 'MAIL FROM:<' . $from . '> SMTPUTF8 BODY=8BITMIME', 250);
    }

    public function startTLS(): bool
    {
        // PHPMailer's generic TLS method may enable TLS 1.0/1.1.
        // Reuse its checked command and restrict PHP's handshake to TLS 1.2+.
        if (!$this->sendCommand('STARTTLS', 'STARTTLS', 220) || !is_resource($this->smtp_conn)) {
            return false;
        }
        // No plaintext response bytes may cross the STARTTLS boundary. The
        // server must wait for the TLS ClientHello after its final 220 line.
        if (stream_get_meta_data($this->smtp_conn)['unread_bytes'] !== 0) {
            return false;
        }
        // A failed certificate check is an expected transport failure. Do not
        // expose OpenSSL diagnostics or let an application's warning handler
        // turn this handshake into a different failure.
        set_error_handler(static fn(): bool => true, E_WARNING);
        try {
            return stream_socket_enable_crypto(
                $this->smtp_conn,
                true,
                TlsPolicy::clientMethods(),
            ) === true;
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Keep PHPMailer's SMTP negotiation, but own the socket-opening boundary.
     * Its default opener may extend PHP's global max_execution_time or fall
     * back to fsockopen without the supplied TLS context.
     *
     * @param string $host
     * @param int|null $port
     * @param int $timeout
     * @param array<string, array<string, mixed>> $options
     * @return resource|false
     */
    protected function getSMTPConnection($host, $port = null, $timeout = 30, $options = [])
    {
        set_error_handler(static fn(): bool => true, E_WARNING);
        try {
            $connection = stream_socket_client(
                $host . ':' . ($port ?? self::DEFAULT_PORT),
                $errno,
                $error,
                $timeout,
                STREAM_CLIENT_CONNECT,
                stream_context_create($options),
            );
        } catch (\Throwable) {
            $connection = false;
        } finally {
            restore_error_handler();
        }
        if ($connection === false) {
            $this->setError('SMTP connection failed.');
        }
        // The initial greeting is read through ReplyReader, which sets the
        // per-read timeout and restores the normal I/O timeout for writes.
        return $connection;
    }

    protected function get_lines(): string
    {
        if (!is_resource($this->smtp_conn)) {
            return '';
        }
        return ReplyReader::read($this->smtp_conn, $this->Timeout, $this->Timelimit, $this->expectAuthChallenge);
    }

    public function replyCode(): ?int
    {
        return Reply::code($this->getLastReply());
    }
}
