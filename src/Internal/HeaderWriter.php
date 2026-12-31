<?php

declare(strict_types=1);

namespace Componenta\Mail\PHPMailer\Internal;

use Componenta\Mail\Exception\UnsupportedFeatureException;

use function implode;
use function preg_match;
use function str_contains;
use function str_starts_with;
use function trim;

/** Format only the core model's header fields; PHPMailer supplies MIME structure. @internal */
final class HeaderWriter
{
    private const LINE_LIMIT = 76;

    public static function text(string $name, string $value): string
    {
        if ($value === '') {
            return $name . ":\r\n";
        }
        if (self::plain($value) && strlen($name) + strlen($value) + 2 <= self::LINE_LIMIT) {
            return $name . ': ' . $value . "\r\n";
        }

        return self::fold($name, self::words($value));
    }

    /**
     * @param list<array{string, string}> $addresses
     */
    public static function addresses(string $name, array $addresses): string
    {
        $tokens = [];
        $last = count($addresses) - 1;
        foreach ($addresses as $index => [$mailbox, $displayName]) {
            if ($displayName !== '') {
                if (self::plain($displayName) && strlen($displayName) <= 32) {
                    // Short ASCII names are quoted; quoted-pair protects " and \.
                    $tokens[] = '"' . addcslashes($displayName, "\\\"") . '"';
                } else {
                    array_push($tokens, ...self::words($displayName));
                }
                $mailbox = '<' . $mailbox . '>';
            }
            $tokens[] = $mailbox . ($index === $last ? '' : ',');
        }
        return self::fold($name, $tokens);
    }

    public static function supplemental(string $name, string $value): string
    {
        if (str_starts_with($name, 'x-') || $name === 'comments') {
            return self::text($name, $value);
        }
        // Structured values are caller-supplied syntax, not unstructured text.
        // Encoding commas, URI syntax or message identifiers as RFC 2047 text
        // changes their meaning; reject unsupported values rather than doing so.
        if (preg_match('/[^\x20-\x7e]/', $value) !== 0 || str_contains($value, '=?')
            || strlen($value) + strlen($name) + 2 > 998
        ) {
            throw new UnsupportedFeatureException('Unsupported structured header value.');
        }
        return $name . ': ' . $value . "\r\n";
    }

    private static function plain(string $value): bool
    {
        return preg_match('/\A[\x20-\x7e]*\z/D', $value) === 1
            && !str_contains($value, '=?') && trim($value) === $value;
    }

    /** @return list<string> */
    private static function words(string $value): array
    {
        $words = [];
        for ($offset = 0, $length = strlen($value); $offset < $length;) {
            // 45 octets -> 60 base64 characters + 12 wrapper characters.
            // Never split a multi-byte character between encoded words.
            $chunk = mb_strcut($value, $offset, 45, 'UTF-8');
            if ($chunk === '') {
                throw new UnsupportedFeatureException('Unable to encode mail header.');
            }
            $words[] = '=?UTF-8?B?' . base64_encode($chunk) . '?=';
            $offset += strlen($chunk);
        }
        return $words;
    }

    /** @param list<string> $tokens */
    private static function fold(string $name, array $tokens): string
    {
        $lines = [];
        $line = $name . ':';
        foreach ($tokens as $token) {
            if (strlen($line) + strlen($token) + 1 > self::LINE_LIMIT) {
                $lines[] = $line;
                $line = ' ' . $token;
            } else {
                $line .= ' ' . $token;
            }
        }
        $lines[] = $line;
        return implode("\r\n", $lines) . "\r\n";
    }
}
