<?php

namespace App\Support;

/** What a message is to its reader. No label means nobody could tell. */
enum MailLabel: string
{
    case NeedsReply = 'needs_reply';
    case Fyi = 'fyi';
    case Receipt = 'receipt';
    case Newsletter = 'newsletter';

    /** Who set the label on a message. */
    public const SOURCE_AI = 'ai';

    public const SOURCE_USER = 'user';

    public function title(): string
    {
        return match ($this) {
            self::NeedsReply => 'Needs reply',
            self::Fyi => 'FYI',
            self::Receipt => 'Receipt',
            self::Newsletter => 'Newsletter',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $label): string => $label->value, self::cases());
    }
}
