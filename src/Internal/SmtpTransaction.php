<?php

declare(strict_types=1);

namespace Componenta\Mail\PHPMailer\Internal;

use Componenta\Mail\{Envelope, RecipientResult, RecipientStatus, SendResult};
use Componenta\Mail\Exception\{MailExceptionInterface, TransportException};

/**
 * One transaction on an already connected and negotiated SMTP session.
 *
 * The caller owns the connection and always closes it. A graceful QUIT
 * is attempted only if the command sequence is known to be synchronized.
 *
 * @internal
 */
final class SmtpTransaction
{
    public static function submit(CheckedSmtp $smtp, Envelope $envelope, #[\SensitiveParameter] string $wire): SendResult
    {
        /** @var array<string, RecipientStatus> $statuses */
        $statuses = [];
        /** @var list<\Componenta\Mail\Address> $pending */
        $pending = [];
        $dataAttempted = false;
        $transportId = null;
        $safeQuit = false;
        try {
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
                // RFC 5321 §4.5.3.1.10: legacy servers may report recipient
                // buffer exhaustion as 552 instead of 452. Without reliable
                // distinguishing information, prefer a retryable RCPT result.
                // This exception is strictly local to RCPT, never MAIL/DATA.
                $rejection = $code === 552 ? RecipientStatus::TemporaryFailure : Reply::rejection($code);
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
