<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

/**
 * @param Closure(): mixed $operation
 * @param int<1,max> $iterations
 */
function measure(string $label, Closure $operation, int $iterations): void
{
    for ($i = 0; $i < min(20, $iterations); ++$i) {
        $operation();
    }
    $samples = [];
    $peak = 0;
    for ($sample = 0; $sample < 5; ++$sample) {
        gc_collect_cycles();
        $baseline = memory_get_usage(false);
        memory_reset_peak_usage();
        $start = hrtime(true);
        for ($i = 0; $i < $iterations; ++$i) {
            $operation();
        }
        $samples[] = (hrtime(true) - $start) / $iterations / 1000;
        $peak = max($peak, memory_get_peak_usage(false) - $baseline);
    }
    sort($samples);
    printf("%-38s %12.2f us/op %12d bytes peak delta (%d iterations x 5)\n", $label, $samples[2], $peak, $iterations);
}

printf("PHP %s | %s | median of 5 samples | CLI OPcache=%s\n", PHP_VERSION, PHP_OS_FAMILY, ini_get('opcache.enable_cli') ?: '0');

use Componenta\Mail\{Address, Attachment, Body, Message};
use Componenta\Mail\PHPMailer\Internal\{MimeEncoder, ReplyReader};

$encoder = new MimeEncoder();
$from = new Address('from@example.org', 'Sender');
$recipients = [new Address('to@example.org')];
$body = Body::html('<p>Hello</p>', 'Hello');
$plain = new Message($from, 'Subject', $body, $recipients);
measure('MIME: small multipart', static fn() => $encoder->encode($plain, $plain->envelope()), 500);
$many = array_map(static fn(int $i): Address => new Address("user$i@example.net"), range(1, 1000));
$bulk = new Message($from, 'Subject', $body, $many);
measure('MIME: 1000 recipients', static fn() => $encoder->encode($bulk, $bulk->envelope()), 30);
foreach ([1024 * 1024 => 30, 10 * 1024 * 1024 => 5] as $size => $iterations) {
    $message = new Message($from, 'Subject', $body, $recipients,
        attachments: [new Attachment('data.bin', str_repeat('x', $size))]);
    measure('MIME: attachment ' . ($size / 1048576) . ' MiB', static fn() => $encoder->encode($message, $message->envelope()), $iterations);
}


// Measure the reply reader separately on real, already-connected sockets.
// Each operation writes one response and consumes precisely those bytes.
// This includes the loopback fixture write, but not connection setup or TLS.
foreach ([
    ['SMTP reply: short', "250 2.0.0 queued as TEST123\r\n", 1000],
    ['SMTP reply: EHLO 8 lines', str_repeat("250-extension option\r\n", 7) . "250 SMTPUTF8\r\n", 500],
    ['SMTP reply: 512 octets', '250 ' . str_repeat('x', 506) . "\r\n", 200],
    ['SMTP reply: 128 lines', str_repeat("250-extension\r\n", 127) . "250 last\r\n", 100],
] as [$label, $reply, $iterations]) {
    $family = PHP_OS_FAMILY === 'Windows' ? STREAM_PF_INET : STREAM_PF_UNIX;
    $pair = stream_socket_pair($family, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    if ($pair === false) {
        throw new RuntimeException('Cannot create SMTP reply benchmark socket.');
    }
    [$reader, $writer] = $pair;
    try {
        measure($label, static function () use ($reader, $writer, $reply): void {
            if (fwrite($writer, $reply) !== strlen($reply) || ReplyReader::read($reader, 1, 1) !== $reply) {
                throw new RuntimeException('SMTP reply benchmark failed correctness check.');
            }
        }, $iterations);
    } finally {
        fclose($reader);
        fclose($writer);
    }
}
