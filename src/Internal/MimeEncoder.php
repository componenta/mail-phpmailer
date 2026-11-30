<?php

declare(strict_types=1);

namespace Componenta\Mail\PHPMailer\Internal;

use Componenta\Mail\{Envelope, Message};
use Componenta\Mail\Exception\{MailExceptionInterface, TransportException, UnsupportedFeatureException};
use PHPMailer\PHPMailer\{Exception, PHPMailer};

/** @internal */
final class MimeEncoder
{
    public function encode(Message $message, Envelope $envelope): string
    {
        $mailer = new MimeMessage($message);
        $mailer->isSMTP();
        $mailer->CharSet = PHPMailer::CHARSET_UTF8;
        $mailer->Encoding = PHPMailer::ENCODING_BASE64;
        $mailer->AllowEmpty = true;
        $mailer->XMailer = null;
        $mailer->UseSMTPUTF8 = $message->requiresSmtpUtf8() || $envelope->requiresSmtpUtf8();

        try {
            $mailer->isHTML($message->body->html !== null);
            $mailer->Body = PHPMailer::normalizeBreaks($message->body->html ?? $message->body->text ?? '', "\r\n");
            $mailer->AltBody = $message->body->html === null
                ? '' : PHPMailer::normalizeBreaks($message->body->text ?? '', "\r\n");

            foreach ($message->attachments as $attachment) {
                // Base64 is not valid for encapsulated multipart and many message subtypes.
                if (str_starts_with($attachment->mediaType, 'multipart/')
                    || str_starts_with($attachment->mediaType, 'message/')
                ) {
                    throw new UnsupportedFeatureException('Encapsulated multipart and message attachments are not supported.');
                }
            }
            self::check($mailer->preSend());
            $wire = $mailer->getSentMIMEMessage();
        } catch (MailExceptionInterface $e) {
            throw $e;
        } catch (Exception) {
            // Do not attach a library exception: diagnostics can contain addresses/body.
            throw new UnsupportedFeatureException('PHPMailer cannot encode this message.');
        } catch (\Throwable) {
            throw new TransportException('Mail encoding failed before submission.');
        }

        // PHPMailer's SMTP::data splits overlong lines, potentially corrupting headers.
        // Reject before any SMTP connection rather than silently rewriting.
        if (preg_match('/[^\r\n]{999}/', $wire) !== 0
            || preg_match('/(?<!\r)\n|\r(?!\n)/', $wire) !== 0
        ) {
            throw new UnsupportedFeatureException('Encoded message exceeds SMTP line limits or has invalid line endings.');
        }
        $separator = strpos($wire, "\r\n\r\n");
        if ($separator === false || preg_match('/(?:\A|\r\n)(?:Bcc|Resent-Bcc):/i', substr($wire, 0, $separator)) !== 0) {
            throw new TransportException('Unsafe or invalid message headers.');
        }
        return $wire;
    }

    private static function check(bool $ok): void
    {
        if (!$ok) {
            throw new UnsupportedFeatureException('PHPMailer cannot represent this message without loss.');
        }
    }
}
