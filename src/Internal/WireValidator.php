<?php

declare(strict_types=1);

namespace Componenta\Mail\PHPMailer\Internal;

use Componenta\Mail\Exception\{TransportException, UnsupportedFeatureException};

use function preg_match;
use function strpos;
use function substr;

/** Validate the completed wire message before any SMTP connection. @internal */
final class WireValidator
{
    public static function assertValid(string $wire): void
    {
        // Only a line start can begin an overlong line. Checking the unanchored
        // 999-byte pattern at every position is costly on large base64 parts.
        // Bare CR/LF are independently rejected, so the check is equivalent
        // for all valid line endings.
        if (preg_match('/(?:\A|\n)[^\r\n]{999}/', $wire) !== 0
            || preg_match('/(?<!\r)\n|\r(?!\n)/', $wire) !== 0
        ) {
            throw new UnsupportedFeatureException('Encoded message exceeds SMTP line limits or has invalid line endings.');
        }

        $separator = strpos($wire, "\r\n\r\n");
        if ($separator === false || preg_match('/(?:\A|\r\n)(?:Bcc|Resent-Bcc):/i', substr($wire, 0, $separator)) !== 0) {
            throw new TransportException('Unsafe or invalid message headers.');
        }
    }
}
