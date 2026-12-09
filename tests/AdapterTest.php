<?php

declare(strict_types=1);

use Componenta\Mail\{Address, Attachment, Body, Envelope, Headers, Message};
use Componenta\Mail\Exception\{InvalidMessageException, UnsupportedFeatureException};
use Componenta\Mail\PHPMailer\{Encryption, SmtpConfig, SmtpCredentials};
use Componenta\Mail\PHPMailer\Internal\{MimeEncoder, Reply};
use Componenta\Mail\RecipientStatus;
use PHPMailer\PHPMailer\PHPMailer;

test('configuration defaults to required TLS and rejects injection and plaintext authentication', function (): void {
    expect((new SmtpConfig('smtp.example.org'))->encryption)->toBe(Encryption::StartTls);
    foreach (['', 'ssl://host', 'host:465', 'a;b', "a\r\nEHLO b", '-host', 'host.'] as $host) {
        expect(fn () => new SmtpConfig($host))->toThrow(InvalidMessageException::class);
    }
    expect(fn () => new SmtpConfig('localhost', port: 0))->toThrow(InvalidMessageException::class);
    expect(fn () => new SmtpConfig('localhost', timeout: 0))->toThrow(InvalidMessageException::class);
    expect(fn () => new SmtpConfig('localhost', Encryption::None, credentials: new SmtpCredentials('a', 'secret')))
        ->toThrow(InvalidMessageException::class);
    expect(fn () => new SmtpConfig('localhost', helo: "localhost\r\nMAIL FROM:<x>"))->toThrow(InvalidMessageException::class);
    expect(fn () => new SmtpCredentials('', 'p'))->toThrow(InvalidMessageException::class);
    expect(fn () => new SmtpCredentials('u', "p\0"))->toThrow(InvalidMessageException::class);
    $credentials = new SmtpCredentials('alice', 'very-secret');
    expect($credentials->password())->toBe('very-secret')
        ->and($credentials->__debugInfo())->toBe(['username' => '[redacted]', 'password' => '[redacted]']);
    expect(fn () => serialize($credentials))->toThrow(LogicException::class);
});

test('reply classification rejects incomplete or inconsistent replies', function (): void {
    foreach (['', '250', "250 OK", "250-\r\n", "250-hello\r\n550 final\r\n", "250foo\r\n", "250 OK\n"] as $bad) {
        expect(Reply::code($bad))->toBeNull();
    }
    expect(Reply::code("250-hello\r\n250 OK\r\n"))->toBe(250)
        ->and(Reply::code("550\r\n"))->toBe(550)
        ->and(Reply::rejection(450))->toBe(RecipientStatus::TemporaryFailure)
        ->and(Reply::rejection(550))->toBe(RecipientStatus::PermanentFailure)
        ->and(Reply::rejection(250))->toBeNull()
        ->and(Reply::rejection(null))->toBeNull();
});

test('MIME encoding preserves duplicate attachments, explicit alternatives and sender while hiding Bcc', function (): void {
    $file = new Attachment('résumé.txt', "abc\0", 'application/octet-stream');
    $message = new Message(
        new Address('from@example.org', 'Name'),
        'Subject',
        Body::html('<b>HTML</b>', ''),
        [new Address('to@example.org')],
        bcc: [new Address('secret@example.org')],
        sender: new Address('agent@example.org', 'Agent'),
        attachments: [$file, $file, new Attachment('zero.png', '0', 'image/png', 'a@example.org')],
        headers: new Headers(['X-Test' => 'trace']),
    );
    $wire = (new MimeEncoder())->encode($message, $message->envelope());
    expect($wire)->toContain('Sender: "Agent" <agent@example.org>', 'multipart/alternative', 'multipart/related', 'Content-ID: <a@example.org>', "x-test: trace")
        ->not->toContain('secret@example.org')->not->toContain('Bcc:')
        ->and(substr_count($wire, "filename*=UTF-8''r%C3%A9sum%C3%A9.txt"))->toBe(2);
});

test('case-distinct mailboxes are preserved and unsupported MIME structures rejected without changing the global validator', function (): void {
    $original = PHPMailer::$validator;
    $from = new Address('from@example.org');
    $encoder = new MimeEncoder();
    $message = new Message($from, 'x', Body::plain('x'), [new Address('User@example.org'), new Address('user@example.org')]);
    $wire = $encoder->encode($message, $message->envelope());
    expect($wire)->toContain('User@example.org', 'user@example.org');
    expect(PHPMailer::$validator)->toBe($original);
    $message = new Message($from, 'x', Body::plain('x'), [new Address('user@example.org')], attachments: [new Attachment('x.eml', 'x', 'message/rfc822')]);
    expect(fn () => $encoder->encode($message, $message->envelope()))->toThrow(UnsupportedFeatureException::class);
});

test('SMTPUTF8 MIME keeps addresses intact and quotes names via encoded words', function (): void {
    $message = new Message(new Address('é@example.org', 'Å, B'), 'Привет', Body::plain('0'), [new Address('user@example.org')]);
    $wire = (new MimeEncoder())->encode($message, new Envelope(null, [new Address('ü@example.org')]));
    expect($wire)->toContain('<é@example.org>', '=?UTF-8?B?', 'MA==')
        ->not->toContain('ü@example.org')->not->toContain("From: Å, B");
});

test('RFC 2047 words and lines stay within limits and literal encoded words remain literal', function (): void {
    $from = new Address('from@example.org', str_repeat('Ж', 80) . ', B');
    $subject = ' ' . str_repeat('Long ASCII ', 120) . ' =?UTF-8?B?dGVzdA==?= ';
    $message = new Message($from, $subject, Body::plain('x'), [new Address('to@example.org')],
        headers: new Headers(['X-Long' => str_repeat('🧪', 120)]));
    $wire = (new MimeEncoder())->encode($message, $message->envelope());
    [$headers] = explode("\r\n\r\n", $wire, 2);
    foreach (explode("\r\n", $headers) as $line) {
        if (str_contains($line, '=?')) {
            expect(strlen($line))->toBeLessThanOrEqual(76);
            preg_match_all('/=\?UTF-8\?B\?[^?]+\?=/', $line, $matches);
            foreach ($matches[0] as $word) {
                expect(strlen($word))->toBeLessThanOrEqual(75);
            }
        }
    }
    preg_match('/(?:\A|\r\n)Subject:([^\r\n]*(?:\r\n [^\r\n]*)*)/', $headers, $match);
    preg_match_all('/=\?UTF-8\?B\?([^?]+)\?=/', $match[1], $encoded);
    expect(implode('', array_map('base64_decode', $encoded[1])))->toBe($subject);
});

test('MIME preparation does not change PHPMailer static validator or line ending state', function (): void {
    $validator = PHPMailer::$validator;
    $lineEnding = PHPMailer::getLE();
    $outside = new class extends PHPMailer {
        public static function changeLineEnding(string $value): void
        {
            static::setLE($value);
        }
    };
    try {
        PHPMailer::$validator = static fn(string $address): bool => false;
        $outside::changeLineEnding("\n");
        $message = new Message(new Address('é@example.org'), 'x', Body::plain('x'), [new Address('🙂@example.org')]);
        $wire = (new MimeEncoder())->encode($message, $message->envelope());
        expect($wire)->toContain("To: 🙂@example.org\r\n");
        expect(PHPMailer::getLE())->toBe("\n");
        expect((PHPMailer::$validator)('any@example.org'))->toBeFalse();
    } finally {
        PHPMailer::$validator = $validator;
        $outside::changeLineEnding($lineEnding);
    }
});


test('configuration preserves explicit boundary values and safe defaults', function (): void {
    $default = new SmtpConfig('smtp.example.org');
    expect($default->port)->toBe(587)->and($default->timeout)->toBe(30)
        ->and($default->helo)->toBe('localhost')->and($default->credentials)->toBeNull()
        ->and($default->caFile)->toBeNull();
    $host = implode('.', [str_repeat('a', 63), str_repeat('b', 63), str_repeat('c', 63), str_repeat('d', 61)]);
    expect(strlen($host))->toBe(253);
    expect((new SmtpConfig($host, port: 65535, timeout: 3600))->host)->toBe($host);
    $config = new SmtpConfig('localhost', Encryption::None, port: 1, timeout: 1);
    expect($config->port)->toBe(1)->and($config->timeout)->toBe(1);
    expect(fn() => new SmtpConfig($host . 'd'))->toThrow(InvalidMessageException::class);
    expect(fn() => new SmtpConfig('localhost', port: 65536))->toThrow(InvalidMessageException::class);
    expect(fn() => new SmtpConfig('localhost', timeout: 3601))->toThrow(InvalidMessageException::class);
    $file = tempnam(sys_get_temp_dir(), 'mail-ca-');
    if ($file === false) {
        throw new RuntimeException('Cannot create CA fixture.');
    }
    try {
        $credentials = new SmtpCredentials('user', 'secret');
        $config = new SmtpConfig('localhost', Encryption::ImplicitTls, 465, $credentials, 1, 'test.example.org', $file);
        expect($config->caFile)->toBe($file)->and($config->credentials)->toBe($credentials);
        expect(fn() => new SmtpConfig('localhost', Encryption::None, caFile: $file))->toThrow(InvalidMessageException::class);
        foreach (['', "bad\0path", 'php://memory', dirname($file), $file . '.missing'] as $invalid) {
            expect(fn() => new SmtpConfig('localhost', caFile: $invalid))->toThrow(InvalidMessageException::class);
        }
    } finally {
        unlink($file);
    }
    expect(fn() => new SmtpCredentials('user', ''))->toThrow(InvalidMessageException::class);
    expect(fn() => new SmtpCredentials("user\0", 'password'))->toThrow(InvalidMessageException::class);
});

test('SMTP reply families include exact first and last codes', function (): void {
    foreach ([399, 600, null] as $code) {
        expect(Reply::rejection($code))->toBeNull();
    }
    foreach ([400, 401, 499] as $code) {
        expect(Reply::rejection($code))->toBe(RecipientStatus::TemporaryFailure);
    }
    foreach ([500, 501, 599] as $code) {
        expect(Reply::rejection($code))->toBe(RecipientStatus::PermanentFailure);
    }
});


test('SMTP reply parsing rejects control characters and malformed intermediate lines', function (): void {
    foreach ([
        "250 ok\0\r\n", "250 bad\x1b\r\n", "250 bad\x7f\r\n",
        "250-continue\r\ninvalid\r\n", "250-continue\r\n250done\r\n",
        "250 ok\r\n250 unsolicited\r\n", "600 invalid\r\n",
        "250-\r\n250-bad\r\n", "250 ok\r\r\n",
    ] as $bad) {
        expect(Reply::code($bad))->toBeNull();
    }
    expect(Reply::code("250\tbad\r\n"))->toBeNull();
    expect(Reply::code("250 OK\ttext\r\n"))->toBe(250);
    expect(Reply::code("250 OK – принято\r\n"))->toBe(250);
});

test('MIME refuses unsupported encapsulated types and overlong field names before submission', function (): void {
    $from = new Address('from@example.org');
    $to = [new Address('to@example.org')];
    $encoder = new MimeEncoder();
    $message = new Message($from, 'subject', Body::plain('body'), $to,
        attachments: [new Attachment('nested.mime', 'opaque data', 'multipart/mixed')]);
    expect(fn () => $encoder->encode($message, $message->envelope()))->toThrow(UnsupportedFeatureException::class);

    $message = new Message($from, 'subject', Body::plain('body'), $to,
        headers: new Headers(['X-' . str_repeat('a', 997) => 'data']));
    expect(fn () => $encoder->encode($message, $message->envelope()))->toThrow(UnsupportedFeatureException::class);
});


test('unstructured headers preserve short ASCII and fold before the encoded-word line limit', function (): void {
    $from = new Address('from@example.org');
    $to = [new Address('to@example.org')];
    $encoder = new MimeEncoder();
    foreach (['', ' ', '  x  ', '=?UTF-8?B?eA==?=', str_repeat('a', 67), str_repeat('a', 68), str_repeat('a', 69), 'Ж', str_repeat('é', 40)] as $subject) {
        $message = new Message($from, $subject, Body::plain('body'), $to);
        $wire = $encoder->encode($message, $message->envelope());
        [$headers] = explode("\r\n\r\n", $wire, 2);
        preg_match('/(?:\A|\r\n)Subject:([^\r\n]*(?:\r\n [^\r\n]*)*)/', $headers, $match);
        expect($match)->toHaveCount(2);
        if ($subject === '') {
            expect($match[1])->toBe('');
        } elseif ($subject === str_repeat('a', 67)) {
            // The complete ASCII field fits exactly on the 76-octet line.
            expect($match[1])->toBe(' ' . $subject);
        } else {
            preg_match_all('/=\?UTF-8\?B\?([^?]+)\?=/', $match[1], $encoded);
            expect(implode('', array_map('base64_decode', $encoded[1])))->toBe($subject);
        }
        foreach (explode("\r\n", 'Subject:' . $match[1]) as $line) {
            expect(strlen($line))->toBeLessThanOrEqual(76);
        }
    }
});

test('structured header values are preserved at the SMTP line limit and refused when unrepresentable', function (): void {
    $from = new Address('from@example.org');
    $to = [new Address('to@example.org')];
    $encoder = new MimeEncoder();
    $prefix = '<https://example.org/';
    $value = $prefix . str_repeat('a', 998 - strlen('list-help: ') - strlen($prefix) - 1) . '>';
    $message = new Message($from, 'subject', Body::plain('body'), $to,
        headers: new Headers(['List-Help' => $value]));
    $wire = $encoder->encode($message, $message->envelope());
    expect($wire)->toContain('list-help: ' . $value . "\r\n");
    foreach ([
        $value . 'x',
        '<https://example.org/помощь>',
        '=?UTF-8?B?eA==?=',
    ] as $invalid) {
        $message = new Message($from, 'subject', Body::plain('body'), $to,
            headers: new Headers(['List-Help' => $invalid]));
        expect(fn () => $encoder->encode($message, $message->envelope()))->toThrow(UnsupportedFeatureException::class);
    }
});


test('header writer returns complete independent header lines and enforces SMTP octet limits', function (): void {
    // Test the internal formatter boundary, not merely the secondary wire
    // validator: concatenated headers must never consume their neighbour.
    $name = 'list-help';
    $value = '<https://example.org/' . str_repeat('a', 998 - strlen($name) - 2 - strlen('<https://example.org/>')) . '>';
    expect(strlen($name . ': ' . $value))->toBe(998);
    $header = \Componenta\Mail\PHPMailer\Internal\HeaderWriter::supplemental($name, $value);
    expect($header)->toBe($name . ': ' . $value . "\r\n");
    foreach ([$value . 'x', $value . 'xxxx'] as $tooLong) {
        expect(fn () => \Componenta\Mail\PHPMailer\Internal\HeaderWriter::supplemental($name, $tooLong))
            ->toThrow(UnsupportedFeatureException::class);
    }
    expect(\Componenta\Mail\PHPMailer\Internal\HeaderWriter::supplemental('references', '<id@example.org>'))
        ->toBe("references: <id@example.org>\r\n");
});

test('internal MIME mailbox validation rejects malformed addresses using the core policy', function (): void {
    foreach (['not-an-address', 'a@', 'a..b@example.org', "a@example.org\r\nBcc: x", 'a@EXAMPLE.org'] as $invalid) {
        expect(\Componenta\Mail\PHPMailer\Internal\MimeMessage::validateAddress($invalid))->toBeFalse();
    }
    expect(\Componenta\Mail\PHPMailer\Internal\MimeMessage::validateAddress('é@example.org'))->toBeTrue();
});


test('generated message identity is independent of HTTP host and internal machine name', function (): void {
    $message = new Message(
        new Address('from@example.org'), 'subject', Body::plain('body'),
        [new Address('to@example.net')],
    );
    $encoder = new MimeEncoder();
    $hadServerName = array_key_exists('SERVER_NAME', $_SERVER);
    $original = $_SERVER['SERVER_NAME'] ?? null;
    try {
        $_SERVER['SERVER_NAME'] = 'request-controlled.example.net';
        $first = $encoder->encode($message, $message->envelope());
        $_SERVER['SERVER_NAME'] = 'internal-service.example.net';
        $second = $encoder->encode($message, $message->envelope());
        foreach ([$first, $second] as $wire) {
            expect(preg_match('/(?:\A|\r\n)Message-ID: <([^<>\s]+)@example\.org>\r\n/', $wire))->toBe(1);
            expect($wire)->not->toContain('request-controlled.example.net');
            expect($wire)->not->toContain('internal-service.example.net');
        }
        preg_match('/(?:\A|\r\n)Message-ID: ([^\r\n]+)/', $first, $firstId);
        preg_match('/(?:\A|\r\n)Message-ID: ([^\r\n]+)/', $second, $secondId);
        expect($firstId[1])->not->toBe($secondId[1]);
    } finally {
        if ($hadServerName) {
            $_SERVER['SERVER_NAME'] = $original;
        } else {
            unset($_SERVER['SERVER_NAME']);
        }
    }
});


test('header folding uses the recommended line budget without splitting mailbox syntax', function (): void {
    $mailbox = str_repeat('a', 60) . '@example.org';
    // A complete address line at exactly 76 octets fits with the field name.
    $line = \Componenta\Mail\PHPMailer\Internal\HeaderWriter::addresses('To', [[$mailbox, '']]);
    expect(strlen(rtrim($line, "\r\n")))->toBe(76);
    expect($line)->toBe('To: ' . $mailbox . "\r\n");
    // One more octet requires folding at the whitespace before the mailbox.
    $mailbox = str_repeat('a', 61) . '@example.org';
    expect(\Componenta\Mail\PHPMailer\Internal\HeaderWriter::addresses('To', [[$mailbox, '']]))
        ->toBe("To:\r\n " . $mailbox . "\r\n");
});


test('message identity uses every core-accepted sender domain without hostname reinterpretation', function (): void {
    $hadServerName = array_key_exists('SERVER_NAME', $_SERVER);
    $previous = $_SERVER['SERVER_NAME'] ?? null;
    try {
        $_SERVER['SERVER_NAME'] = 'private-host.example.net';
        $encoder = new MimeEncoder();
        foreach (['0', '123', '123.456', 'localhost', '127.0.0.1', 'xn--bcher-kva.example', 'example.org'] as $domain) {
            $message = new Message(
                new Address('from@' . $domain), 'subject', Body::plain('body'),
                [new Address('to@example.net')],
            );
            $wire = $encoder->encode($message, $message->envelope());
            expect(preg_match('/(?:\A|\r\n)Message-ID: <[^<>\s]+@' . preg_quote($domain, '/') . '>\r\n/', $wire))->toBe(1);
            expect($wire)->not->toContain('private-host.example.net');
            expect($wire)->not->toContain('localhost.localdomain');
        }
    } finally {
        if ($hadServerName) {
            $_SERVER['SERVER_NAME'] = $previous;
        } else {
            unset($_SERVER['SERVER_NAME']);
        }
    }
});


test('binary attachment bodies start after the blank line and end before the next MIME boundary', function (): void {
    $message = new Message(
        new Address('from@example.org'),
        'Attachment framing',
        Body::plain('body'),
        [new Address('to@example.org')],
        attachments: [
            new Attachment('empty.txt', ''),
            new Attachment('data.bin', "\x00\xffABC"),
        ],
    );
    $wire = (new MimeEncoder())->encode($message, $message->envelope());
    expect($wire)->toMatch('/ filename="empty\.txt"\r\n\r\n\r\n--[^\r\n]+\r\n/');
    expect($wire)->toMatch('/ filename="data\.bin"\r\n\r\nAP9BQkM=\r\n\r\n--[^\r\n]+--\r\n/');
});

test('attachment continuations contain complete UTF-8 characters and preserve literal punctuation', function (): void {
    $filename = str_repeat('é', 7) . '% ' . str_repeat('界', 7) . '.bin';
    $message = new Message(
        new Address('from@example.org'),
        'Attachment name',
        Body::plain('body'),
        [new Address('to@example.org')],
        attachments: [new Attachment($filename, 'bytes')],
    );
    $wire = (new MimeEncoder())->encode($message, $message->envelope());
    preg_match_all("/^ filename\\*([0-9]+)\\*=(?:UTF-8'')?([^\\r\\n;]+)/m", $wire, $parts, PREG_SET_ORDER);
    expect(count($parts))->toBeGreaterThan(1);
    $decoded = '';
    foreach ($parts as $index => [, $sequence, $value]) {
        expect((int) $sequence)->toBe($index);
        $segment = rawurldecode($value);
        expect(mb_check_encoding($segment, 'UTF-8'))->toBeTrue();
        $decoded .= $segment;
    }
    expect($decoded)->toBe($filename);
});

test('quoted ASCII and extended attachment parameters preserve their distinct wire forms', function (): void {
    $short = str_repeat('a', 60);
    $long = $short . 'a';
    $quoted = str_repeat('"', 32);
    $message = new Message(
        new Address('from@example.org'),
        'Attachment name length',
        Body::plain('body'),
        [new Address('to@example.org')],
        attachments: [
            new Attachment($short, ''),
            new Attachment($long, ''),
            new Attachment($quoted, ''),
        ],
    );
    $wire = (new MimeEncoder())->encode($message, $message->envelope());
    expect($wire)->toContain(' filename="' . $short . '"' . "\r\n")
        ->and($wire)->toContain(" filename*0*=UTF-8''" . str_repeat('a', 42) . ";\r\n filename*1*=" . str_repeat('a', 19))
        ->and($wire)->toContain(' filename="' . str_repeat('\"', 32) . '"' . "\r\n");
});
