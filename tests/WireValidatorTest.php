<?php

declare(strict_types=1);

use Componenta\Mail\Exception\{TransportException, UnsupportedFeatureException};
use Componenta\Mail\PHPMailer\Internal\WireValidator;

test('wire validator enforces octet limits, CRLF and Bcc confinement', function (): void {
    foreach ([
        str_repeat('x', 998) . "\r\n\r\n",
        "Subject: x\r\n\r\n" . str_repeat('x', 998),
        "Subject: x\r\n\r\nBcc: this is body text\r\n",
        "Subject: x\r\n\r\n" . str_repeat('é', 499) . "\r\n",
    ] as $wire) {
        $validate = static function () use ($wire): string {
            WireValidator::assertValid($wire);
            return $wire;
        };
        expect($validate())->toBe($wire);
    }

    foreach ([
        str_repeat('x', 999) . "\r\n\r\n",
        "Subject: x\r\n\r\n" . str_repeat('x', 999),
        "Subject: x\r\n\r\n" . str_repeat('é', 500) . "\r\n",
        "Subject: x\r\n\r\nbroken\nline",
        "Subject: x\r\n\r\nbroken\rline",
    ] as $wire) {
        expect(fn() => WireValidator::assertValid($wire))->toThrow(UnsupportedFeatureException::class);
    }

    foreach (["Subject: missing boundary", "Bcc: hidden@example.org\r\n\r\n", "Subject: x\r\nrEsEnT-BcC: hidden@example.org\r\n\r\n"] as $wire) {
        expect(fn() => WireValidator::assertValid($wire))->toThrow(TransportException::class);
    }
});

test('optimized line scan agrees with prior validation on mixed line-ending and length boundaries', function (): void {
    $lengths = [0, 1, 76, 997, 998, 999, 1000, 1024];
    $separators = ["\r\n", "\r", "\n"];
    foreach ($lengths as $a) {
        foreach ($lengths as $b) {
            foreach ($separators as $separator) {
                $wire = "Subject: x\r\n\r\n" . str_repeat('a', $a) . $separator . str_repeat('b', $b);
                $expected = preg_match('/[^\r\n]{999}/', $wire) !== 0
                    || preg_match('/(?<!\r)\n|\r(?!\n)/', $wire) !== 0;
                $rejected = false;
                try {
                    WireValidator::assertValid($wire);
                } catch (UnsupportedFeatureException) {
                    $rejected = true;
                }
                expect($rejected)->toBe($expected);
            }
        }
    }
});
