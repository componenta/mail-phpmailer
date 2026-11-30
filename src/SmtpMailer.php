<?php

declare(strict_types=1);

namespace Componenta\Mail\PHPMailer;

use Componenta\Mail\{Envelope, MailerInterface, Message, RecipientResult, RecipientStatus, SendResult};
use Componenta\Mail\Exception\{MailExceptionInterface, TransportException, UnsupportedFeatureException};
use Componenta\Mail\PHPMailer\Internal\{CheckedSmtp, MimeEncoder, Reply};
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

        /** @var array<string, RecipientStatus> $statuses */
        $statuses = [];
        /** @var list<\Componenta\Mail\Address> $pending */
        $pending = [];
        $dataAttempted = false;
        $transportId = null;
        $safeQuit = false;
        try {
            $this->connect($smtp);
            if ($utf8 && (!$smtp->getServerExt('SMTPUTF8') || !$smtp->getServerExt('8BITMIME'))) {
                throw new UnsupportedFeatureException('SMTP server must advertise SMTPUTF8 and 8BITMIME.');
            }

            if (!$smtp->mail($envelope->sender->email ?? '')) {
                $code = $smtp->replyCode();
                $rejection = Reply::rejection($code);
                $safeQuit = $rejection !== null && $code !== 421;
                return SendResult::uniform($envelope, $rejection ?? RecipientStatus::TemporaryFailure);
            }

            foreach ($envelope->recipients as $recipient) {
                if ($smtp->recipient($recipient->email)) {
                    $pending[] = $recipient;
                    continue;
                }
                $code = $smtp->replyCode();
                $rejection = Reply::rejection($code);
                if ($rejection === null || $code === 421) {
                    // Abort without DATA. Even recipients accepted at RCPT have not
                    // been handed off. Unattempted recipients can safely be retried.
                    return self::result($envelope, $statuses, RecipientStatus::TemporaryFailure);
                }
                $statuses[$recipient->email] = $rejection;
            }

            if ($pending === []) {
                $safeQuit = true;
                return self::result($envelope, $statuses, RecipientStatus::TemporaryFailure);
            }

            $dataAttempted = true;
            $smtp->data($wire);
            $status = $smtp->dataStatus();
            $code = $smtp->replyCode();
            $safeQuit = $code !== 421 && ($status === RecipientStatus::Accepted || Reply::rejection($code) !== null);
            foreach ($pending as $recipient) {
                $statuses[$recipient->email] = $status;
            }
            if ($status === RecipientStatus::Accepted) {
                $id = $smtp->getLastTransactionID();
                if (is_string($id) && preg_match('/\A[\x21-\x7e]{1,256}\z/D', $id) === 1) {
                    $transportId = $id;
                }
            }
            return self::result($envelope, $statuses, RecipientStatus::Unknown, $transportId);
        } catch (\Throwable $e) {
            if ($dataAttempted) {
                // Keep an authoritative final reply even if later metadata parsing
                // fails. Before the terminator, no SMTP handoff was possible.
                return self::result($envelope, $statuses, $smtp->dataStatus(), $transportId);
            }
            if ($e instanceof MailExceptionInterface) {
                throw $e;
            }
            // All RCPT decisions already received remain meaningful. No DATA was sent.
            if ($statuses !== [] || $pending !== []) {
                return self::result($envelope, $statuses, RecipientStatus::TemporaryFailure);
            }
            throw new TransportException('SMTP submission failed before DATA.');
        } finally {
            // Cleanup must not change a known submission outcome. Never send QUIT
            // into a potentially unfinished DATA transaction.
            if ($safeQuit) {
                try {
                    $smtp->quit();
                } catch (\Throwable) {
                }
            }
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

    /** @param array<string, RecipientStatus> $statuses */
    private static function result(
        Envelope $envelope,
        array $statuses,
        RecipientStatus $fallback,
        ?string $transportId = null,
    ): SendResult {
        $results = array_map(
            static fn(\Componenta\Mail\Address $address): RecipientResult => new RecipientResult(
                $address,
                $statuses[$address->email] ?? $fallback,
            ),
            $envelope->recipients,
        );
        return new SendResult($envelope, $results, $transportId);
    }
}
