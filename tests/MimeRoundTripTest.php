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
                $expected[] = ['type' => 'text/plain', 'disposition' => null, 'filename' => null, 'name' => null, 'cid' => null,
                    'content' => base64_encode(str_replace(["\r\n", "\r", "\n"], ["\n", "\n", "\r\n"], $body->text))];
            }
            if ($body->html !== null) {
                $expected[] = ['type' => 'text/html', 'disposition' => null, 'filename' => null, 'name' => null, 'cid' => null,
                    'content' => base64_encode($body->html)];
            }
            // MIME nests inline attachments adjacent to HTML before ordinary attachments.
            foreach ([true, false] as $inlinePart) {
                foreach ($attachments as $attachment) {
                    if ($attachment->isInline() !== $inlinePart) {
                        continue;
                    }
                    $expected[] = ['type' => $attachment->mediaType, 'disposition' => $inlinePart ? 'inline' : 'attachment',
                        'filename' => $attachment->filename, 'name' => $attachment->filename, 'cid' => $attachment->contentId === null ? null : '<' . $attachment->contentId . '>',
                        'content' => base64_encode($attachment->content)];
                }
            }
            expect($decoded['parts'])->toBe($expected);
            $inlineTypes = [];
            $ordinaryTypes = [];
            foreach ($attachments as $attachment) {
                if ($attachment->isInline()) {
                    $inlineTypes[] = $attachment->mediaType;
                } else {
                    $ordinaryTypes[] = $attachment->mediaType;
                }
            }
            $html = $inlineTypes === [] ? 'text/html' : ['multipart/related', ['text/html', ...$inlineTypes]];
            $tree = $body->html === null
                ? 'text/plain'
                : ($body->text === null ? $html : ['multipart/alternative', ['text/plain', $html]]);
            if ($ordinaryTypes !== []) {
                $tree = ['multipart/mixed', [$tree, ...$ordinaryTypes]];
            }
            expect($decoded['tree'])->toBe($tree);
            expect($decoded['related'])->toBe($inlineTypes === [] ? [] : [[
                'declared_type' => 'text/html', 'root_type' => 'text/html', 'start' => null,
            ]]);
        }
    }
});


test('empty headers, blind-only recipients, and structured versus unstructured header syntax', function (): void {
    $message = new Message(
        new Address('from@example.org', 'Short, "Quoted"'), '', Body::plain(''),
        bcc: [new Address('hidden@example.org')],
        headers: new Headers(['X-Empty' => '', 'Comments' => 'Примечание', 'Keywords' => 'one, two']),
    );
    $wire = (new MimeEncoder())->encode($message, $message->envelope());
    $decoded = parseWire($wire);
    expect($decoded['headers']['subject'])->toBe('')
        ->and($decoded['headers']['x-empty'])->toBe('')
        ->and($decoded['headers']['comments'])->toBe('Примечание')
        ->and($decoded['headers']['keywords'])->toBe('one, two')
        ->and($decoded['headers']['to'])->toBe('undisclosed-recipients:;');
    expect(array_key_exists('bcc', $decoded['headers']))->toBeFalse();
    expect(array_key_exists('sender', $decoded['headers']))->toBeFalse();
    expect($wire)->not->toContain('hidden@example.org');
    expect($decoded['tree'])->toBe('text/plain');
});

test('attachment filename parameters round trip including short Unicode, quoted ASCII and continuations', function (): void {
    $files = [
        new Attachment('é.txt', ''),
        new Attachment('=?UTF-8?B?eA==?=.txt', 'literal encoded word'),
        new Attachment('a=?.txt', 'literal prefix'),
        new Attachment(str_repeat('x', 60), 'a'),
        new Attachment(str_repeat('x', 61), 'b'),
        new Attachment('a "quoted".bin', "\0\xff"),
        new Attachment(str_repeat('"', 32), 'quoted boundary'),
        new Attachment(str_repeat('"', 33), 'quoted overflow'),
        new Attachment(str_repeat('"', 58) . '.x', 'many escaped quotes'),
        new Attachment('"literal quotes"', 'literal outer quotes'),
        new Attachment(' surrounded by spaces ', 'literal outer spaces'),
        new Attachment(str_repeat('é', 7) . ' %.txt', 'c'),
        new Attachment(str_repeat('é', 22) . '.bin', 'd'),
        new Attachment(str_repeat('界', 512) . '.bin', 'long filename'),
    ];
    $message = new Message(new Address('from@example.org'), 'x', Body::plain('body'), [new Address('to@example.org')], attachments: $files);
    $wire = (new MimeEncoder())->encode($message, $message->envelope());
    $decoded = parseWire($wire);
    expect($decoded['defects'])->toBe([]);
    expect($decoded['parts'])->toHaveCount(count($files) + 1);
    foreach ($files as $index => $attachment) {
        $part = $decoded['parts'][$index + 1];
        expect($part['filename'])->toBe($attachment->filename)
            ->and($part['name'])->toBe($attachment->filename)
            ->and($part['content'])->toBe(base64_encode($attachment->content));
    }
    // Enforce the folding budget for quoted and extended parameters alike.
    // A filename's raw byte length is not its escaped parameter-line length.
    foreach (explode("\r\n", $wire) as $line) {
        if (preg_match('/^ (?:filename|name)(?:\*|=)/', $line) === 1) {
            expect(strlen($line))->toBeLessThanOrEqual(76);
        }
    }
});

test('address list syntax survives folding and escapes quoted display names', function (): void {
    $recipients = [
        new Address('first@example.org', 'Name, "Quoted"'),
        new Address('second@example.org', str_repeat('A', 32)),
        new Address('third@example.org', str_repeat('B', 33)),
        new Address('fourth@example.org', 'Å'),
    ];
    $message = new Message(new Address('from@example.org'), 'x', Body::plain('body'), $recipients);
    $wire = (new MimeEncoder())->encode($message, $message->envelope());
    $decoded = parseWire($wire);
    expect($decoded['addresses']['to'])->toBe(array_map(
        static fn(Address $address): array => [$address->email, $address->name], $recipients,
    ));
});


test('quote-heavy filename parameters stay within the wire budget and decode losslessly', function (): void {
    // At 32 quotes the escaped filename line is exactly 76 octets; at 33
    // quotes the filename parameter needs extended encoding instead.
    $files = [
        new Attachment(str_repeat('"', 32), 'first'),
        new Attachment(str_repeat('"', 33), 'second'),
    ];
    $message = new Message(new Address('from@example.org'), 'subject',
        Body::plain('body'), [new Address('to@example.org')], attachments: $files);
    $wire = (new MimeEncoder())->encode($message, $message->envelope());
    $decoded = parseWire($wire);
    expect($decoded['defects'])->toBe([]);
    foreach ($files as $index => $file) {
        expect($decoded['parts'][$index + 1]['filename'])->toBe($file->filename);
        expect($decoded['parts'][$index + 1]['name'])->toBe($file->filename);
    }
    $quoted = ' filename="' . str_repeat('\"', 32) . '"';
    expect(strlen($quoted))->toBe(76);
    expect($wire)->toContain($quoted . "\r\n");
    expect($wire)->not->toContain(' filename="' . str_repeat('\"', 33) . '"');
    foreach (explode("\r\n", $wire) as $line) {
        if (str_starts_with($line, ' filename')) {
            expect(strlen($line))->toBeLessThanOrEqual(76);
        }
    }
});
