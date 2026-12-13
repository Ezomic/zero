<?php

namespace App\Support;

use Webklex\PHPIMAP\Attachment;
use Webklex\PHPIMAP\Message;
use Webklex\PHPIMAP\Part;

/**
 * The readable body and the real attachments of a fetched message.
 *
 * webklex only descends into a nested multipart when it splits into more than
 * one child (Structure::parsePart(), still so in 6.2.0). A multipart/related
 * wrapping a single text/html part, which is how the Belastingdienst sends its
 * confirmation codes, therefore comes back as one opaque part that webklex
 * files as an attachment: the reading pane showed only the disclaimer their
 * gateway appended after it, and the message itself sat undecoded behind a
 * nameless .html chip.
 *
 * When a message has such a part, every top-level part is parsed again as a
 * message of its own and the results are joined in document order, as webklex
 * joins sibling bodies, so an unwrapped body lands where it stood in the mail.
 * Every other message is read exactly as before.
 */
final class MessageContent
{
    /** Deep enough for any real mail; stops a crafted one from recursing on. */
    private const MAX_DEPTH = 5;

    /**
     * @param  list<Attachment>  $attachments
     */
    private function __construct(
        public readonly ?string $html,
        public readonly ?string $text,
        public readonly array $attachments,
    ) {}

    public static function of(Message $message): self
    {
        return self::read($message, 0);
    }

    private static function read(Message $message, int $depth): self
    {
        $parts = $message->getStructure()->parts ?? [];

        if ($depth >= self::MAX_DEPTH || ! self::hasWrappedMultipart($parts)) {
            return new self(
                $message->getHTMLBody() ?: null,
                $message->getTextBody() ?: null,
                array_values(array_filter(
                    $message->getAttachments()->all(),
                    fn ($attachment) => $attachment instanceof Attachment,
                )),
            );
        }

        $html = [];
        $text = [];
        $attachments = [];

        foreach ($parts as $part) {
            $inner = self::read(
                Message::fromString($part->getHeader()?->raw."\r\n".$part->content, $message->getConfig()),
                $depth + 1,
            );

            if ($inner->html !== null) {
                $html[] = $inner->html;
            }

            if ($inner->text !== null) {
                $text[] = $inner->text;
            }

            array_push($attachments, ...$inner->attachments);
        }

        return new self(
            $html === [] ? null : implode("\n", $html),
            $text === [] ? null : implode("\n", $text),
            $attachments,
        );
    }

    /**
     * @param  array<Part>  $parts
     */
    private static function hasWrappedMultipart(array $parts): bool
    {
        foreach ($parts as $part) {
            if (str_starts_with(strtolower((string) $part->content_type), 'multipart/')) {
                return true;
            }
        }

        return false;
    }
}
