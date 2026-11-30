<?php

declare(strict_types=1);

namespace Componenta\Mail\PHPMailer;

use Componenta\Mail\Exception\InvalidMessageException;

final readonly class SmtpCredentials
{
    public function __construct(
        public string $username,
        #[\SensitiveParameter] private string $password,
    ) {
        if ($username === '' || $password === ''
            || str_contains($username, "\0") || str_contains($password, "\0")
        ) {
            throw new InvalidMessageException('SMTP credentials must be non-empty and must not contain NUL bytes.');
        }
    }

    public function password(): string
    {
        return $this->password;
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['username' => '[redacted]', 'password' => '[redacted]'];
    }

    /** @return never */
    public function __serialize(): array
    {
        throw new \LogicException('SMTP credentials must not be serialized.');
    }
}
