<?php

namespace App\Support\MailRules;

use App\Models\Email;
use App\Support\MailLabel;

/**
 * What a rule is allowed to look at on a message: the sender, the people it
 * was addressed to, the decoded subject and its label. The label is null while
 * a message is being stored, so no label rule can match then.
 */
final readonly class MessageFacts
{
    /** @param list<string> $recipients "Name <address>" or bare addresses, To and Cc together */
    public function __construct(
        public ?string $fromAddress,
        public ?string $fromName,
        public array $recipients,
        public string $subject,
        public ?MailLabel $label = null,
    ) {}

    /** The facts of a message that is already stored. */
    public static function of(Email $email): self
    {
        $recipients = [];

        foreach ([$email->to_addresses, $email->cc_addresses] as $list) {
            foreach (is_array($list) ? $list : [] as $recipient) {
                if (is_string($recipient)) {
                    $recipients[] = $recipient;
                }
            }
        }

        return new self($email->from_address, $email->from_name, $recipients, (string) $email->subject, $email->label);
    }
}
