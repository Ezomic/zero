<?php

namespace App\Services\Labels;

use App\Support\MailLabel;

/**
 * Decides what one message is. An interface so tests can script the answers.
 */
interface LabelModel
{
    public function configured(): bool;

    /**
     * The label, or null when the model is unsure or declines. Throws when
     * the request itself fails, so the caller can try again later.
     */
    public function label(string $message): ?MailLabel;
}
