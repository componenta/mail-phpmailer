<?php

declare(strict_types=1);

namespace Componenta\Mail\PHPMailer\Internal;

use Componenta\Mail\{Address, Message};
use Componenta\Mail\Exception\InvalidMessageException;
use PHPMailer\PHPMailer\PHPMailer;

use function implode;
use function preg_match;
use function str_contains;

/** Uses PHPMailer for MIME construction; only adapts semantics PHPMailer does not preserve. @internal */
final class MimeMessage extends PHPMailer
{
    /** @var string Keep PHPMailer's inherited static line ending state private to this subclass. */
    protected static $LE = self::CRLF;

    public function __construct(private readonly Message $message)
    {
        parent::__construct(true);

        // The core has already validated these immutable values. PHPMailer's
        // public setters trim display names, deduplicate case-insensitively and
        // mutate a process-global validator for EAI. Populate only the fields
        // consumed by its MIME renderer, never call its send()/postSend().
        $this->From = $message->from->email;
        $this->FromName = $message->from->name;
        $this->to = self::pairs($message->to);
        $this->cc = self::pairs($message->cc);
        $this->bcc = self::pairs($message->bcc);
        $this->ReplyTo = self::pairs($message->replyTo);
        // Do not build PHPMailer's transport recipient index. This instance
        // only renders MIME; SMTPUTF8 and the actual recipient set are owned
        // by the Componenta message/envelope and the SMTP adapter.
    }

    /** @param string $address
     * @param mixed $patternselect
     */
    public static function validateAddress($address, $patternselect = null): bool
    {
        try {
            return (new Address($address))->email === $address;
        } catch (InvalidMessageException) {
            return false;
        }
    }

    /** @param list<Address> $addresses
     * @return list<array{string, string}>
     */
    private static function pairs(array $addresses): array
    {
        return array_map(static fn(Address $address): array => [$address->email, $address->name], $addresses);
    }

    protected function serverHostname(): string
    {
        // The core's domain is already validated. PHPMailer's default
        // implementation interprets "0" as empty and rejects some numeric
        // DNS names, allowing an unrelated host to replace the sender domain.
        return $this->message->from->domain;
    }

    public function alternativeExists(): bool
    {
        return $this->message->body->html !== null && $this->message->body->text !== null;
    }

    public function attachmentExists(): bool
    {
        foreach ($this->message->attachments as $attachment) {
            if (!$attachment->isInline()) {
                return true;
            }
        }
        return false;
    }

    public function inlineImageExists(): bool
    {
        foreach ($this->message->attachments as $attachment) {
            if ($attachment->isInline()) {
                return true;
            }
        }
        return false;
    }

    public function createBody(): string
    {
        // SMTPUTF8 concerns header addresses. Keep MIME parts base64 even when
        // PHPMailer would otherwise force 8bit body encoding in SMTPUTF8 mode.
        $utf8 = $this->UseSMTPUTF8;
        $this->UseSMTPUTF8 = false;
        try {
            return parent::createBody();
        } finally {
            $this->UseSMTPUTF8 = $utf8;
        }
    }

    public function createHeader(): string
    {
        // PHPMailer's Sender property is the SMTP reverse path, not the RFC 5322 Sender header.
        $sender = $this->message->sender;
        $prefix = $sender === null ? '' : $this->addrAppend('Sender', [[$sender->email, $sender->name]]);
        $headers = parent::createHeader();
        foreach ($this->message->headers->values as $name => $value) {
            $headers .= HeaderWriter::supplemental($name, $value);
        }
        return $prefix . $headers;
    }

    /** @param string $type
     * @param list<array{string, string}> $addr
     */
    public function addrAppend($type, $addr): string
    {
        return HeaderWriter::addresses($type, $addr);
    }

    /** @param string $name
     * @param string $value
     */
    public function headerLine($name, $value): string
    {
        // Use the original subject, not PHPMailer's trimmed Subject property.
        if ($name === 'Subject') {
            return HeaderWriter::text($name, $this->message->subject);
        }
        // PHPMailer emits the mandatory RFC 2387 type parameter for nested
        // related parts but omits it from the top-level inline-only case.
        if ($this->message_type === 'inline' && $name === 'Content-Type'
            && $value === self::CONTENT_TYPE_MULTIPART_RELATED . ';'
        ) {
            $value .= ' type="' . self::CONTENT_TYPE_TEXT_HTML . '";';
        }
        return parent::headerLine($name, $value);
    }

    /**
     * PHPMailer skips identical parts and uses RFC 2047 encoded words in filename
     * parameters. Preserve every attachment and use RFC 2231 parameters instead.
     * PHPMailer still supplies boundaries, multipart structure and base64 encoding.
     * @param string $disposition_type
     * @param string $boundary
     */
    protected function attachAll($disposition_type, $boundary): string
    {
        $mime = [];
        foreach ($this->message->attachments as $attachment) {
            $disposition = $attachment->isInline() ? 'inline' : 'attachment';
            if ($disposition !== $disposition_type) {
                continue;
            }
            $mime[] = '--' . $boundary . "\r\n";
            $mime[] = 'Content-Type: ' . $attachment->mediaType . self::parameter('name', $attachment->filename) . "\r\n";
            $mime[] = "Content-Transfer-Encoding: base64\r\n";
            if ($attachment->contentId !== null) {
                $mime[] = 'Content-ID: <' . $attachment->contentId . ">\r\n";
            }
            $mime[] = 'Content-Disposition: ' . $disposition . self::parameter('filename', $attachment->filename) . "\r\n\r\n";
            $mime[] = $this->encodeString($attachment->content, self::ENCODING_BASE64) . "\r\n";
        }
        $mime[] = '--' . $boundary . "--\r\n";
        return implode('', $mime);
    }

    private static function parameter(string $name, string $value): string
    {
        if (strlen($value) <= 60 && preg_match('/\A[\x20-\x7e]+\z/D', $value) === 1
            && !str_contains($value, '=?')
        ) {
            // Escaping quotes increases the wire length. Check the actual
            // folded line before deciding that a quoted parameter fits.
            $line = ' ' . $name . '="' . addcslashes($value, "\\\"") . '"';
            if (strlen($line) <= 76) {
                return ";\r\n" . $line;
            }
        }

        // Split only between complete UTF-8 characters. Splitting inside a
        // multi-byte sequence makes individual RFC 2231 continuations fail
        // decoding in mail clients that decode each continuation separately.
        $segments = [];
        $segment = '';
        foreach (mb_str_split($value, 1, 'UTF-8') as $character) {
            $encoded = rawurlencode($character);
            if (strlen($segment) + strlen($encoded) > 42) {
                $segments[] = $segment;
                $segment = '';
            }
            $segment .= $encoded;
        }
        $segments[] = $segment;
        if (count($segments) === 1) {
            return ";\r\n " . $name . "*=UTF-8''" . $segments[0];
        }
        $result = '';
        foreach ($segments as $i => $part) {
            $result .= ";\r\n " . $name . '*' . $i . '*=' . ($i === 0 ? "UTF-8''" : '') . $part;
        }
        return $result;
    }
}
