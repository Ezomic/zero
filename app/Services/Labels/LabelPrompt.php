<?php

namespace App\Services\Labels;

use App\Models\Email;
use Illuminate\Support\Str;

/** The part of a message the model gets to see. */
class LabelPrompt
{
    /** Enough to tell what a message is; the rest is mostly quoted history. */
    public const BODY_CHARACTERS = 6000;

    protected const HEADER_CHARACTERS = 500;

    public static function for(Email $email): string
    {
        $body = (string) ($email->body_text ?: strip_tags((string) $email->body_html));

        $lines = [
            'Mailbox owner: '.self::line($email->mailAccount?->email_address),
            '',
            '<email>',
            'From: '.self::line(trim($email->from_name.' <'.$email->from_address.'>')),
            'To: '.self::line(implode(', ', $email->recipientList())),
            'Cc: '.self::line(implode(', ', $email->ccList())),
            'Subject: '.self::line($email->subject),
            'Has an unsubscribe link: '.($email->list_unsubscribe ? 'yes' : 'no'),
            '',
            self::inert(Str::limit(trim(mb_scrub($body, 'UTF-8')), self::BODY_CHARACTERS, ' [cut]')),
            '</email>',
        ];

        return implode("\n", $lines);
    }

    protected static function line(?string $value): string
    {
        $flat = preg_replace('/\s+/u', ' ', mb_scrub((string) $value, 'UTF-8')) ?? '';

        return self::inert(Str::limit(trim($flat), self::HEADER_CHARACTERS, ' [cut]'));
    }

    /** Mail cannot close the block it is quoted in. */
    protected static function inert(string $text): string
    {
        return preg_replace('/<(\s*\/?\s*email\s*)>/i', '[$1]', $text) ?? '';
    }
}
