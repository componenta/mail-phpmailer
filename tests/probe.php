<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Componenta\Mail\{Address, Attachment, Body, Envelope, Headers, Message};
use Componenta\Mail\PHPMailer\{Encryption, SmtpConfig, SmtpCredentials, SmtpMailer};

$input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
try {
    $mode = match ($input['encryption'] ?? 'none') {
        'starttls' => Encryption::StartTls,
        'implicit' => Encryption::ImplicitTls,
        default => Encryption::None,
    };
    $mailer = new SmtpMailer(new SmtpConfig(
        host: $input['host'] ?? '127.0.0.1',
        encryption: $mode,
        port: $input['port'],
        credentials: isset($input['auth']) ? new SmtpCredentials('test-user', 'test-password') : null,
        timeout: 2,
        helo: 'test.example.org',
        caFile: $input['ca'] ?? null,
    ));
    $utf8 = $input['utf8'] ?? false;
    $attachment = new Attachment('résumé-' . str_repeat('é', 35) . '.bin', "\0\xffABC");
    $message = new Message(
        new Address($utf8 ? 'é@example.org' : 'from@example.org', $input['name'] ?? 'Å, B'),
        $input['subject'] ?? 'Привет',
        Body::html('<b>HTML</b><img src="cid:image@example.org">', "hello\n.world"),
        to: ($input['case_distinct'] ?? false) ? [new Address('User@example.org'), new Address('user@example.org')] : [new Address('to@example.org')],
        cc: [new Address('cc@example.org')],
        bcc: [new Address(($input['utf8_bcc'] ?? false) ? 'é-hidden@example.org' : 'hidden@example.org')],
        replyTo: [new Address('reply@example.org')],
        sender: new Address('sender@example.org'),
        attachments: [$attachment, $attachment, new Attachment('image.png', "\x89PNG", 'image/png', 'image@example.org')],
        headers: new Headers(['X-Trace' => 'test', 'List-Unsubscribe' => '<mailto:unsubscribe@example.org>']),
    );
    $envelope = ($input['override'] ?? false) ? new Envelope(null, [new Address($utf8 ? 'ü@example.org' : 'override@example.org')]) : null;
    $result = $mailer->send($message, $envelope);
    echo json_encode([
        'outcomes' => array_column(array_map(static fn($r) => ['email' => $r->recipient->email, 'status' => $r->status->value], $result->recipients), 'status', 'email'),
        'transportId' => $result->transportId,
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    echo json_encode(['exception' => $e::class, 'message' => $e->getMessage()], JSON_THROW_ON_ERROR);
}
