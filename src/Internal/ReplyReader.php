<?php

declare(strict_types=1);

namespace Componenta\Mail\PHPMailer\Internal;

/**
 * Read one complete, bounded reply from a blocking SMTP socket.
 *
 * RFC 5321 §4.5.3.1.5: 512 octets per reply line, including CRLF.
 * The 128-line cap is an additional local resource policy.
 * @internal
 */
final class ReplyReader
{
    private const MAX_LINES = 128;
    private const MAX_LINE_BYTES = 512;

    /** @param resource $stream */
    public static function read($stream, int $timeout, int $timeLimit): string
    {
        $deadline = hrtime(true) / 1_000_000_000 + $timeLimit;
        $reply = '';
        set_error_handler(static fn(): bool => true, E_WARNING);
        try {
            for ($i = 0; $i < self::MAX_LINES; ++$i) {
                $line = self::readLine($stream, $timeout, $deadline);
                if ($line === '' || strlen($line) < 5 || !str_ends_with($line, "\r\n")) {
                    return '';
                }
                $reply .= $line;
                if ($line[3] !== '-') {
                    return Reply::code($reply) === null ? '' : $reply;
                }
            }
            return '';
        } catch (\Throwable) {
            return '';
        } finally {
            // Restore the normal I/O timeout for the next write.
            try {
                stream_set_timeout($stream, $timeout);
            } catch (\Throwable) {
            } finally {
                restore_error_handler();
            }
        }
    }

    /** @param resource $stream */
    private static function readLine($stream, int $timeout, float $deadline): string
    {
        $line = '';
        // Reading a whole line with fgets may keep restarting the underlying
        // inactivity timeout as the peer trickles bytes. fgetc consumes only
        // one buffered byte (or waits for input), allowing the remaining
        // monotonic reply budget to be applied before every blocking read.
        for ($i = 0; $i < self::MAX_LINE_BYTES; ++$i) {
            $remaining = $deadline - hrtime(true) / 1_000_000_000;
            if ($remaining <= 0) {
                return '';
            }
            $budget = min($timeout, $remaining);
            $seconds = (int) $budget;
            $microseconds = (int) ceil(($budget - $seconds) * 1_000_000);
            if (!stream_set_timeout($stream, $seconds, $microseconds)) {
                return '';
            }
            $byte = fgetc($stream);
            if ($byte === false) {
                return '';
            }
            $line .= $byte;
            if ($byte === "\n") {
                return $line;
            }
        }
        return '';
    }
}
