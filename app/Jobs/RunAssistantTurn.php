<?php

namespace App\Jobs;

use App\Models\AssistantConversation;
use App\Services\Assistant\AssistantTurn;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;

/**
 * Carries a conversation forward on its own queue, so a reply never waits
 * behind a mailbox sync.
 *
 * Only one runs per conversation. A second one (an approval while the turn is
 * still finishing) waits for it rather than being dropped, and then finds
 * the conversation where the first left it.
 */
class RunAssistantTurn implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const QUEUE = 'assistant';

    // Releases while another turn runs count as attempts; failures do not
    // reach the queue, AssistantTurn records them on the conversation.
    public int $tries = 60;

    public int $maxExceptions = 1;

    public int $timeout = 900;

    public bool $deleteWhenMissingModels = true;

    public function __construct(
        public AssistantConversation $conversation,
    ) {
        $this->onQueue(self::QUEUE);
    }

    /** @return array<int, object> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('assistant-'.$this->conversation->id))->releaseAfter(3)->expireAfter($this->timeout + 60)];
    }

    public function handle(AssistantTurn $turn): void
    {
        $turn->run($this->conversation->refresh());
    }
}
