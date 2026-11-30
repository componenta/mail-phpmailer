<?php

declare(strict_types=1);

namespace Componenta\Mail\PHPMailer;

use Componenta\Mail\Exception\InvalidMessageException;

final readonly class SmtpConfig
{
    public function __construct(
        public string $host,
        public Encryption $encryption = Encryption::StartTls,
        public int $port = 587,
        public ?SmtpCredentials $credentials = null,
        public int $timeout = 30,
        public string $helo = 'localhost',
        public ?string $caFile = null,
    ) {
        if (!self::isHost($host) || !self::isHost($helo)) {
            throw new InvalidMessageException('Expected a single ASCII DNS hostname or IPv4 address.');
        }
        if ($port < 1 || $port > 65535 || $timeout < 1 || $timeout > 3600) {
            throw new InvalidMessageException('Invalid SMTP port or timeout.');
        }
        if ($encryption === Encryption::None && ($credentials !== null || $caFile !== null)) {
            throw new InvalidMessageException('Credentials and TLS options require TLS.');
        }
        if ($caFile !== null && ($caFile === '' || str_contains($caFile, "\0")
            || str_contains($caFile, '://') || !is_file($caFile) || !is_readable($caFile))
        ) {
            throw new InvalidMessageException('Expected a trusted readable local CA certificate file.');
        }
    }

    private static function isHost(string $host): bool
    {
        if ($host === '' || strlen($host) > 253) {
            return false;
        }
        foreach (explode('.', $host) as $label) {
            if (preg_match('/\A[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/iD', $label) !== 1) {
                return false;
            }
        }
        return true;
    }
}
