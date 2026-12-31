<?php

declare(strict_types=1);

namespace Componenta\Mail\PHPMailer\Internal;

use function min;
use function str_ends_with;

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
    private const MAX_AUTH_LINE_BYTES = 12288;

    /** @param resource $stream */
    public static function read($stream, int $timeout, int $timeLimit, bool $expectAuthChallenge = false): string
    {
        $deadline = hrtime(true) / 1_000_000_000 + $timeLimit;
        $reply = '';
        set_error_handler(static fn(): bool => true, E_WARNING);
        try {
            for ($i = 0; $i < self::MAX_LINES; ++$i) {
                $line = self::readLine($stream, $timeout, $deadline, $expectAuthChallenge && $i === 0);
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
    private static function readLine($stream, int $timeout, float $deadline, bool $expectAuthChallenge): string
    {
        $line = '';
        // Reading a whole line with fgets may keep restarting the underlying
        // inactivity timeout as the peer trickles bytes. fgetc consumes only
        // one buffered byte (or waits for input), allowing the remaining
        // monotonic reply budget to be applied before every blocking read.
        $limit = self::MAX_LINE_BYTES;
        for ($i = 0; $i < $limit; ++$i) {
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
            // RFC 4954 permits larger authentication challenges, but only
            // the first 334 SP line during an expected challenge gets that
            // exception. Other responses retain the ordinary SMTP limit.
            if ($expectAuthChallenge && $line === '334 ') {
                $limit = self::MAX_AUTH_LINE_BYTES;
            }
            if ($byte === "\n") {
                return $line;
            }
        }
        return '';
    }
}
