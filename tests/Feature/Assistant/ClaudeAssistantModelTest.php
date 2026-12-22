<?php

namespace Tests\Feature\Assistant;

use App\Services\Assistant\ClaudeAssistantModel;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Tests\TestCase;

class ClaudeAssistantModelTest extends TestCase
{
    public function test_a_chat_survives_a_change_to_the_tools(): void
    {
        config(['services.anthropic.key' => 'test-key', 'services.anthropic.model' => 'claude-opus-5-5']);

        $api = new MockHandler([new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
            'id' => 'msg_1',
            'type' => 'message',
            'role' => 'assistant',
            'model' => 'claude-opus-5-5',
            'content' => [['type' => 'text', 'text' => 'ok']],
            'stop_reason' => 'end_turn',
            'stop_sequence' => null,
            'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
        ]))]);

        $model = new class($api) extends ClaudeAssistantModel
        {
            public function __construct(private MockHandler $api) {}

            protected function transporter(): ClientInterface
            {
                return new Client(['handler' => HandlerStack::create($this->api)]);
            }
        };

        $reply = $model->reply('Prompt', [['role' => 'user', 'content' => [['type' => 'text', 'text' => 'hi']]]], []);
        $request = $api->getLastRequest();
        $this->assertNotNull($request);
        $body = json_decode((string) $request->getBody(), true);

        $this->assertSame('end_turn', $reply->stopReason);
        $this->assertSame(['type' => 'adaptive', 'block_binding' => ['prefix_mismatch_behavior' => 'drop_block']], $body['thinking'] ?? null);
        $this->assertStringContainsString('thinking-binding-controls-2026-08-01', $request->getHeaderLine('anthropic-beta'));
    }
}
