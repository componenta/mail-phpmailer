<?php

declare(strict_types=1);

use Componenta\Mail\{Address, Body, Envelope, Message, RecipientStatus};
use Componenta\Mail\PHPMailer\{Encryption, SmtpConfig, SmtpMailer};

test('one mailer isolates consecutive sessions after ambiguous handoff and a temporary refusal', function (): void {
    $process = proc_open(
        ['python3', __DIR__ . '/serve_sequence.py'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        __DIR__,
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot start SMTP sequence fixture.');
    }
    fclose($pipes[0]);
    try {
        stream_set_timeout($pipes[1], 12);
        $line = fgets($pipes[1]);
        if ($line === false) {
            throw new RuntimeException('SMTP sequence fixture did not start.');
        }
        $ready = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        $mailer = new SmtpMailer(new SmtpConfig(
            '127.0.0.1', Encryption::None, port: $ready['port'], timeout: 1,
        ));

        $first = new Message(
            new Address('from@example.org'),
            'First transaction',
            Body::plain('first body'),
            [new Address('visible@example.org')],
            bcc: [new Address('private@example.org')],
        );
        $effective = new Envelope(null, [
            new Address('ü@example.org'),
            new Address('rejected@example.org'),
        ]);
        $result = $mailer->send($first, $effective);
        expect($result->envelope)->toBe($effective);
        expect($result->transportId)->toBeNull();
        expect($result->recipientsWithStatus(RecipientStatus::Unknown))->toBe([$effective->recipients[0]]);
        expect($result->recipientsWithStatus(RecipientStatus::PermanentFailure))->toBe([$effective->recipients[1]]);

        $second = new Message(new Address('second@example.org'), 'Second transaction',
            Body::plain('second body'), [new Address('retry@example.org')]);
        $result = $mailer->send($second);
        expect($result->transportId)->toBeNull();
        expect($result->recipientsWithStatus(RecipientStatus::TemporaryFailure))->toBe($second->to);

        $third = new Message(new Address('third@example.org'), 'Third transaction',
            Body::plain('third body'), [new Address('fresh@example.org')]);
        $result = $mailer->send($third);
        expect($result->envelope)->toBe($third->envelope());
        expect($result->allAccepted())->toBeTrue();
        expect($result->transportId)->toBe('FRESH123');
        expect($result->recipientsWithStatus(RecipientStatus::Accepted))->toBe($third->to);

        $line = fgets($pipes[1]);
        if ($line === false) {
            throw new RuntimeException('SMTP sequence fixture did not return all transcripts.');
        }
        $reports = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
        expect($reports)->toHaveCount(3);
        expect($reports[0]['commands'])->toBe([
            "EHLO localhost\r\n", "MAIL FROM:<> SMTPUTF8 BODY=8BITMIME\r\n",
            "RCPT TO:<ü@example.org>\r\n", "RCPT TO:<rejected@example.org>\r\n",
            "DATA\r\n",
        ]);
        expect($reports[1]['commands'])->toBe([
            "EHLO localhost\r\n", "MAIL FROM:<second@example.org>\r\n", "QUIT\r\n",
        ]);
        expect($reports[1]['wire'])->toBe('');
        expect($reports[2]['commands'])->toBe([
            "EHLO localhost\r\n", "MAIL FROM:<third@example.org>\r\n",
            "RCPT TO:<fresh@example.org>\r\n", "DATA\r\n", "QUIT\r\n",
        ]);

        $firstWire = base64_decode($reports[0]['wire'], true);
        $thirdWire = base64_decode($reports[2]['wire'], true);
        expect($firstWire)->toBeString()->toContain("Subject: First transaction\r\n")
            ->not->toContain('private@example.org');
        expect($thirdWire)->toBeString()->toContain("Subject: Third transaction\r\n")
            ->not->toContain('First transaction');
        expect($thirdWire)->not->toContain('private@example.org');
        expect($thirdWire)->not->toContain('visible@example.org');
        expect($thirdWire)->not->toContain('rejected@example.org');
    } finally {
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_terminate($process);
        proc_close($process);
    }
});
