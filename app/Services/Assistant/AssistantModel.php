<?php

namespace App\Services\Assistant;

use Anthropic\Beta\Messages\BetaTool;

/**
 * One request to the model. An interface so tests can script the replies.
 */
interface AssistantModel
{
    public function configured(): bool;

    /**
     * @param  list<array{role: string, content: mixed}>  $messages
     * @param  list<BetaTool>  $tools
     */
    public function reply(string $system, array $messages, array $tools): AssistantReply;
}
