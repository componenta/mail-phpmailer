<?php

declare(strict_types=1);

use Componenta\Mail\PHPMailer\Internal\CheckedSmtp;
use PHPMailer\PHPMailer\Exception as SmtpException;
use PHPMailer\PHPMailer\SMTP;

/**
 * Deterministic I/O fault fixture. It exercises actual PHP stream writes rather
 * than mocking SMTP replies or asserting implementation-private call counts.
 */
class PartialSmtpWriteStream
{
    /** @var resource */
    public $context;

    private bool $wrote = false;

    public function stream_open(string $path, string $mode, int $options, ?string &$opened_path): bool
    {
        return true;
    }

    public function stream_write(string $data): int
    {
        if ($this->wrote) {
            return 0;
        }
        $this->wrote = true;
        return min(2, strlen($data));
    }

    public function stream_close(): void
    {
    }
}

final class ThrowingSmtpWriteStream extends PartialSmtpWriteStream
{
    public function stream_write(string $data): int
    {
        throw new RuntimeException('private fixture diagnostic');
    }
}

test('SMTP writer accepts complete writes and refuses partial or throwing writes without leaking the error handler', function (): void {
    $smtp = new CheckedSmtp();
    expect(fn () => $smtp->client_send('test'))->toThrow(SmtpException::class);
    // Inject only the I/O boundary inherited from PHPMailer, not a mock of the
    // SMTP protocol implementation.
    $connection = new ReflectionProperty(SMTP::class, 'smtp_conn');
    $stream = fopen('php://temp', 'w+b');
    if ($stream === false) {
        throw new RuntimeException('Cannot open fixture stream.');
    }
    try {
        $connection->setValue($smtp, $stream);
        $data = "MAIL FROM:<sender@example.org>\r\n";
        expect($smtp->client_send($data, 'MAIL FROM'))->toBe(strlen($data));
        rewind($stream);
        expect(stream_get_contents($stream))->toBe($data);
    } finally {
        $connection->setValue($smtp, null);
        fclose($stream);
    }

    $applicationHandler = static fn(): bool => true;
    set_error_handler($applicationHandler, E_WARNING);
    try {
        foreach (['mailpartialwrite' => PartialSmtpWriteStream::class, 'mailthrowwrite' => ThrowingSmtpWriteStream::class] as $scheme => $class) {
            if (!stream_wrapper_register($scheme, $class)) {
                throw new RuntimeException('Cannot register fixture stream.');
            }
            try {
                $stream = fopen($scheme . '://fixture', 'wb');
                if ($stream === false) {
                    throw new RuntimeException('Cannot open fixture stream.');
                }
                try {
                    $connection->setValue($smtp, $stream);
                    expect(fn () => $smtp->client_send('sensitive command bytes'))->toThrow(SmtpException::class);
                    $current = set_error_handler(static fn(): bool => true, E_WARNING);
                    restore_error_handler();
                    expect($current)->toBe($applicationHandler);
                    expect(is_resource($stream))->toBeTrue();
                } finally {
                    $connection->setValue($smtp, null);
                    fclose($stream);
                }
            } finally {
                stream_wrapper_unregister($scheme);
            }
        }
    } finally {
        restore_error_handler();
    }
});


/** Access the actual inherited I/O boundary, without replacing its logic. */
final class SmtpReadBoundary extends CheckedSmtp
{
    public function readReply(): string
    {
        return $this->get_lines();
    }

    public function openSocket(string $host): mixed
    {
        return $this->getSMTPConnection($host, 25, 1, []);
    }
}

test('a disconnected checked SMTP session cannot read or start TLS', function (): void {
    $smtp = new SmtpReadBoundary();
    expect($smtp->readReply())->toBe('');
    expect($smtp->startTLS())->toBeFalse();
    expect($smtp->replyCode())->toBeNull();
    // PHP raises ValueError for a NUL-containing socket address; the
    // adapter must normalize the failure without exposing the raw address.
    expect($smtp->openSocket("invalid-protocol://fixture\0"))->toBeFalse();
    expect($smtp->getError()['error'])->toBe('SMTP connection failed.');
});
