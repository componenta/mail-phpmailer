<?php

declare(strict_types=1);

namespace Componenta\Mail\PHPMailer\Internal;

use PHPMailer\PHPMailer\Exception;
use PHPMailer\PHPMailer\SMTP;

/**
 * Keep PHPMailer's protocol implementation, but fail closed on incomplete writes
 * and incomplete command replies. No SMTP command or DATA framing is reimplemented.
 * @internal
 */
final class CheckedSmtp extends SMTP
{
    /**
     * @param string $data
     * @param string $command
     * @return int
     */
    public function client_send($data, $command = '')
    {
        $written = parent::client_send($data, $command);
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
        $ok = parent::sendCommand($command, $commandstring, $expect);
        $code = $this->replyCode();
        return $ok && $code !== null && in_array($code, (array) $expect, true);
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
        return @stream_socket_enable_crypto(
            $this->smtp_conn,
            true,
            STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
        ) === true;
    }

    public function replyCode(): ?int
    {
        return Reply::code($this->getLastReply());
    }
}
