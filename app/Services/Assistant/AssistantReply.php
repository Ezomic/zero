<?php

namespace App\Services\Assistant;

/**
 * What the model answered: its content exactly as the API returned it, in
 * the API's own (snake_case) shape, so it can be stored and sent back as is.
 */
final readonly class AssistantReply
{
    /** @param  list<array<string, mixed>>  $content */
    public function __construct(
        public array $content,
        public string $stopReason,
        public int $inputTokens = 0,
        public int $outputTokens = 0,
    ) {}
}
