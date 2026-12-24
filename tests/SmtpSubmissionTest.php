<?php

declare(strict_types=1);

use Componenta\Mail\{Address, Body, Envelope, Message, RecipientStatus, SendResult};
use Componenta\Mail\Exception\{TransportException, UnsupportedFeatureException};
use Componenta\Mail\PHPMailer\{Encryption, SmtpConfig, SmtpCredentials, SmtpMailer};
use Componenta\Mail\PHPMailer\Internal\{CheckedSmtp, MimeEncoder, SmtpTransaction};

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
    string $helo = 'test.example.org',
): array {
    $process = proc_open(
        ['python3', __DIR__ . '/serve.py', json_encode($options === [] ? new stdClass() : $options, JSON_THROW_ON_ERROR), $host],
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
                helo: $helo,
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
    expect($submission['wire'])->not->toContain('hidden@example.org')->not->toContain('Bcc:');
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
        [['data_reply' => "550 rejected before content\r\n"], 'permanent_failure'],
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
    expect($submission['commands'])->not->toContain("RCPT TO:<to@example.org>\r\n")->not->toContain("DATA\r\n");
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
    expect($submission['commands'])->not->toContain("HELO test.example.org\r\n")->not->toContain("MAIL FROM:<from@example.org>\r\n");
});

test('real SMTP STARTTLS cannot silently downgrade', function (): void {
    $submission = submitToFixture(encryption: Encryption::StartTls);
    expect($submission['error'])->toBeInstanceOf(TransportException::class);
    expect($submission['commands'])->not->toContain("MAIL FROM:<from@example.org>\r\n")->not->toContain("AUTH PLAIN\r\n");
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
        expect($submission['commands'])->not->toContain("QUIT\r\n")->not->toContain("DATA\r\n")->not->toContain("RCPT TO:<to@example.org>\r\n");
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
    expect($submission['commands'])->not->toContain("RCPT TO:<hidden@example.org>\r\n")->not->toContain("DATA\r\n")->not->toContain("QUIT\r\n");
    foreach ([420, 422] as $code) {
        $submission = submitToFixture(['replies' => ['cc@example.org' => "$code later\r\n"]]);
        expect(fixtureOutcomes($submission))->toBe([
            'to@example.org' => 'accepted', 'cc@example.org' => 'temporary_failure', 'hidden@example.org' => 'accepted',
        ]);
    }
    $submission = submitToFixture(['replies' => ['cc@example.org' => "354 unexpected\r\n"]]);
    expect(fixtureOutcomes($submission))->toBe(array_fill_keys(['to@example.org', 'cc@example.org', 'hidden@example.org'], 'temporary_failure'));
    expect($submission['commands'])->not->toContain("RCPT TO:<hidden@example.org>\r\n")->not->toContain("DATA\r\n");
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
    expect($submission['commands'])->toBe(["EHLO test.example.org\r\n", "STARTTLS\r\n"]);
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


/**
 * Simulate an I/O exception at the write boundary, while negotiating with a
 * real socket and letting CheckedSmtp process all actual server responses.
 */
final class FailingWriteSmtp extends CheckedSmtp
{
    public bool $faultTriggered = false;

    public function __construct(private readonly string $fault)
    {
    }

    public function client_send(#[\SensitiveParameter] $data, $command = ''): int
    {
        if (str_starts_with($data, $this->fault)) {
            $this->faultTriggered = true;
            throw new \PHPMailer\PHPMailer\Exception('simulated transport write failure');
        }
        return parent::client_send($data, $command);
    }
}

/** Exercise a negotiated, real connection with a deterministic write failure. */
function submissionWithWriteFault(string $command, array $options = []): array
{
    return submitToFixture($options, submit: static function (int $port, Message $message, Envelope $envelope) use ($command): SendResult {
        $smtp = new FailingWriteSmtp($command);
        $smtp->setTimeout(1);
        $smtp->Timelimit = 1;
        try {
            if (!$smtp->connect('127.0.0.1', $port, 1) || !$smtp->hello('test.example.org')) {
                throw new RuntimeException('Cannot establish fixture SMTP session.');
            }
            return SmtpTransaction::submit($smtp, $envelope, (new MimeEncoder())->encode($message, $envelope));
        } finally {
            $smtp->close();
            if (!$smtp->faultTriggered) {
                throw new RuntimeException('Requested write fault was not exercised.');
            }
        }
    });
}

test('SMTP write exception before any recipient decision is a sanitized pre-handoff failure', function (): void {
    foreach (['MAIL FROM:', 'RCPT TO:<to@example.org>'] as $command) {
        $submission = submissionWithWriteFault($command);
        expect($submission['error'])->toBeInstanceOf(TransportException::class);
        expect($submission['error']->getMessage())->not->toContain('simulated transport write failure');
        expect($submission['commands'])->not->toContain("DATA\r\n")->not->toContain("QUIT\r\n");
        expect($submission['wire'])->toBe('');
    }
});

test('SMTP write exceptions after recipient decisions preserve the exact known outcomes', function (): void {
    $submission = submissionWithWriteFault('RCPT TO:<cc@example.org>', ['replies' => ['to@example.org' => "550 denied\r\n"]]);
    expect(fixtureOutcomes($submission))->toBe([
        'to@example.org' => 'permanent_failure', 'cc@example.org' => 'temporary_failure', 'hidden@example.org' => 'temporary_failure',
    ]);
    expect($submission['commands'])->not->toContain("DATA\r\n")->not->toContain("QUIT\r\n");
    $submission = submissionWithWriteFault('RCPT TO:<cc@example.org>');
    expect(fixtureOutcomes($submission))->toBe(array_fill_keys(['to@example.org', 'cc@example.org', 'hidden@example.org'], 'temporary_failure'));
    $submission = submissionWithWriteFault('RCPT TO:<hidden@example.org>', ['replies' => ['cc@example.org' => "550 denied\r\n"]]);
    expect(fixtureOutcomes($submission))->toBe([
        'to@example.org' => 'temporary_failure', 'cc@example.org' => 'permanent_failure', 'hidden@example.org' => 'temporary_failure',
    ]);
    expect($submission['commands'])->not->toContain("DATA\r\n")->not->toContain("QUIT\r\n");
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


test('a permanent DATA prompt rejection preserves prior RCPT outcomes and does not submit content', function (): void {
    $submission = submitToFixture([
        'replies' => ['cc@example.org' => "450 later\r\n"],
        'data_reply' => "554 transaction failed\r\n",
    ]);
    expect(fixtureOutcomes($submission))->toBe([
        'to@example.org' => 'permanent_failure',
        'cc@example.org' => 'temporary_failure',
        'hidden@example.org' => 'permanent_failure',
    ]);
    expect($submission['wire'])->toBe('');
    expect($submission['commands'])->toContain("DATA\r\n")->toContain("QUIT\r\n");
});

test('a service shutdown at DATA prompt is retryable and must not trigger a cleanup command', function (): void {
    $submission = submitToFixture([
        'replies' => ['hidden@example.org' => "550 denied\r\n"],
        'data_reply' => "421 closing\r\n",
        'hold_421' => true,
    ]);
    expect(fixtureOutcomes($submission))->toBe([
        'to@example.org' => 'temporary_failure',
        'cc@example.org' => 'temporary_failure',
        'hidden@example.org' => 'permanent_failure',
    ]);
    expect($submission['wire'])->toBe('');
    expect($submission['commands'])->toContain("DATA\r\n")->not->toContain("QUIT\r\n");
});

test('SMTPUTF8 capability failure stops before MAIL FROM even with a valid TLS session', function (): void {
    $message = new Message(new Address('from@example.org'), 'Test', Body::plain('x'), [new Address('é@example.org')]);
    $submission = submitToFixture(['tls' => true, 'utf8' => false], $message,
        encryption: Encryption::StartTls, host: 'localhost');
    expect($submission['error'])->toBeInstanceOf(UnsupportedFeatureException::class);
    expect($submission['result'])->toBeNull();
    expect($submission['wire'])->toBe('');
    foreach ($submission['commands'] as $command) {
        expect(str_starts_with($command, 'MAIL FROM:'))->toBeFalse();
        expect(str_starts_with($command, 'RCPT TO:'))->toBeFalse();
    }
});


test('SMTP connection does not change the application PHP execution limit', function (): void {
    $original = ini_get('max_execution_time');
    if ($original === false || ini_set('max_execution_time', '1') === false) {
        throw new RuntimeException('Cannot configure execution limit fixture.');
    }
    try {
        $submission = submitToFixture(submit: static function (int $port, Message $message, Envelope $envelope): SendResult {
            return (new SmtpMailer(new SmtpConfig(
                '127.0.0.1', Encryption::None, port: $port, timeout: 3, helo: 'test.example.org',
            )))->send($message, $envelope);
        });
        expect(fixtureOutcomes($submission))->toBe(array_fill_keys(['to@example.org', 'cc@example.org', 'hidden@example.org'], 'accepted'));
        expect(ini_get('max_execution_time'))->toBe('1');
    } finally {
        ini_set('max_execution_time', $original);
    }
});

test('oversized SMTP replies cannot be mistaken for acceptance or continued command mode', function (): void {
    $submission = submitToFixture(['final' => '250 ' . str_repeat('x', 507) . "\r\n"]);
    expect(fixtureOutcomes($submission))->toBe(array_fill_keys(['to@example.org', 'cc@example.org', 'hidden@example.org'], 'unknown'));
    expect($submission['commands'])->not->toContain("QUIT\r\n");
    $submission = submitToFixture(['ehlo_reply' => str_repeat("250-feature\r\n", 128) . "250 last\r\n"]);
    expect($submission['error'])->toBeInstanceOf(TransportException::class);
    expect($submission['commands'])->not->toContain("MAIL FROM:<from@example.org>\r\n");
    expect($submission['commands'])->not->toContain("HELO test.example.org\r\n");
});


test('connection refusal is sanitized and preserves the application error handler', function (): void {
    // Reserve a loopback port without listening, so refusal does not rely on
    // guessing a free port or connecting to an external endpoint.
    $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND);
    if ($server === false) {
        throw new RuntimeException('Cannot reserve a refusal fixture port.');
    }
    $address = stream_socket_get_name($server, false);
    if ($address === false) {
        fclose($server);
        throw new RuntimeException('Cannot determine fixture port.');
    }
    $port = (int) substr($address, strrpos($address, ':') + 1);
    $handler = static fn(): bool => true;
    set_error_handler($handler, E_WARNING);
    try {
        $smtp = new CheckedSmtp();
        expect($smtp->connect('127.0.0.1', $port, 1))->toBeFalse();
        expect($smtp->connected())->toBeFalse();
        expect($smtp->getError()['error'])->toBe('SMTP connection failed.');
        $current = set_error_handler(static fn(): bool => true, E_WARNING);
        restore_error_handler();
        expect($current)->toBe($handler);
        $message = new Message(new Address('from@example.org'), 'subject', Body::plain('body'), [new Address('to@example.org')]);
        expect(fn () => (new SmtpMailer(new SmtpConfig('127.0.0.1', Encryption::None, port: $port, timeout: 1)))->send($message))
            ->toThrow(TransportException::class);
    } finally {
        restore_error_handler();
        fclose($server);
    }
});


test('STARTTLS rejects plaintext read-ahead instead of carrying it into the encrypted session', function (): void {
    $submission = submitToFixture(
        ['tls' => true, 'auth' => true, 'starttls_reply' => "220 ready\r\n250 forged plaintext\r\n"],
        encryption: Encryption::StartTls, authenticate: true, host: 'localhost',
    );
    expect($submission['error'])->toBeInstanceOf(TransportException::class);
    expect($submission['result'])->toBeNull();
    expect($submission['commands'])->toBe(["EHLO test.example.org\r\n", "STARTTLS\r\n"]);
    expect($submission['wire'])->toBe('');
});


test('a failure while submitting an accepted message cannot turn cleanup into a retry', function (): void {
    $submission = submissionWithWriteFault("QUIT\r\n");
    expect(fixtureOutcomes($submission))->toBe(array_fill_keys(['to@example.org', 'cc@example.org', 'hidden@example.org'], 'accepted'));
    expect($submission['result']->transportId)->toBe('TEST123');
    expect($submission['wire'])->not->toBe('');
});


test('legacy SMTP recipient buffer exhaustion preserves accepted recipients and permits targeted retry', function (): void {
    $from = new Address('sender@example.org');
    $message = new Message($from, 'Bulk submission', Body::plain('body'), [new Address('visible@example.org')]);
    $addresses = array_map(static fn(int $i): Address => new Address("user$i@example.org"), range(1, 102));
    $envelope = new Envelope($from, $addresses);
    $submission = submitToFixture([
        'replies' => [
            'user101@example.org' => "552 Too many recipients\r\n",
            'user102@example.org' => "452 Too many recipients\r\n",
        ],
    ], $message, $envelope);
    expect($submission['error'])->toBeNull();
    $result = $submission['result'];
    expect($result)->toBeInstanceOf(SendResult::class);
    expect($result->envelope)->toBe($envelope);
    expect($result->recipientsWithStatus(RecipientStatus::Accepted))->toBe(array_slice($addresses, 0, 100));
    expect($result->recipientsWithStatus(RecipientStatus::TemporaryFailure))->toBe(array_slice($addresses, 100));
    expect($result->recipientsWithStatus(RecipientStatus::PermanentFailure))->toBe([]);
    expect($result->recipientsWithStatus(RecipientStatus::Unknown))->toBe([]);
    expect(array_count_values($submission['commands'])["DATA\r\n"])->toBe(1);

    // The adapter never retries implicitly. Only the caller constructs a new
    // envelope containing the recipients definitely not accepted.
    $retry = new Envelope($from, $result->recipientsWithStatus(RecipientStatus::TemporaryFailure));
    $submission = submitToFixture([], $message, $retry);
    expect(fixtureOutcomes($submission))->toBe([
        'user101@example.org' => 'accepted',
        'user102@example.org' => 'accepted',
    ]);
    $rcpt = array_values(array_filter($submission['commands'], static fn(string $command): bool => str_starts_with($command, 'RCPT TO:')));
    expect($rcpt)->toBe(["RCPT TO:<user101@example.org>\r\n", "RCPT TO:<user102@example.org>\r\n"]);
});

test('legacy RCPT 552 compatibility never weakens permanent MAIL or DATA refusals', function (): void {
    $submission = submitToFixture(['replies' => [
        'to@example.org' => "552 Too many recipients\r\n",
        'cc@example.org' => "553 Mailbox not allowed\r\n",
    ]]);
    expect(fixtureOutcomes($submission))->toBe([
        'to@example.org' => 'temporary_failure',
        'cc@example.org' => 'permanent_failure',
        'hidden@example.org' => 'accepted',
    ]);
    foreach ([
        ['replies' => ['mail' => "552 Storage allocation exceeded\r\n"]],
        ['data_reply' => "552 Too much mail data\r\n"],
        ['final' => "552 Too much mail data\r\n"],
    ] as $options) {
        $submission = submitToFixture($options);
        expect(fixtureOutcomes($submission))->toBe(array_fill_keys(
            ['to@example.org', 'cc@example.org', 'hidden@example.org'],
            'permanent_failure',
        ));
        expect($submission['result']->transportId)->toBeNull();
    }
});


test('EHLO renders configured IPv4 identities as address literals before and after STARTTLS', function (): void {
    // The address is an identity argument, not the remote endpoint.
    $submission = submitToFixture(helo: '192.0.2.1');
    expect(fixtureOutcomes($submission))->toBe(array_fill_keys(
        ['to@example.org', 'cc@example.org', 'hidden@example.org'], 'accepted',
    ));
    expect($submission['commands'][0])->toBe("EHLO [192.0.2.1]\r\n");

    $submission = submitToFixture(
        ['tls' => true], encryption: Encryption::StartTls,
        host: 'localhost', helo: '192.0.2.1',
    );
    expect(fixtureOutcomes($submission))->toBe(array_fill_keys(
        ['to@example.org', 'cc@example.org', 'hidden@example.org'], 'accepted',
    ));
    expect(array_slice($submission['commands'], 0, 3))->toBe([
        "EHLO [192.0.2.1]\r\n", "STARTTLS\r\n", "EHLO [192.0.2.1]\r\n",
    ]);
});

test('legacy HELO fallback retains the configured identity and DNS names are not bracketed', function (): void {
    $submission = submitToFixture(['ehlo_reply' => "502 unsupported\r\n"], helo: '192.0.2.1');
    expect(fixtureOutcomes($submission))->toHaveCount(3);
    expect(array_slice($submission['commands'], 0, 2))->toBe([
        "EHLO [192.0.2.1]\r\n", "HELO 192.0.2.1\r\n",
    ]);
    $submission = submitToFixture(helo: 'client.example.org');
    expect(fixtureOutcomes($submission))->toHaveCount(3);
    expect($submission['commands'][0])->toBe("EHLO client.example.org\r\n");
});


test('SMTP authenticates through LOGIN and CRAM-MD5 including a challenge beyond 512 octets', function (): void {
    foreach ([
        ['auth_mechanism' => 'LOGIN'],
        ['auth_mechanism' => 'CRAM-MD5'],
        ['auth_mechanism' => 'CRAM-MD5', 'auth_challenge' => '334 ' . base64_encode('<' . str_repeat('x', 1000) . '@example.org>') . "\r\n"],
    ] as $options) {
        $submission = submitToFixture(
            ['tls' => true, 'auth' => true, ...$options],
            encryption: Encryption::StartTls, authenticate: true, host: 'localhost',
        );
        expect(fixtureOutcomes($submission))->toBe(array_fill_keys(
            ['to@example.org', 'cc@example.org', 'hidden@example.org'], 'accepted',
        ));
        expect($submission['commands'])->toContain("AUTH " . $options['auth_mechanism'] . "\r\n");
    }
});

test('SMTP cancels invalid complete AUTH challenges without sending credentials or mail', function (): void {
    foreach (['PLAIN', 'LOGIN', 'CRAM-MD5'] as $mechanism) {
        foreach (["334 YQ==!\r\n", "334 Y Q==\r\n", "334 Y=Q=\r\n", "334\r\n"] as $challenge) {
            $submission = submitToFixture(
                ['tls' => true, 'auth' => true, 'auth_mechanism' => $mechanism, 'auth_challenge' => $challenge],
                encryption: Encryption::StartTls, authenticate: true, host: 'localhost',
            );
            expect($submission['error'])->toBeInstanceOf(TransportException::class);
            expect($submission['result'])->toBeNull();
            expect($submission['commands'])->toBe([
                "EHLO test.example.org\r\n", "STARTTLS\r\n", "EHLO test.example.org\r\n",
                "AUTH $mechanism\r\n", "*\r\n",
            ]);
            expect($submission['wire'])->toBe('');
        }
    }
});

test('oversized SASL challenges fail closed without credentials or SMTP transaction', function (): void {
    $submission = submitToFixture(
        ['tls' => true, 'auth' => true, 'auth_mechanism' => 'CRAM-MD5',
            'auth_challenge' => '334 ' . str_repeat('AAAA', 3071) . "\r\n"],
        encryption: Encryption::StartTls, authenticate: true, host: 'localhost',
    );
    expect($submission['error'])->toBeInstanceOf(TransportException::class);
    expect($submission['result'])->toBeNull();
    expect($submission['commands'])->toBe([
        "EHLO test.example.org\r\n", "STARTTLS\r\n", "EHLO test.example.org\r\n", "AUTH CRAM-MD5\r\n",
    ]);
    expect($submission['wire'])->toBe('');
});


test('AUTH LOGIN never sends the password after an invalid or oversized second challenge', function (): void {
    foreach ([
        ["334 YQ==!\r\n", true],
        ["334 Y Q==\r\n", true],
        ["334 " . str_repeat('AAAA', 3071) . "\r\n", false],
    ] as [$challenge, $cancel]) {
        $submission = submitToFixture(
            ['tls' => true, 'auth' => true, 'auth_mechanism' => 'LOGIN', 'password_challenge' => $challenge],
            encryption: Encryption::StartTls, authenticate: true, host: 'localhost',
        );
        expect($submission['error'])->toBeInstanceOf(TransportException::class);
        expect($submission['result'])->toBeNull();
        $expected = [
            "EHLO test.example.org\r\n", "STARTTLS\r\n", "EHLO test.example.org\r\n",
            "AUTH LOGIN\r\n", base64_encode('test-user') . "\r\n",
        ];
        if ($cancel) {
            $expected[] = "*\r\n";
        }
        expect($submission['commands'])->toBe($expected);
        expect($submission['wire'])->toBe('');
    }
});


test('mixed-case EHLO extensions are negotiated without altering their parameters', function (): void {
    $message = new Message(new Address('é@example.org'), 'subject',
        Body::plain('body'), [new Address('to@example.org')]);
    $submission = submitToFixture(
        ['tls' => true, 'auth' => true, 'utf8' => true, 'mixed_case_extensions' => true],
        $message, encryption: Encryption::StartTls, authenticate: true, host: 'localhost',
    );
    expect(fixtureOutcomes($submission))->toBe(['to@example.org' => 'accepted']);
    expect($submission['commands'])->toContain("STARTTLS\r\n", "AUTH PLAIN\r\n",
        "MAIL FROM:<é@example.org> SMTPUTF8 BODY=8BITMIME\r\n");
});

test('credentials are not sent after legacy HELO fallback over either TLS mode', function (): void {
    foreach ([
        [Encryption::ImplicitTls, ['implicit' => true, 'ehlo_reply' => "502 unsupported\r\n"], []],
        [Encryption::StartTls, ['posttls_ehlo_reply' => "502 unsupported\r\n"],
            ["EHLO test.example.org\r\n", "STARTTLS\r\n"]],
    ] as [$mode, $options, $prefix]) {
        $submission = submitToFixture(
            ['tls' => true, 'auth' => true, ...$options],
            encryption: $mode, authenticate: true, host: 'localhost',
        );
        expect($submission['error'])->toBeInstanceOf(TransportException::class);
        expect($submission['result'])->toBeNull();
        expect($submission['commands'])->toBe([
            ...$prefix, "EHLO test.example.org\r\n", "HELO test.example.org\r\n",
        ]);
        expect($submission['wire'])->toBe('');
    }
});


test('only EHLO, never multiline HELO greeting text, negotiates SMTP extensions', function (): void {
    $message = new Message(new Address('é@example.org'), 'subject',
        Body::plain('body'), [new Address('to@example.org')]);
    $submission = submitToFixture([
        'ehlo_reply' => "502 unsupported\r\n",
        'helo_reply' => "250-test.example.org\r\n250-SMTPUTF8\r\n250 8BITMIME\r\n",
    ], $message);
    expect($submission['error'])->toBeInstanceOf(UnsupportedFeatureException::class);
    expect($submission['result'])->toBeNull();
    expect($submission['commands'])->toBe(["EHLO test.example.org\r\n", "HELO test.example.org\r\n"]);
    expect($submission['wire'])->toBe('');

    $submission = submitToFixture([
        'ehlo_reply' => "502 unsupported\r\n",
        'helo_reply' => "250-test.example.org\r\n250 STARTTLS\r\n",
        'starttls_reply' => "454 unavailable\r\n",
    ], encryption: Encryption::StartTls, trust: false);
    expect($submission['error'])->toBeInstanceOf(TransportException::class);
    expect($submission['result'])->toBeNull();
    expect($submission['commands'])->toBe(["EHLO test.example.org\r\n", "HELO test.example.org\r\n"]);

    $submission = submitToFixture([
        'ehlo_reply' => "502 unsupported\r\n",
        'helo_reply' => "250-test.example.org\r\n250 additional greeting text\r\n",
    ]);
    expect(fixtureOutcomes($submission))->toBe(array_fill_keys(
        ['to@example.org', 'cc@example.org', 'hidden@example.org'], 'accepted',
    ));
});


test('unsolicited buffered replies cannot authorize the next SMTP command', function (): void {
    foreach ([
        [
            ['greeting' => "220 test.example.org ESMTP\r\n250 unsolicited\r\n"],
            [],
        ],
        [
            ['ehlo_reply' => "250 test.example.org\r\n250 unsolicited\r\n"],
            ["EHLO test.example.org\r\n"],
        ],
    ] as [$options, $commands]) {
        $submission = submitToFixture($options);
        expect($submission['error'])->toBeInstanceOf(TransportException::class);
        expect($submission['result'])->toBeNull();
        expect($submission['commands'])->toBe($commands);
        expect($submission['wire'])->toBe('');
    }
    $submission = submitToFixture(['replies' => ['mail' => "250 sender ok\r\n250 unsolicited\r\n"]]);
    expect($submission['error'])->toBeInstanceOf(TransportException::class);
    expect($submission['result'])->toBeNull();
    expect($submission['commands'])->toBe(["EHLO test.example.org\r\n", "MAIL FROM:<from@example.org>\r\n"]);
    expect($submission['wire'])->toBe('');
});

test('unexpected buffered replies preserve previous recipient rejection and prevent DATA handoff', function (): void {
    $submission = submitToFixture(['replies' => [
        'to@example.org' => "550 denied\r\n250 unsolicited\r\n",
    ]]);
    expect(fixtureOutcomes($submission))->toBe([
        'to@example.org' => 'permanent_failure',
        'cc@example.org' => 'temporary_failure',
        'hidden@example.org' => 'temporary_failure',
    ]);
    expect($submission['commands'])->toBe([
        "EHLO test.example.org\r\n", "MAIL FROM:<from@example.org>\r\n", "RCPT TO:<to@example.org>\r\n",
    ]);
    expect($submission['wire'])->toBe('');

    $submission = submitToFixture([
        'replies' => ['cc@example.org' => "550 denied\r\n"],
        'data_reply' => "354 go\r\n250 unsolicited acceptance\r\n",
    ]);
    expect(fixtureOutcomes($submission))->toBe([
        'to@example.org' => 'temporary_failure',
        'cc@example.org' => 'permanent_failure',
        'hidden@example.org' => 'temporary_failure',
    ]);
    expect($submission['commands'])->toContain("DATA\r\n")->not->toContain("QUIT\r\n");
    expect($submission['wire'])->toBe('');
});

test('asynchronous shutdown following authoritative DATA acceptance does not erase the result', function (): void {
    $submission = submitToFixture(['final' => "250 2.0.0 Ok: queued as TEST123\r\n421 closing\r\n"]);
    expect(fixtureOutcomes($submission))->toBe(array_fill_keys(
        ['to@example.org', 'cc@example.org', 'hidden@example.org'], 'accepted',
    ));
    expect($submission['result']->transportId)->toBe('TEST123');
    expect($submission['commands'])->not->toContain("QUIT\r\n");
    expect($submission['wire'])->not->toBe('');
});


/** Keep the actual DATA exchange and inject a fault only after acceptance. */
final class FailingAfterDataSmtp extends CheckedSmtp
{
    public bool $faultTriggered = false;

    public function __construct(private readonly bool $metadataOnly)
    {
    }

    public function data(#[\SensitiveParameter] $msg_data)
    {
        $accepted = parent::data($msg_data);
        if ($accepted && !$this->metadataOnly) {
            $this->faultTriggered = true;
            throw new RuntimeException('fixture failure after DATA acknowledgement');
        }
        return $accepted;
    }

    public function getLastTransactionID()
    {
        if ($this->metadataOnly) {
            $this->faultTriggered = true;
            throw new RuntimeException('fixture failure extracting transaction identifier');
        }
        return parent::getLastTransactionID();
    }
}

test('post-acceptance processing failures preserve authoritative and prior rejected outcomes', function (): void {
    foreach ([false, true] as $metadataOnly) {
        $submission = submitToFixture(
            ['replies' => ['cc@example.org' => "550 denied\r\n"]],
            submit: static function (int $port, Message $message, Envelope $envelope) use ($metadataOnly): SendResult {
                $smtp = new FailingAfterDataSmtp($metadataOnly);
                $smtp->setTimeout(1);
                $smtp->Timelimit = 1;
                try {
                    if (!$smtp->connect('127.0.0.1', $port, 1) || !$smtp->hello('test.example.org')) {
                        throw new RuntimeException('Cannot establish fixture SMTP session.');
                    }
                    return SmtpTransaction::submit($smtp, $envelope, (new MimeEncoder())->encode($message, $envelope));
                } finally {
                    $smtp->close();
                    if (!$smtp->faultTriggered) {
                        throw new RuntimeException('Requested post-acceptance fault was not exercised.');
                    }
                }
            },
        );
        expect(fixtureOutcomes($submission))->toBe([
            'to@example.org' => 'accepted',
            'cc@example.org' => 'permanent_failure',
            'hidden@example.org' => 'accepted',
        ]);
        expect($submission['result']->transportId)->toBeNull();
        expect($submission['wire'])->not->toBe('');
        if ($metadataOnly) {
            expect($submission['commands'])->toContain("QUIT\r\n");
        } else {
            expect($submission['commands'])->not->toContain("QUIT\r\n");
        }
    }
});
