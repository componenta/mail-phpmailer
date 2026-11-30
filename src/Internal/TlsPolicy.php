<?php

declare(strict_types=1);

namespace Componenta\Mail\PHPMailer\Internal;

use Componenta\Mail\PHPMailer\SmtpConfig;

/** One TLS security policy for implicit TLS and STARTTLS. @internal */
final class TlsPolicy
{
    public static function clientMethods(): int
    {
        return STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT;
    }

    /** @return array{ssl: array{verify_peer: true, verify_peer_name: true, allow_self_signed: false, peer_name: string, crypto_method: int, cafile?: string}} */
    public static function options(SmtpConfig $config): array
    {
        $ssl = [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
            'peer_name' => $config->host,
            'crypto_method' => self::clientMethods(),
        ];
        if ($config->caFile !== null) {
            $ssl['cafile'] = $config->caFile;
        }
        return ['ssl' => $ssl];
    }
}
