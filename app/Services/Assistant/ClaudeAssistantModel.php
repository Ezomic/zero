<?php

namespace App\Services\Assistant;

use Anthropic\Beta\Messages\BetaAssistantMessageParam;
use Anthropic\Beta\Messages\BetaOutputConfig\Effort;
use Anthropic\Beta\Messages\BetaThinkingBlockBinding;
use Anthropic\Beta\Messages\BetaThinkingConfigAdaptive;
use Anthropic\Beta\Messages\BetaThinkingPrefixMismatchBehavior;
use Anthropic\Beta\Messages\BetaUserMessageParam;
use Anthropic\Client;
use Anthropic\RequestOptions;
use GuzzleHttp\Client as Guzzle;
use Psr\Http\Client\ClientInterface;

/**
 * The assistant's requests to the Messages API.
 *
 * Server-side fallbacks are on: when the model declines for policy reasons,
 * the API retries on its default substitute instead of the turn just
 * stopping. The whole conversation is cached from the top, so each turn of
 * a tool loop pays full price only for what is new.
 */
class ClaudeAssistantModel implements AssistantModel
{
    public const TIMEOUT_SECONDS = 300;

    protected const MAX_TOKENS = 16000;

    public function configured(): bool
    {
        return $this->key() !== '';
    }

    public function reply(string $system, array $messages, array $tools): AssistantReply
    {
        $client = new Client(
            apiKey: $this->key(),
            requestOptions: RequestOptions::with(
                maxRetries: 2,
                transporter: $this->transporter(),
            ),
            // Tracing can export message content, and mail must not leave this request.
            openTelemetry: false,
        );

        $message = $client->beta->messages->create(
            maxTokens: self::MAX_TOKENS,
            messages: array_map(
                fn (array $message): BetaUserMessageParam|BetaAssistantMessageParam => $message['role'] === 'assistant'
                    ? BetaAssistantMessageParam::fromArray($message)
                    : BetaUserMessageParam::fromArray($message),
                $messages,
            ),
            model: $this->config('model', 'claude-opus-5-5'),
            cacheControl: ['type' => 'ephemeral'],
            fallbacks: 'default',
            outputConfig: ['effort' => Effort::tryFrom($this->config('effort', 'medium')) ?? Effort::MEDIUM],
            system: $system,
            // Earlier thinking is only valid with the same prompt and tools, so
            // a deploy that changes either would fail every open chat with a
            // 400. Dropping it costs the chat some reasoning and nothing else.
            thinking: BetaThinkingConfigAdaptive::with(
                blockBinding: BetaThinkingBlockBinding::with(prefixMismatchBehavior: BetaThinkingPrefixMismatchBehavior::DROP_BLOCK),
            ),
            tools: $tools,
            betas: ['server-side-fallback-2026-07-01', 'thinking-binding-controls-2026-08-01'],
        );

        /** @var list<array<string, mixed>> $content */
        $content = json_decode((string) json_encode($message->content), true) ?: [];

        return new AssistantReply(
            content: $content,
            stopReason: (string) $message->stopReason,
            inputTokens: (int) ($message->usage->inputTokens ?? 0),
            outputTokens: (int) ($message->usage->outputTokens ?? 0),
        );
    }

    protected function transporter(): ClientInterface
    {
        return new Guzzle(['timeout' => self::TIMEOUT_SECONDS]);
    }

    protected function key(): string
    {
        return $this->config('key', '');
    }

    protected function config(string $name, string $default): string
    {
        $value = config("services.anthropic.{$name}");

        return is_string($value) && trim($value) !== '' ? trim($value) : $default;
    }
}
