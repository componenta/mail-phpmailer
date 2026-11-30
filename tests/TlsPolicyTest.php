<?php

declare(strict_types=1);

use Componenta\Mail\PHPMailer\{Encryption, SmtpConfig};
use Componenta\Mail\PHPMailer\Internal\TlsPolicy;

test('TLS context fixes peer verification and protocol versions independently of PHP defaults', function (): void {
    // The explicit stream options are a security contract, not an incidental
    // representation. Deleting them may be equivalent with today's PHP
    // defaults, but would leave verification at the mercy of the runtime.
    $methods = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
    expect(TlsPolicy::clientMethods())->toBe($methods);
    foreach ([Encryption::StartTls, Encryption::ImplicitTls] as $mode) {
        $config = new SmtpConfig('smtp.example.org', $mode, helo: 'client.example.net');
        $context = stream_context_create(TlsPolicy::options($config));
        expect(stream_context_get_options($context))->toBe(['ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
            'peer_name' => 'smtp.example.org',
            'crypto_method' => $methods,
        ]]);
    }
});

test('TLS context uses only the caller supplied trusted CA file', function (): void {
    $file = tempnam(sys_get_temp_dir(), 'componenta-ca-');
    if ($file === false) {
        throw new RuntimeException('Cannot create CA fixture.');
    }
    try {
        $context = stream_context_create(TlsPolicy::options(new SmtpConfig('smtp.example.org', caFile: $file)));
        $options = stream_context_get_options($context)['ssl'];
        expect($options['cafile'])->toBe($file);
        expect($options['verify_peer'])->toBeTrue();
        expect($options['verify_peer_name'])->toBeTrue();
        expect($options['allow_self_signed'])->toBeFalse();
    } finally {
        unlink($file);
    }
});
