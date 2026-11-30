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
use Componenta\Mail\PHPMailer\Internal\MimeEncoder;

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
