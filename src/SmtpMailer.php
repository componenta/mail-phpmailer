<?php

declare(strict_types=1);

namespace Componenta\Mail\PHPMailer;

use Componenta\Mail\{Envelope, MailerInterface, Message, SendResult};
use Componenta\Mail\Exception\{MailExceptionInterface, TransportException, UnsupportedFeatureException};
use Componenta\Mail\PHPMailer\Internal\{CheckedSmtp, MimeEncoder, SmtpTransaction};
use PHPMailer\PHPMailer\SMTP;

final readonly class SmtpMailer implements MailerInterface
{
    public function __construct(private SmtpConfig $config)
    {
    }

    public function send(Message $message, ?Envelope $envelope = null): SendResult
    {
        $envelope ??= $message->envelope();
        $wire = (new MimeEncoder())->encode($message, $envelope);
        $utf8 = $message->requiresSmtpUtf8($envelope);
        $smtp = new CheckedSmtp();
        $smtp->setDebugLevel(SMTP::DEBUG_OFF);
        $smtp->setTimeout($this->config->timeout);
        $smtp->Timelimit = $this->config->timeout;
        $smtp->setSMTPUTF8($utf8);

        try {
            $this->connect($smtp);
            if ($utf8 && (!$smtp->getServerExt('SMTPUTF8') || !$smtp->getServerExt('8BITMIME'))) {
                throw new UnsupportedFeatureException('SMTP server must advertise SMTPUTF8 and 8BITMIME.');
            }
            return SmtpTransaction::submit($smtp, $envelope, $wire);
        } catch (MailExceptionInterface $e) {
            throw $e;
        } catch (\Throwable) {
            throw new TransportException('SMTP submission failed before DATA.');
        } finally {
            try {
                $smtp->close();
            } catch (\Throwable) {
            }
        }
    }

    private function connect(CheckedSmtp $smtp): void
    {
        if (!function_exists('stream_socket_client')) {
            // PHPMailer can fall back to fsockopen, which cannot apply our TLS context.
            throw new TransportException('SMTP requires stream_socket_client.');
        }
        $config = $this->config;
        $options = ['ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
            'peer_name' => $config->host,
            'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
        ]];
        if ($config->caFile !== null) {
            $options['ssl']['cafile'] = $config->caFile;
        }
        $host = ($config->encryption === Encryption::ImplicitTls ? 'ssl://' : '') . $config->host;
        if (!$smtp->connect($host, $config->port, $config->timeout, $options)
            || $smtp->replyCode() !== 220
        ) {
            throw new TransportException('SMTP connection or greeting failed.');
        }
        self::greet($smtp, $config->helo);
        if ($config->encryption === Encryption::StartTls) {
            if (!$smtp->getServerExt('STARTTLS') || !$smtp->startTLS()) {
                throw new TransportException('Required SMTP STARTTLS negotiation failed.');
            }
            self::greet($smtp, $config->helo);
        }
        if ($config->credentials !== null
            && !$smtp->authenticate($config->credentials->username, $config->credentials->password())
        ) {
            throw new TransportException('SMTP authentication failed.');
        }
    }

    private static function greet(CheckedSmtp $smtp, string $helo): void
    {
        if (!$smtp->hello($helo)) {
            throw new TransportException('SMTP greeting failed.');
        }
    }

}
