<?php

declare(strict_types=1);

namespace Componenta\Mail\PHPMailer\Internal;

use Componenta\Mail\Exception\UnsupportedFeatureException;
use Componenta\Mail\Message;
use PHPMailer\PHPMailer\PHPMailer;

/** Uses PHPMailer for MIME construction; only adapts semantics PHPMailer does not preserve. @internal */
final class MimeMessage extends PHPMailer
{
    public function __construct(private readonly Message $message)
    {
        parent::__construct(true);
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
        return $prefix . parent::createHeader();
    }

    /**
     * Encode Unicode display names/subject with bounded RFC 2047 encoded words,
     * even for SMTPUTF8. PHPMailer's SMTPUTF8 mode returns raw phrases without quoting.
     * @param string $str
     * @param string $position
     */
    public function encodeHeader($str, $position = 'text'): string
    {
        if (preg_match('/[^\x00-\x7f]/', $str) === 1 || str_contains($str, '=?')) {
            $words = [];
            for ($offset = 0, $length = strlen($str); $offset < $length;) {
                $chunk = mb_strcut($str, $offset, 45, 'UTF-8');
                if ($chunk === '') {
                    throw new UnsupportedFeatureException('Unable to encode mail header.');
                }
                $words[] = '=?UTF-8?B?' . base64_encode($chunk) . '?=';
                $offset += strlen($chunk);
            }
            return implode("\r\n ", $words);
        }
        $utf8 = $this->UseSMTPUTF8;
        $this->UseSMTPUTF8 = false;
        try {
            return parent::encodeHeader($str, $position);
        } finally {
            $this->UseSMTPUTF8 = $utf8;
        }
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
        if (strlen($value) <= 60 && preg_match('/\A[\x20-\x7e]+\z/D', $value) === 1) {
            return ";\r\n " . $name . '="' . addcslashes($value, "\\\"") . '"';
        }

        // Split between encoded octets, never inside a %HH escape. All segments
        // are encoded; the charset/language prefix appears only in segment zero.
        $segments = [];
        $segment = '';
        for ($i = 0, $length = strlen($value); $i < $length; ++$i) {
            $octet = rawurlencode($value[$i]);
            if (strlen($segment) + strlen($octet) > 42) {
                $segments[] = $segment;
                $segment = '';
            }
            $segment .= $octet;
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
