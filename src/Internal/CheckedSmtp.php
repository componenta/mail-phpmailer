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
        if ($written !== strlen($data)) {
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

    public function replyCode(): ?int
    {
        return Reply::code($this->getLastReply());
    }
}
