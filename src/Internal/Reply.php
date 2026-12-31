<?php

declare(strict_types=1);

namespace Componenta\Mail\PHPMailer\Internal;

use Componenta\Mail\RecipientStatus;

use function preg_match;
use function str_ends_with;
use function substr;

/** @internal */
final class Reply
{
    /** Reject truncated and inconsistent multiline replies; no stale reply may decide acceptance. */
    public static function code(string $reply): ?int
    {
        if (!str_ends_with($reply, "\r\n")) {
            return null;
        }
        $lines = explode("\r\n", substr($reply, 0, -2));
        $last = count($lines) - 1;
        $code = null;
        foreach ($lines as $i => $line) {
            if (preg_match('/\A([2-5][0-9]{2})([- ]?)([^\x00-\x08\x0a-\x1f\x7f]*)\z/D', $line, $m) !== 1) {
                return null;
            }
            $current = (int) $m[1];
            if (($code !== null && $code !== $current)
                || ($i !== $last && $m[2] !== '-')
                || ($i === $last && $m[2] === '-')
                || ($m[2] === '' && $m[3] !== '')
            ) {
                return null;
            }
            $code = $current;
        }
        return $code;
    }

    public static function rejection(?int $code): ?RecipientStatus
    {
        if ($code !== null && $code >= 400 && $code < 500) {
            return RecipientStatus::TemporaryFailure;
        }
        if ($code !== null && $code >= 500 && $code < 600) {
            return RecipientStatus::PermanentFailure;
        }
        return null;
    }
}
