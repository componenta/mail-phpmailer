<?php

declare(strict_types=1);

use Componenta\Mail\PHPMailer\Internal\ReplyReader;

/** Exercise real blocking socket I/O, not a mocked SMTP response parser. */
function readSocketReply(string $wire): string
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
        return ReplyReader::read($reader, 1, 1);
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
