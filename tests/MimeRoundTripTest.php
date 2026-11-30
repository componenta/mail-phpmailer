<?php

declare(strict_types=1);

use Componenta\Mail\{Address, Attachment, Body, Headers, Message};
use Componenta\Mail\PHPMailer\Internal\MimeEncoder;

/** Independent decoder process; MIME encoding is exercised in Pest. */
function parseWire(string $wire): array
{
    $process = proc_open(
        ['python3', __DIR__ . '/parse_mime.py'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        __DIR__,
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot start MIME decoder.');
    }
    fwrite($pipes[0], $wire);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0 || $out === false || $error !== '') {
        throw new RuntimeException('Independent MIME parser failed.');
    }
    return json_decode($out, true, flags: JSON_THROW_ON_ERROR);
}

test('all body and attachment shapes round trip through an independent MIME decoder', function (): void {
    $regular = new Attachment('a "quote".bin', "\x00\xff", 'application/octet-stream');
    $unicode = new Attachment('résumé-' . str_repeat('é', 35) . '.txt', "binary\0", 'text/plain');
    $inline = new Attachment('inline.png', "\x89PNG", 'image/png', 'image@example.org');
    $from = new Address('from@example.org', 'Sender, "Name"');
    $to = new Address('to@example.org');
    $encoder = new MimeEncoder();
    $bodyShapes = [Body::plain(''), Body::plain("0\nx"), Body::html('<p>x</p>'), Body::html('<p>x</p>', ''), Body::html('<p>x</p>', "a\rb")];
    foreach ($bodyShapes as $body) {
        $attachmentShapes = [[], [$regular], [$unicode, $unicode]];
        if ($body->html !== null) {
            $attachmentShapes[] = [$inline];
            $attachmentShapes[] = [$regular, $inline];
        }
        foreach ($attachmentShapes as $attachments) {
            $message = new Message(
                $from, 'Hello', $body, [$to],
                cc: [new Address('cc@example.org')],
                bcc: [new Address('hidden@example.org')],
                replyTo: [new Address('reply@example.org')],
                sender: new Address('sender@example.org'),
                attachments: $attachments,
                headers: new Headers(['X-Test' => 'value', 'References' => '<prior@example.org>']),
            );
            $decoded = parseWire($encoder->encode($message, $message->envelope()));
            expect($decoded['defects'])->toBe([]);
            expect($decoded['headers']['subject'])->toBe('Hello')
                ->and($decoded['headers']['to'])->toBe('to@example.org')
                ->and($decoded['headers']['cc'])->toBe('cc@example.org')
                ->and($decoded['headers']['sender'])->toBe('sender@example.org')
                ->and($decoded['headers']['reply-to'])->toBe('reply@example.org')
                ->and($decoded['headers']['x-test'])->toBe('value')
                ->and($decoded['headers']['references'])->toBe('<prior@example.org>');
            expect(array_key_exists('bcc', $decoded['headers']))->toBeFalse();

            $expected = [];
            if ($body->text !== null) {
                $expected[] = ['type' => 'text/plain', 'disposition' => null, 'filename' => null, 'cid' => null,
                    'content' => base64_encode(str_replace(["\r\n", "\r", "\n"], ["\n", "\n", "\r\n"], $body->text))];
            }
            if ($body->html !== null) {
                $expected[] = ['type' => 'text/html', 'disposition' => null, 'filename' => null, 'cid' => null,
                    'content' => base64_encode($body->html)];
            }
            // MIME nests inline attachments adjacent to HTML before ordinary attachments.
            foreach ([true, false] as $inlinePart) {
                foreach ($attachments as $attachment) {
                    if ($attachment->isInline() !== $inlinePart) {
                        continue;
                    }
                    $expected[] = ['type' => $attachment->mediaType, 'disposition' => $inlinePart ? 'inline' : 'attachment',
                        'filename' => $attachment->filename, 'cid' => $attachment->contentId === null ? null : '<' . $attachment->contentId . '>',
                        'content' => base64_encode($attachment->content)];
                }
            }
            expect($decoded['parts'])->toBe($expected);
        }
    }
});
