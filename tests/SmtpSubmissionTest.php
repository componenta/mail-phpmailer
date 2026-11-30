<?php

declare(strict_types=1);

use Componenta\Mail\{Address, Body, Envelope, Message, RecipientStatus, SendResult};
use Componenta\Mail\Exception\{TransportException, UnsupportedFeatureException};
use Componenta\Mail\PHPMailer\{Encryption, SmtpConfig, SmtpCredentials, SmtpMailer};
use Componenta\Mail\PHPMailer\Internal\{CheckedSmtp, MimeEncoder, SmtpTransaction};
use PHPMailer\PHPMailer\SMTP;

/**
 * Execute the real adapter inside the Pest process so its network code is
 * covered and mutated. Only the loopback server is a subprocess.
 *
 * @return array{result: ?SendResult, error: ?Throwable, commands: list<string>, wire: string}
 */
function submitToFixture(
    array $options = [],
    ?Message $message = null,
    ?Envelope $envelope = null,
    Encryption $encryption = Encryption::None,
    bool $authenticate = false,
    bool $trust = true,
    string $host = '127.0.0.1',
    ?Closure $submit = null,
): array {
    $process = proc_open(
        ['python3', __DIR__ . '/serve.py', json_encode($options === [] ? new stdClass() : $options, JSON_THROW_ON_ERROR)],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        __DIR__,
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot start SMTP fixture.');
    }
    fclose($pipes[0]);
    try {
        stream_set_timeout($pipes[1], 10);
        stream_set_timeout($pipes[2], 10);
        $ready = fgets($pipes[1]);
        if ($ready === false) {
            throw new RuntimeException('SMTP fixture did not start.');
        }
        $config = json_decode($ready, true, flags: JSON_THROW_ON_ERROR);
        $result = null;
        $error = null;
        try {
            $mailer = new SmtpMailer(new SmtpConfig(
                host: $host,
                encryption: $encryption,
                port: $config['port'],
                credentials: $authenticate ? new SmtpCredentials('test-user', 'test-password') : null,
                timeout: 1,
                helo: 'test.example.org',
                caFile: $trust ? $config['ca'] : null,
            ));
            $message ??= new Message(
                new Address('from@example.org'),
                'Test',
                Body::plain('Hello'),
                [new Address('to@example.org')],
                cc: [new Address('cc@example.org')],
                bcc: [new Address('hidden@example.org')],
            );
            $result = $submit === null ? $mailer->send($message, $envelope) : $submit($config['port'], $message, $envelope ?? $message->envelope());
        } catch (Throwable $e) {
            $error = $e;
        }
        $line = fgets($pipes[1]);
        if ($line === false) {
            throw new RuntimeException('SMTP fixture did not report its transcript.');
        }
        $report = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        if ($report['errors'] !== []) {
            throw new RuntimeException('SMTP fixture failed: ' . implode(', ', $report['errors']));
        }
        $wire = base64_decode($report['wire'], true);
        if ($wire === false) {
            throw new RuntimeException('SMTP fixture emitted invalid base64.');
        }
        return ['result' => $result, 'error' => $error, 'commands' => $report['commands'], 'wire' => $wire];
    } finally {
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_terminate($process);
        proc_close($process);
    }
}

/** @return array<string, string> */
function fixtureOutcomes(array $submission): array
{
    expect($submission['error'])->toBeNull();
    expect($submission['result'])->toBeInstanceOf(SendResult::class);
    $outcomes = [];
    foreach ($submission['result']->recipients as $r) {
        $outcomes[$r->recipient->email] = $r->status->value;
    }
    return $outcomes;
}

test('real SMTP submission records accepted recipients, transport id and hidden headers', function (): void {
    $submission = submitToFixture();
    expect(fixtureOutcomes($submission))->toBe([
        'to@example.org' => 'accepted', 'cc@example.org' => 'accepted', 'hidden@example.org' => 'accepted',
    ])->and($submission['result']->transportId)->toBe('TEST123');
    expect($submission['commands'])->toContain("MAIL FROM:<from@example.org>\r\n", "RCPT TO:<hidden@example.org>\r\n", "DATA\r\n", "QUIT\r\n");
    expect($submission['wire'])->not->toContain('hidden@example.org', 'Bcc:');
});

test('real SMTP submission preserves per-recipient rejection and aborts when all rejected', function (): void {
    $submission = submitToFixture(['replies' => ['cc@example.org' => "450 later\r\n", 'hidden@example.org' => "550 denied\r\n"]]);
    expect(fixtureOutcomes($submission))->toBe([
        'to@example.org' => 'accepted', 'cc@example.org' => 'temporary_failure', 'hidden@example.org' => 'permanent_failure',
    ]);
    $submission = submitToFixture(['replies' => array_fill_keys(['to@example.org', 'cc@example.org', 'hidden@example.org'], "550 denied\r\n")]);
    expect(fixtureOutcomes($submission))->toBe(array_fill_keys(['to@example.org', 'cc@example.org', 'hidden@example.org'], 'permanent_failure'));
    expect($submission['commands'])->not->toContain("DATA\r\n");
});

test('real SMTP DATA outcomes distinguish explicit rejection from lost confirmation', function (): void {
    foreach ([
        [['data_reply' => "451 later\r\n"], 'temporary_failure'],
        [['final' => "550 denied\r\n"], 'permanent_failure'],
        [['final' => "450 later\r\n"], 'temporary_failure'],
        [['final' => null], 'unknown'],
        [['final' => '250'], 'unknown'],
        [['data_reply' => null], 'temporary_failure'],
    ] as [$options, $status]) {
        $submission = submitToFixture($options);
        expect(fixtureOutcomes($submission))->toBe(array_fill_keys(['to@example.org', 'cc@example.org', 'hidden@example.org'], $status));
        expect($submission['result']->transportId)->toBeNull();
    }
});

test('real SMTP connection shutdown preserves earlier rejection before DATA', function (): void {
    $submission = submitToFixture(['replies' => ['to@example.org' => "550 denied\r\n", 'cc@example.org' => "421 closing\r\n"]]);
    expect(fixtureOutcomes($submission))->toBe([
        'to@example.org' => 'permanent_failure', 'cc@example.org' => 'temporary_failure', 'hidden@example.org' => 'temporary_failure',
    ]);
    expect($submission['commands'])->not->toContain("DATA\r\n");
    $submission = submitToFixture(['replies' => ['mail' => "550 denied\r\n"]]);
    expect(fixtureOutcomes($submission))->toBe(array_fill_keys(['to@example.org', 'cc@example.org', 'hidden@example.org'], 'permanent_failure'));
    expect($submission['commands'])->not->toContain("RCPT TO:<to@example.org>\r\n", "DATA\r\n");
});

test('real SMTP uses explicit reverse path and checks SMTPUTF8 capabilities', function (): void {
    $message = new Message(new Address('from@example.org'), 'Test', Body::plain('x'), [new Address('visible@example.org')]);
    $envelope = new Envelope(null, [new Address('ü@example.org')]);
    $submission = submitToFixture([], $message, $envelope);
    expect($submission['error'])->toBeInstanceOf(UnsupportedFeatureException::class);
    expect($submission['commands'])->not->toContain("MAIL FROM:<> SMTPUTF8 BODY=8BITMIME\r\n");
    $submission = submitToFixture(['utf8' => true, 'eightbit' => false], $message, $envelope);
    expect($submission['error'])->toBeInstanceOf(UnsupportedFeatureException::class);
    $submission = submitToFixture(['utf8' => true], $message, $envelope);
    expect(fixtureOutcomes($submission))->toBe(['ü@example.org' => 'accepted']);
    expect($submission['commands'])->toContain("MAIL FROM:<> SMTPUTF8 BODY=8BITMIME\r\n", "RCPT TO:<ü@example.org>\r\n");
    expect($submission['wire'])->toContain("To: visible@example.org\r\n")->not->toContain('ü@example.org');
});

test('real SMTP greeting fallback rejects malformed or temporary replies', function (): void {
    $submission = submitToFixture(['ehlo_reply' => "502 not implemented\r\n"]);
    expect(fixtureOutcomes($submission))->toHaveCount(3);
    expect($submission['commands'])->toContain("HELO test.example.org\r\n");
    $submission = submitToFixture(['ehlo_reply' => "450 unavailable\r\n"]);
    expect($submission['error'])->toBeInstanceOf(TransportException::class);
    expect($submission['commands'])->not->toContain("HELO test.example.org\r\n", "MAIL FROM:<from@example.org>\r\n");
});

test('real SMTP STARTTLS cannot silently downgrade', function (): void {
    $submission = submitToFixture(encryption: Encryption::StartTls);
    expect($submission['error'])->toBeInstanceOf(TransportException::class);
    expect($submission['commands'])->not->toContain("MAIL FROM:<from@example.org>\r\n", "AUTH PLAIN\r\n");
});

test('real SMTP TLS verifies peer and hostname before authentication', function (): void {
    $submission = submitToFixture(['tls' => true, 'auth' => true], encryption: Encryption::StartTls, authenticate: true, host: 'localhost');
    expect(fixtureOutcomes($submission))->toBe(array_fill_keys(['to@example.org', 'cc@example.org', 'hidden@example.org'], 'accepted'));
    expect($submission['commands'])->toContain("STARTTLS\r\n", "AUTH PLAIN\r\n");
    $warnings = [];
    $handler = static function (int $severity, string $message) use (&$warnings): bool {
        $warnings[] = $message;
        return true;
    };
    set_error_handler($handler, E_WARNING);
    try {
        $submission = submitToFixture(['tls' => true, 'auth' => true], encryption: Encryption::StartTls, authenticate: true, trust: false, host: 'localhost');
        expect($submission['error'])->toBeInstanceOf(TransportException::class);
        expect($submission['commands'])->not->toContain("AUTH PLAIN\r\n");
        expect($warnings)->toBe([]);
        $current = set_error_handler(static fn(): bool => true, E_WARNING);
        restore_error_handler();
        expect($current)->toBe($handler);
    } finally {
        restore_error_handler();
    }
    $submission = submitToFixture(['tls' => true, 'auth' => true], encryption: Encryption::StartTls, authenticate: true);
    expect($submission['error'])->toBeInstanceOf(TransportException::class);
    expect($submission['commands'])->not->toContain("AUTH PLAIN\r\n");
});

test('real SMTP implicit TLS and rejected credentials', function (): void {
    $submission = submitToFixture(['tls' => true, 'auth' => true, 'implicit' => true], encryption: Encryption::ImplicitTls, authenticate: true, host: 'localhost');
    expect(fixtureOutcomes($submission))->toBe(array_fill_keys(['to@example.org', 'cc@example.org', 'hidden@example.org'], 'accepted'));
    expect($submission['commands'])->not->toContain("STARTTLS\r\n")->and($submission['commands'])->toContain("AUTH PLAIN\r\n");
    $submission = submitToFixture(['tls' => true, 'auth' => true, 'auth_ok' => false], encryption: Encryption::StartTls, authenticate: true, host: 'localhost');
    expect($submission['error'])->toBeInstanceOf(TransportException::class);
    expect($submission['commands'])->toContain("AUTH PLAIN\r\n")->and($submission['commands'])->not->toContain("MAIL FROM:<from@example.org>\r\n");
});

test('real SMTP final acceptance is not lost due to cleanup or malformed transaction id', function (): void {
    $submission = submitToFixture(['quit_reply' => null]);
    expect(fixtureOutcomes($submission))->toBe(array_fill_keys(['to@example.org', 'cc@example.org', 'hidden@example.org'], 'accepted'));
    expect($submission['result']->transportId)->toBe('TEST123');
    $submission = submitToFixture(['final' => "250 OK id=invalid id\r\n"]);
    expect(fixtureOutcomes($submission))->toHaveCount(3);
    expect($submission['result']->transportId)->toBeNull();
});


test('SMTP cleanup only sends QUIT after a synchronized response', function (): void {
    foreach ([
        ['mail' => "450 later\r\n"],
        ['mail' => "550 rejected\r\n"],
    ] as $replies) {
        $submission = submitToFixture(['replies' => $replies]);
        expect(fixtureOutcomes($submission))->toHaveCount(3);
        expect($submission['commands'])->toContain("QUIT\r\n")->not->toContain("DATA\r\n");
    }
    foreach (["421 closing\r\n", "354 unexpected\r\n", "250 invalid\x1b\r\n", null] as $reply) {
        $submission = submitToFixture(['replies' => ['mail' => $reply], 'hold_421' => true]);
        expect(fixtureOutcomes($submission))->toBe(array_fill_keys(['to@example.org', 'cc@example.org', 'hidden@example.org'], 'temporary_failure'));
        expect($submission['commands'])->not->toContain("QUIT\r\n", "DATA\r\n", "RCPT TO:<to@example.org>\r\n");
    }
    foreach (["450 later\r\n", "550 denied\r\n", "421 closing\r\n"] as $reply) {
        $submission = submitToFixture(['final' => $reply, 'hold_421' => true]);
        expect(fixtureOutcomes($submission))->toHaveCount(3);
        expect(in_array("QUIT\r\n", $submission['commands'], true))->toBe(!str_starts_with($reply, '421'));
    }
    foreach (["250-continued\r\n", "250 bad\0\r\n", "354 unexpected\r\n"] as $reply) {
        $submission = submitToFixture(['final' => $reply]);
        expect(fixtureOutcomes($submission))->toBe(array_fill_keys(['to@example.org', 'cc@example.org', 'hidden@example.org'], 'unknown'));
        expect($submission['commands'])->not->toContain("QUIT\r\n");
    }
});

test('RCPT rejection preserves earlier outcomes and stops on service shutdown', function (): void {
    $submission = submitToFixture(['replies' => ['to@example.org' => "550 denied\r\n", 'cc@example.org' => "421 closing\r\n"], 'hold_421' => true]);
    expect(fixtureOutcomes($submission))->toBe([
        'to@example.org' => 'permanent_failure', 'cc@example.org' => 'temporary_failure', 'hidden@example.org' => 'temporary_failure',
    ]);
    expect($submission['commands'])->not->toContain("RCPT TO:<hidden@example.org>\r\n", "DATA\r\n", "QUIT\r\n");
    foreach ([420, 422] as $code) {
        $submission = submitToFixture(['replies' => ['cc@example.org' => "$code later\r\n"]]);
        expect(fixtureOutcomes($submission))->toBe([
            'to@example.org' => 'accepted', 'cc@example.org' => 'temporary_failure', 'hidden@example.org' => 'accepted',
        ]);
    }
    $submission = submitToFixture(['replies' => ['cc@example.org' => "354 unexpected\r\n"]]);
    expect(fixtureOutcomes($submission))->toBe(array_fill_keys(['to@example.org', 'cc@example.org', 'hidden@example.org'], 'temporary_failure'));
    expect($submission['commands'])->not->toContain("RCPT TO:<hidden@example.org>\r\n", "DATA\r\n");
    $submission = submitToFixture(['replies' => array_fill_keys(['to@example.org', 'cc@example.org', 'hidden@example.org'], "550 denied\r\n")]);
    expect(fixtureOutcomes($submission))->toHaveCount(3);
    expect($submission['commands'])->toContain("QUIT\r\n");
});

test('greeting and EHLO compatibility are restricted to complete recognized responses', function (): void {
    foreach ([500, 502, 504] as $code) {
        $submission = submitToFixture(['ehlo_reply' => "$code unavailable\r\n"]);
        expect(fixtureOutcomes($submission))->toHaveCount(3);
        expect($submission['commands'])->toContain("HELO test.example.org\r\n");
    }
    foreach ([499, 501, 503, 505] as $code) {
        $submission = submitToFixture(['ehlo_reply' => "$code unavailable\r\n"]);
        expect($submission['error'])->toBeInstanceOf(TransportException::class);
        expect($submission['commands'])->not->toContain("HELO test.example.org\r\n");
    }
    foreach (["220", "554 rejected\r\n", "220 bad\0\r\n"] as $greeting) {
        $submission = submitToFixture(['greeting' => $greeting]);
        expect($submission['error'])->toBeInstanceOf(TransportException::class);
        expect($submission['commands'])->not->toContain("EHLO test.example.org\r\n");
    }
});

test('international envelope sender is preserved on the wire', function (): void {
    $message = new Message(new Address('from@example.org'), 'Test', Body::plain('x'), [new Address('to@example.org')]);
    $envelope = new Envelope(new Address('отправитель@example.org'), [new Address('recipient@example.org')]);
    $submission = submitToFixture(['utf8' => true], $message, $envelope);
    expect(fixtureOutcomes($submission))->toBe(['recipient@example.org' => 'accepted']);
    expect($submission['commands'])->toContain("MAIL FROM:<отправитель@example.org> SMTPUTF8 BODY=8BITMIME\r\n");
});

test('STARTTLS refusal prevents authentication and TLS 1.2 and 1.3 are supported', function (): void {
    $submission = submitToFixture(
        ['tls' => true, 'auth' => true, 'starttls_reply' => "454 TLS unavailable\r\n"],
        encryption: Encryption::StartTls, authenticate: true, host: 'localhost',
    );
    expect($submission['error'])->toBeInstanceOf(TransportException::class);
    expect($submission['commands'])->toContain("STARTTLS\r\n")
        ->not->toContain("AUTH PLAIN\r\n", "MAIL FROM:<from@example.org>\r\n");
    foreach (['1.2', '1.3'] as $version) {
        foreach ([Encryption::StartTls, Encryption::ImplicitTls] as $mode) {
            $submission = submitToFixture(
                ['tls' => true, 'auth' => true, 'tls_version' => $version, 'implicit' => $mode === Encryption::ImplicitTls],
                encryption: $mode, authenticate: true, host: 'localhost',
            );
            expect(fixtureOutcomes($submission))->toBe(array_fill_keys(['to@example.org', 'cc@example.org', 'hidden@example.org'], 'accepted'));
        }
    }
});


/** Fail a real socket write on a chosen SMTP command; no SMTP method is mocked. */
final class SmtpFaultWriteFilter extends php_user_filter
{
    public function filter($in, $out, &$consumed, bool $closing): int
    {
        while ($bucket = stream_bucket_make_writeable($in)) {
            if (str_starts_with($bucket->data, $this->params)) {
                throw new RuntimeException('simulated transport write failure');
            }
            $consumed += $bucket->dataLength;
            stream_bucket_append($out, $bucket);
        }
        return PSFS_PASS_ON;
    }
}

/** Exercise a negotiated, real connection with a deterministic write failure. */
function submissionWithWriteFault(string $command, array $options = []): array
{
    if (!in_array('componenta.mail.smtp.writefault', stream_get_filters(), true)) {
        if (!stream_filter_register('componenta.mail.smtp.writefault', SmtpFaultWriteFilter::class)) {
            throw new RuntimeException('Cannot register test write filter.');
        }
    }
    return submitToFixture($options, submit: static function (int $port, Message $message, Envelope $envelope) use ($command): SendResult {
        $smtp = new CheckedSmtp();
        $smtp->setTimeout(1);
        $smtp->Timelimit = 1;
        if (!$smtp->connect('127.0.0.1', $port, 1) || !$smtp->hello('test.example.org')) {
            $smtp->close();
            throw new RuntimeException('Cannot establish fixture SMTP session.');
        }
        try {
            $connection = (new ReflectionProperty(SMTP::class, 'smtp_conn'))->getValue($smtp);
            if (!is_resource($connection)) {
                throw new RuntimeException('Fixture connection is not a stream.');
            }
            $filter = stream_filter_append($connection, 'componenta.mail.smtp.writefault', STREAM_FILTER_WRITE, $command);
            if ($filter === false) {
                throw new RuntimeException('Cannot install fault filter.');
            }
            return SmtpTransaction::submit($smtp, $envelope, (new MimeEncoder())->encode($message, $envelope));
        } finally {
            $smtp->close();
        }
    });
}

test('SMTP write exception before any recipient decision is a sanitized pre-handoff failure', function (): void {
    foreach (['MAIL FROM:', 'RCPT TO:<to@example.org>'] as $command) {
        $submission = submissionWithWriteFault($command);
        expect($submission['error'])->toBeInstanceOf(TransportException::class);
        expect($submission['error']->getMessage())->not->toContain('simulated transport write failure');
        expect($submission['commands'])->not->toContain("DATA\r\n", "QUIT\r\n");
        expect($submission['wire'])->toBe('');
    }
});

test('SMTP write exceptions after recipient decisions preserve the exact known outcomes', function (): void {
    $submission = submissionWithWriteFault('RCPT TO:<cc@example.org>', ['replies' => ['to@example.org' => "550 denied\r\n"]]);
    expect(fixtureOutcomes($submission))->toBe([
        'to@example.org' => 'permanent_failure', 'cc@example.org' => 'temporary_failure', 'hidden@example.org' => 'temporary_failure',
    ]);
    expect($submission['commands'])->not->toContain("DATA\r\n", "QUIT\r\n");
    $submission = submissionWithWriteFault('RCPT TO:<cc@example.org>');
    expect(fixtureOutcomes($submission))->toBe(array_fill_keys(['to@example.org', 'cc@example.org', 'hidden@example.org'], 'temporary_failure'));
    $submission = submissionWithWriteFault('RCPT TO:<hidden@example.org>', ['replies' => ['cc@example.org' => "550 denied\r\n"]]);
    expect(fixtureOutcomes($submission))->toBe([
        'to@example.org' => 'temporary_failure', 'cc@example.org' => 'permanent_failure', 'hidden@example.org' => 'temporary_failure',
    ]);
    expect($submission['commands'])->not->toContain("DATA\r\n", "QUIT\r\n");
});

test('SMTP write exceptions distinguish failures before and during the DATA terminator', function (): void {
    foreach (["DATA\r\n", 'Date:'] as $command) {
        $submission = submissionWithWriteFault($command, ['replies' => ['hidden@example.org' => "550 denied\r\n"]]);
        expect(fixtureOutcomes($submission))->toBe([
            'to@example.org' => 'temporary_failure', 'cc@example.org' => 'temporary_failure', 'hidden@example.org' => 'permanent_failure',
        ]);
        expect($submission['commands'])->not->toContain("QUIT\r\n");
    }
    $submission = submissionWithWriteFault(".\r\n", ['replies' => ['hidden@example.org' => "550 denied\r\n"]]);
    expect(fixtureOutcomes($submission))->toBe([
        'to@example.org' => 'unknown', 'cc@example.org' => 'unknown', 'hidden@example.org' => 'permanent_failure',
    ]);
    expect($submission['commands'])->not->toContain("QUIT\r\n");
});

test('MAIL FROM temporary replies adjacent to service-shutdown code still permit orderly QUIT', function (): void {
    foreach ([420, 422] as $code) {
        $submission = submitToFixture(['replies' => ['mail' => "$code retry\r\n"]]);
        expect(fixtureOutcomes($submission))->toBe(array_fill_keys(['to@example.org', 'cc@example.org', 'hidden@example.org'], 'temporary_failure'));
        expect($submission['commands'])->toContain("QUIT\r\n");
    }
});
