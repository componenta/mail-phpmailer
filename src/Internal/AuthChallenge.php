<?php

declare(strict_types=1);

namespace Componenta\Mail\PHPMailer\Internal;

use function str_ends_with;
use function str_starts_with;
use function substr;

/** Validate RFC 4954 challenges before PHPMailer uses their contents. @internal */
final class AuthChallenge
{
    public static function isValid(string $reply): bool
    {
        if (!str_starts_with($reply, '334 ') || !str_ends_with($reply, "\r\n")) {
            return false;
        }
        $payload = substr($reply, 4, -2);
        $decoded = base64_decode($payload, true);
        // The round trip enforces the alphabet and padding, including the
        // empty challenge. PHP's strict decoder alone permits whitespace.
        return $decoded !== false && base64_encode($decoded) === $payload;
    }
}
