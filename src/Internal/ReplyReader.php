<?php

declare(strict_types=1);

namespace Componenta\Mail\PHPMailer\Internal;

/**
 * Read a complete, bounded SMTP reply from a blocking socket.
 *
 * RFC 5321 §4.5.3.1.5: 512 octets per reply line, including CRLF.
 * Cap multi-line replies at 128 lines as a local resource policy.
 * Invalid, incomplete or oversized replies provide no reliable evidence of
 * acceptance and must not leave a stale response code available to callers.
 *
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
                // fgets reads at most length-1 bytes. A line exceeding 512
                // bytes cannot have a complete CRLF within this bound.
                $line = fgets($stream, self::MAX_LINE_BYTES + 1);
                if ($line === false || strlen($line) < 5 || !str_ends_with($line, "\r\n")
                    || stream_get_meta_data($stream)['timed_out']
                ) {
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
            // Preserve the configured I/O timeout for the next write; a
            // cleanup fault must never erase a received authoritative reply.
            try {
                stream_set_timeout($stream, $timeout);
            } catch (\Throwable) {
            } finally {
                restore_error_handler();
            }
        }
    }
}
