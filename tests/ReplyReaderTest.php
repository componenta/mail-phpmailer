<?php

declare(strict_types=1);

use Componenta\Mail\PHPMailer\Internal\ReplyReader;

/** Exercise real blocking socket I/O, not a mocked SMTP response parser. */
function readSocketReply(string $wire, bool $expectAuthChallenge = false): string
{
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    if ($pair === false) {
        throw new RuntimeException('Cannot create socket fixture.');
    }
    [$reader, $writer] = $pair;
    try {
        $written = fwrite($writer, $wire);
        if ($written !== strlen($wire)) {
            throw new RuntimeException('Incomplete test fixture write.');
        }
        stream_socket_shutdown($writer, STREAM_SHUT_WR);
        return ReplyReader::read($reader, 1, 1, $expectAuthChallenge);
    } finally {
        fclose($reader);
        fclose($writer);
    }
}

test('SMTP reply reader accepts complete single and multiline responses at exact line limits', function (): void {
    $single = '250 ' . str_repeat('a', 506) . "\r\n";
    expect(strlen($single))->toBe(512);
    expect(readSocketReply($single))->toBe($single);
    expect(readSocketReply("250\r\n"))->toBe("250\r\n");
    expect(readSocketReply("250-first\r\n250 second\r\n"))->toBe("250-first\r\n250 second\r\n");
    $max = str_repeat("250-extension\r\n", 127) . "250 last\r\n";
    expect(readSocketReply($max))->toBe($max);
});

test('SMTP reply reader never returns partial, inconsistent or oversized replies as authoritative', function (): void {
    foreach ([
        '',
        "\r\n",
        "2\r\n",
        "25\r\n",
        "250 truncated",
        "250 bare LF\n",
        "250-continuation\r\n",
        "250-first\r\n550 wrong family\r\n",
        "250 bad\0\r\n",
        "250 " . str_repeat('a', 507) . "\r\n",
        str_repeat("250-extension\r\n", 128) . "250 last\r\n",
        str_repeat("250-extension\r\n", 129),
    ] as $wire) {
        expect(readSocketReply($wire))->toBe('');
    }
});

test('SMTP reply reader consumes exactly one response and leaves following bytes in the socket', function (): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    if ($pair === false) {
        throw new RuntimeException('Cannot create socket fixture.');
    }
    [$reader, $writer] = $pair;
    try {
        fwrite($writer, "250 first\r\n550 second\r\n");
        expect(ReplyReader::read($reader, 1, 1))->toBe("250 first\r\n");
        expect(ReplyReader::read($reader, 1, 1))->toBe("550 second\r\n");
    } finally {
        fclose($reader);
        fclose($writer);
    }
});


/**
 * Supply actual bytes from a separate process, leaving the socket open between
 * writes. No mock clock or microsecond-exact timing assertion is involved.
 *
 * @param list<array{float, string}> $writes
 */
function readDelayedReply(array $writes, int $timeout, int $limit): string
{
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    if ($pair === false) {
        throw new RuntimeException('Cannot create delayed reply socket fixture.');
    }
    [$reader, $writer] = $pair;
    $script = <<<'PHP'
$socket = fopen('php://fd/3', 'wb');
$writes = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
fwrite(STDOUT, "ready\n");
foreach ($writes as [$delay, $bytes]) {
    usleep((int) ($delay * 1000000));
    if (@fwrite($socket, $bytes) === false) {
        break;
    }
}
fclose($socket);
PHP;
    $process = proc_open([PHP_BINARY, '-r', $script, json_encode($writes, JSON_THROW_ON_ERROR)],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'], 3 => $writer], $pipes);
    fclose($writer);
    if (!is_resource($process)) {
        fclose($reader);
        throw new RuntimeException('Cannot start delayed reply fixture.');
    }
    fclose($pipes[0]);
    try {
        stream_set_timeout($pipes[1], 5);
        if (fgets($pipes[1]) !== "ready\n") {
            throw new RuntimeException('Delayed reply fixture did not start.');
        }
        return ReplyReader::read($reader, $timeout, $limit);
    } finally {
        fclose($reader);
        proc_terminate($process);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
    }
}

test('reply timeout bounds the entire response even when bytes arrive before the inactivity timeout', function (): void {
    // A complete response arrives inside the budget.
    expect(readDelayedReply([[0.0, "250-first\r\n"], [0.05, "250 last\r\n"]], 1, 1))
        ->toBe("250-first\r\n250 last\r\n");

    // Each fragment arrives within the socket inactivity timeout, but the
    // complete single line takes 1.6 seconds, longer than the reply budget.
    expect(readDelayedReply([[0.0, '250 '], [0.8, 'still '], [0.8, "waiting\r\n"]], 3, 1))
        ->toBe('');

    // The same deadline applies across multiple complete lines.
    expect(readDelayedReply([[0.0, "250-first\r\n"], [0.8, "250-second\r\n"], [0.8, "250 last\r\n"]], 3, 1))
        ->toBe('');

    // A shorter per-read inactivity timeout must also be respected.
    expect(readDelayedReply([[1.6, "250 late\r\n"]], 1, 3))->toBe('');
});


/** A genuine PHP stream boundary that can refuse timeout configuration. */
class SmtpReplyFixtureStream
{
    public $context;
    private string $bytes = "250 ok\r\n";

    public function stream_open(string $path, string $mode, int $options, ?string &$opened_path): bool
    {
        return true;
    }

    public function stream_set_option(int $option, int $arg1, ?int $arg2): bool
    {
        return $option === STREAM_OPTION_READ_TIMEOUT;
    }

    public function stream_read(int $count): string
    {
        $chunk = substr($this->bytes, 0, $count);
        $this->bytes = substr($this->bytes, strlen($chunk));
        return $chunk;
    }

    public function stream_eof(): bool
    {
        return $this->bytes === '';
    }
}

final class SmtpRefusesTimeoutStream extends SmtpReplyFixtureStream
{
    public function stream_set_option(int $option, int $arg1, ?int $arg2): bool
    {
        return false;
    }
}

final class SmtpThrowsOnReadStream extends SmtpReplyFixtureStream
{
    public function stream_read(int $count): string
    {
        throw new RuntimeException('fixture read failed');
    }
}

final class SmtpThrowsOnTimeoutRestoreStream extends SmtpReplyFixtureStream
{
    private int $calls = 0;

    public function stream_set_option(int $option, int $arg1, ?int $arg2): bool
    {
        ++$this->calls;
        if ($this->calls > strlen("250 ok\r\n")) {
            throw new RuntimeException('fixture timeout restore failed');
        }
        return parent::stream_set_option($option, $arg1, $arg2);
    }
}

test('SMTP reply reader refuses stream configuration and read failures without leaking application error handlers', function (): void {
    $handler = static fn (): bool => true;
    set_error_handler($handler, E_WARNING);
    try {
        foreach ([
            'smtprefusetimeout' => [SmtpRefusesTimeoutStream::class, ''],
            'smtpthrowsread' => [SmtpThrowsOnReadStream::class, ''],
            'smtpthrowsrestore' => [SmtpThrowsOnTimeoutRestoreStream::class, "250 ok\r\n"],
            'smtpvalidreply' => [SmtpReplyFixtureStream::class, "250 ok\r\n"],
        ] as $scheme => [$class, $expected]) {
            if (!stream_wrapper_register($scheme, $class)) {
                throw new RuntimeException('Cannot register reply fixture.');
            }
            try {
                $stream = fopen($scheme . '://fixture', 'rb');
                if ($stream === false) {
                    throw new RuntimeException('Cannot open reply fixture.');
                }
                try {
                    expect(ReplyReader::read($stream, 1, 1))->toBe($expected);
                    $current = set_error_handler(static fn (): bool => true, E_WARNING);
                    restore_error_handler();
                    expect($current)->toBe($handler);
                    expect(is_resource($stream))->toBeTrue();
                } finally {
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

test('an expired response budget never consumes pending socket bytes', function (): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    if ($pair === false) {
        throw new RuntimeException('Cannot create reply fixture socket.');
    }
    [$reader, $writer] = $pair;
    try {
        fwrite($writer, "250 pending\r\n");
        expect(ReplyReader::read($reader, 1, 0))->toBe('');
        expect(ReplyReader::read($reader, 1, 1))->toBe("250 pending\r\n");
    } finally {
        fclose($reader);
        fclose($writer);
    }
});

test('reader restores the normal socket timeout after a successful response', function (): void {
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    if ($pair === false) {
        throw new RuntimeException('Cannot create reply fixture socket.');
    }
    [$reader, $writer] = $pair;
    try {
        fwrite($writer, "250 ready\r\n");
        expect(ReplyReader::read($reader, 3, 1))->toBe("250 ready\r\n");
        // The remaining reply budget is below one second. A later read
        // belongs to the caller and should instead have the normal timeout.
        $start = hrtime(true);
        expect(fgetc($reader))->toBeFalse();
        $elapsed = (hrtime(true) - $start) / 1_000_000_000;
        expect($elapsed)->toBeGreaterThan(2.0);
        expect($elapsed)->toBeLessThan(6.0);
        expect(stream_get_meta_data($reader)['timed_out'])->toBeTrue();
    } finally {
        fclose($reader);
        fclose($writer);
    }
});


test('only an expected SASL challenge may exceed the ordinary SMTP response line limit', function (): void {
    // 12,288 is a local wire-line budget including the reply prefix and CRLF.
    // 12,280 base64 octets fit; another four would exceed it.
    $challenge = '334 ' . str_repeat('AAAA', 3070) . "\r\n";
    expect(strlen($challenge))->toBe(12286);
    expect(readSocketReply($challenge, true))->toBe($challenge);
    expect(readSocketReply($challenge))->toBe('');
    expect(readSocketReply('334 ' . str_repeat('AAAA', 3071) . "\r\n", true))->toBe('');
    expect(readSocketReply('235 ' . str_repeat('x', 507) . "\r\n", true))->toBe('');
    expect(readSocketReply("334-first\r\n" . $challenge, true))->toBe('');
});

test('SASL challenges must contain canonical base64 or an empty challenge', function (): void {
    foreach (["334 \r\n", "334 YQ==\r\n", "334 YWI=\r\n", "334 YWJj\r\n"] as $reply) {
        expect(\Componenta\Mail\PHPMailer\Internal\AuthChallenge::isValid($reply))->toBeTrue();
    }
    foreach ([
        "334\r\n", "334 YQ\r\n", "334 Y=Q=\r\n", "334 YQ==!\r\n",
        "334 YQ== \r\n", "334 Y Q==\r\n", "334 YQ==\t\r\n",
        "334 YQ==\r\n334 YQ==\r\n", "334- YQ==\r\n334 YQ==\r\n",
        "235 YQ==\r\n", "334 YQ==", "334 YQ===\r\n",
    ] as $reply) {
        expect(\Componenta\Mail\PHPMailer\Internal\AuthChallenge::isValid($reply))->toBeFalse();
    }
});


test('SASL reply framing enforces the exact extended octet boundary independently of Base64 decoding', function (): void {
    // ReplyReader validates SMTP framing; AuthChallenge separately validates
    // the SASL payload, whose encoded length is always a multiple of four.
    $line = '334 ' . str_repeat('A', 12282) . "\r\n";
    expect(strlen($line))->toBe(12288);
    expect(readSocketReply($line, true))->toBe($line);
    expect(readSocketReply('334 ' . str_repeat('A', 12283) . "\r\n", true))->toBe('');
    expect(\Componenta\Mail\PHPMailer\Internal\AuthChallenge::isValid($line))->toBeFalse();
});
