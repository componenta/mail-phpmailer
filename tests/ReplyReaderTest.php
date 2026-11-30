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
