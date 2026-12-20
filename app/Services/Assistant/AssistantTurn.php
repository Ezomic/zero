<?php

namespace App\Services\Assistant;

use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\PermissionDeniedException;
use App\Models\AssistantAction;
use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use Illuminate\Support\Facades\Log;

/**
 * Runs a conversation forward until it needs the user: Claude has answered,
 * or it asked for changes that wait for approval.
 *
 * Every step starts from what is stored, so a turn that stops halfway (the
 * user has to approve something, the worker restarts, the API fails) carries
 * on from the same place when it runs again. History is only ever appended
 * to, never rewritten, which keeps Claude's thinking valid across turns.
 */
class AssistantTurn
{
    /** Model calls per turn, so a confused loop ends instead of spending forever. */
    public const MAX_STEPS = 25;

    public function __construct(
        protected AssistantModel $model,
        protected AssistantTools $tools,
    ) {}

    public function run(AssistantConversation $conversation): void
    {
        if (! $this->model->configured()) {
            $this->finish($conversation, AssistantConversation::FAILED, 'The assistant has no Anthropic API key. Set ANTHROPIC_API_KEY.');

            return;
        }

        $conversation->update(['status' => AssistantConversation::WORKING, 'error' => null]);

        try {
            for ($step = 0; $step < self::MAX_STEPS; $step++) {
                $last = AssistantMessage::where('assistant_conversation_id', $conversation->id)->orderByDesc('id')->first();

                if ($last === null) {
                    $this->finish($conversation, AssistantConversation::IDLE);

                    return;
                }

                if ($last->role === 'assistant') {
                    if ($last->toolUses() === []) {
                        $this->finish($conversation, AssistantConversation::IDLE);

                        return;
                    }

                    if (! $this->answerToolCalls($conversation, $last)) {
                        $this->finish($conversation, AssistantConversation::AWAITING_APPROVAL);

                        return;
                    }

                    continue;
                }

                $reply = $this->ask($conversation);

                if ($reply->stopReason === 'refusal') {
                    $this->finish($conversation, AssistantConversation::IDLE, 'Claude declined to answer that.');

                    return;
                }

                if ($reply->stopReason === 'max_tokens') {
                    $this->finish($conversation, AssistantConversation::IDLE, 'The answer was cut short.');

                    return;
                }
            }

            $this->finish($conversation, AssistantConversation::IDLE, 'Stopped after '.self::MAX_STEPS.' steps. Ask again to continue.');
        } catch (AuthenticationException|PermissionDeniedException $e) {
            Log::warning('Assistant turn refused by the API.', ['conversation' => $conversation->id, 'exception' => $e::class]);
            $this->finish($conversation, AssistantConversation::FAILED, 'Anthropic refused the API key. Check ANTHROPIC_API_KEY.');
        } catch (\Throwable $e) {
            Log::warning('Assistant turn failed.', ['conversation' => $conversation->id, 'exception' => $e::class, 'message' => $e->getMessage()]);
            $this->finish($conversation, AssistantConversation::FAILED, 'Claude could not be reached. Try again in a moment.');
        }
    }

    protected function ask(AssistantConversation $conversation): AssistantReply
    {
        $history = AssistantMessage::where('assistant_conversation_id', $conversation->id)->orderBy('id')->get()
            ->map(fn (AssistantMessage $message): array => $message->toApi())
            ->values()
            ->all();

        $reply = $this->model->reply(AssistantPrompt::SYSTEM, $history, $this->tools->definitions());

        $message = AssistantMessage::create([
            'assistant_conversation_id' => $conversation->id,
            'role' => 'assistant',
            'content' => $reply->content,
            'stop_reason' => $reply->stopReason,
            'input_tokens' => $reply->inputTokens,
            'output_tokens' => $reply->outputTokens,
        ]);

        $this->recordChanges($conversation, $message);

        return $reply;
    }

    /**
     * Turns each change Claude asked for into an action card. An input that
     * could never work fails at once, so it is reported to Claude without the
     * user having to approve a mistake.
     */
    protected function recordChanges(AssistantConversation $conversation, AssistantMessage $message): void
    {
        $user = $conversation->requireUser();

        foreach ($message->toolUses() as $call) {
            $tool = (string) ($call['name'] ?? '');

            if (! $this->tools->isChange($tool)) {
                continue;
            }

            $input = is_array($call['input'] ?? null) ? $call['input'] : [];

            try {
                $summary = $this->tools->describe($user, $tool, $input);
                $status = AssistantAction::PENDING;
                $result = null;
            } catch (ToolFailed $e) {
                $summary = $tool;
                $status = AssistantAction::FAILED;
                $result = $e->getMessage();
            }

            AssistantAction::create([
                'assistant_conversation_id' => $conversation->id,
                'assistant_message_id' => $message->id,
                'tool_use_id' => (string) ($call['id'] ?? ''),
                'tool' => $tool,
                'input' => $input,
                'summary' => $summary,
                'status' => $status,
                'result' => $result,
            ]);
        }
    }

    /**
     * Answers every tool call of the message in one user turn, as the API
     * requires. Returns false, having done nothing, while a change still
     * waits for the user.
     */
    protected function answerToolCalls(AssistantConversation $conversation, AssistantMessage $message): bool
    {
        $actions = AssistantAction::where('assistant_message_id', $message->id)->get()->keyBy('tool_use_id');

        if ($actions->contains(fn (AssistantAction $action): bool => $action->status === AssistantAction::PENDING)) {
            return false;
        }

        $user = $conversation->requireUser();
        $results = [];

        foreach ($message->toolUses() as $call) {
            $id = (string) ($call['id'] ?? '');
            $tool = (string) ($call['name'] ?? '');
            $input = is_array($call['input'] ?? null) ? $call['input'] : [];

            if (! $this->tools->isChange($tool)) {
                $results[] = $this->result($id, fn () => $this->tools->run($user, $tool, $input));

                continue;
            }

            $action = $actions->get($id);

            if ($action === null) {
                $results[] = $this->errorResult($id, 'This change was not recorded, so it was not made.');

                continue;
            }

            $results[] = $this->resultFor($user, $action);
        }

        AssistantMessage::create([
            'assistant_conversation_id' => $conversation->id,
            'role' => 'user',
            'content' => $results,
        ]);

        return true;
    }

    /** @return array<string, mixed> */
    protected function resultFor(\App\Models\User $user, AssistantAction $action): array
    {
        if ($action->status === AssistantAction::DECLINED) {
            return $this->errorResult($action->tool_use_id, 'The user declined this change. It was not made.');
        }

        if ($action->status === AssistantAction::APPROVED) {
            try {
                $output = $this->tools->run($user, $action->tool, $action->input);
                $action->update(['status' => AssistantAction::DONE, 'result' => (string) json_encode($output, JSON_UNESCAPED_UNICODE)]);
            } catch (\Throwable $e) {
                $message = $e instanceof ToolFailed ? $e->getMessage() : 'It failed: '.$e->getMessage();
                $action->update(['status' => AssistantAction::FAILED, 'result' => $message]);
            }
        }

        return $action->status === AssistantAction::DONE
            ? ['type' => 'tool_result', 'tool_use_id' => $action->tool_use_id, 'content' => (string) $action->result]
            : $this->errorResult($action->tool_use_id, (string) $action->result);
    }

    /**
     * @param  callable(): array<mixed>  $run
     * @return array<string, mixed>
     */
    protected function result(string $id, callable $run): array
    {
        try {
            return ['type' => 'tool_result', 'tool_use_id' => $id, 'content' => (string) json_encode($run(), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)];
        } catch (ToolFailed $e) {
            return $this->errorResult($id, $e->getMessage());
        } catch (\Throwable $e) {
            Log::warning('Assistant tool failed.', ['exception' => $e::class, 'message' => $e->getMessage()]);

            return $this->errorResult($id, 'The tool failed: '.$e->getMessage());
        }
    }

    /** @return array<string, mixed> */
    protected function errorResult(string $id, string $message): array
    {
        return ['type' => 'tool_result', 'tool_use_id' => $id, 'content' => $message, 'is_error' => true];
    }

    protected function finish(AssistantConversation $conversation, string $status, ?string $error = null): void
    {
        $conversation->update(['status' => $status, 'error' => $error]);
    }
}
