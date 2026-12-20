<?php

namespace Tests\Feature\Assistant;

use App\Actions\Mail\CreateMailFolder;
use App\Jobs\RunAssistantTurn;
use App\Models\AssistantAction;
use App\Models\AssistantConversation;
use App\Models\Email;
use App\Models\MailAccount;
use App\Models\MailFolder;
use App\Models\MailRule;
use App\Models\User;
use App\Services\Assistant\AssistantModel;
use App\Services\Assistant\AssistantReply;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;
use Tests\TestCase;

class AssistantTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private MailAccount $account;

    private FakeAssistantModel $model;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        MailRule::forgetMemo();

        $this->user = User::factory()->create();
        $this->account = MailAccount::factory()->create([
            'user_id' => $this->user->id,
            'provider' => MailAccount::PROVIDER_IMAP,
            'email_address' => 'info@example.test',
        ]);
        MailFolder::create(['mail_account_id' => $this->account->id, 'local_name' => 'INBOX', 'remote_path' => 'INBOX']);

        $this->model = new FakeAssistantModel;
        $this->app->instance(AssistantModel::class, $this->model);
    }

    private function alert(string $project): Email
    {
        return Email::factory()->create([
            'mail_account_id' => $this->account->id,
            'folder' => 'INBOX',
            'from_address' => 'noreply@example.test',
            'from_name' => 'Flare',
            'subject' => "[{$project}] 2 new or regressed error groups",
            'thread_id' => 'thread-'.$project,
            'uid' => (string) random_int(1, 99999),
        ]);
    }

    /** Runs the job the last request queued, as the assistant worker would. */
    private function runQueuedTurn(): void
    {
        $jobs = Queue::pushed(RunAssistantTurn::class);
        $this->assertNotEmpty($jobs, 'No assistant turn was queued.');
        $job = $jobs->last();
        $this->assertSame(RunAssistantTurn::QUEUE, $job->queue);
        app()->call([$job, 'handle']);
        Queue::fake();
    }

    /** @return array<string, mixed> */
    private function state(int $conversationId): array
    {
        return $this->actingAs($this->user)->getJson(route('assistant.show', $conversationId))->assertOk()->json();
    }

    public function test_a_question_gets_an_answer(): void
    {
        $this->model->replies[] = FakeAssistantModel::text('You have no unread mail.');

        $id = $this->actingAs($this->user)
            ->postJson(route('assistant.store'), ['message' => 'Anything unread?'])
            ->assertOk()
            ->assertJsonPath('status', AssistantConversation::WORKING)
            ->json('id');

        $this->runQueuedTurn();

        $state = $this->state($id);
        $this->assertSame(AssistantConversation::IDLE, $state['status']);
        $this->assertSame(['user', 'assistant'], array_column($state['items'], 'kind'));
        $this->assertSame('You have no unread mail.', $state['items'][1]['text']);

        // The user's words reach Claude after a context block, which the panel does not show.
        $sent = $this->model->requests[0]['messages'][0]['content'];
        $this->assertStringStartsWith('<context>', $sent[0]['text']);
        $this->assertSame('Anything unread?', $sent[1]['text']);
    }

    public function test_the_flare_request_runs_end_to_end_with_approval(): void
    {
        $alerts = [$this->alert('shop'), $this->alert('cms')];
        $other = Email::factory()->create(['mail_account_id' => $this->account->id, 'folder' => 'INBOX', 'subject' => 'Lunch?', 'thread_id' => 'lunch']);

        $this->mock(CreateMailFolder::class, fn (MockInterface $mock) => $mock->shouldReceive('handle')->once()
            ->andReturnUsing(fn (MailAccount $account, string $name) => MailFolder::create(['mail_account_id' => $account->id, 'local_name' => $name, 'remote_path' => $name])));

        $this->model->replies[] = FakeAssistantModel::tools([['search_mail', ['subject_contains' => 'new or regressed error']]]);
        $this->model->replies[] = FakeAssistantModel::tools([
            ['create_folder', ['account_id' => $this->account->id, 'name' => 'Flare']],
            ['create_rule', [
                'field' => 'subject', 'operator' => 'contains', 'value' => 'new or regressed error',
                'action' => 'file', 'account_id' => $this->account->id, 'folder' => 'Flare', 'apply_to_existing_mail' => true,
            ]],
        ]);
        $this->model->replies[] = FakeAssistantModel::text('Done: Flare alerts now go to Flare.');

        $id = $this->actingAs($this->user)
            ->postJson(route('assistant.store'), ['message' => 'Put all Flare mails in a Flare folder', 'account_id' => $this->account->id, 'folder' => 'INBOX'])
            ->json('id');
        $this->runQueuedTurn();

        // The search ran without asking, and found both alerts.
        $searchResult = json_decode($this->model->requests[1]['messages'][2]['content'][0]['content'], true);
        $this->assertSame(2, $searchResult['total']);

        // The changes wait for the user.
        $state = $this->state($id);
        $this->assertSame(AssistantConversation::AWAITING_APPROVAL, $state['status']);
        $cards = array_values(array_filter($state['items'], fn ($item) => $item['kind'] === 'action'));
        $this->assertSame('Create folder “Flare” on info@example.test', $cards[0]['summary']);
        $this->assertStringContainsString('when the subject contains “new or regressed error”, file it into “Flare”', $cards[1]['summary']);
        $this->assertDatabaseCount('mail_rules', 0);

        // Approving one is not enough to continue.
        $this->postJson(route('assistant.approve', $cards[0]['id']))->assertOk()->assertJsonPath('status', AssistantConversation::AWAITING_APPROVAL);
        Queue::assertNothingPushed();

        $this->postJson(route('assistant.approve', $cards[1]['id']))->assertOk()->assertJsonPath('status', AssistantConversation::WORKING);
        $this->runQueuedTurn();

        $this->assertSame(AssistantConversation::IDLE, $this->state($id)['status']);
        $this->assertDatabaseHas('mail_rules', ['field' => 'subject', 'value' => 'new or regressed error', 'folder' => 'Flare']);

        foreach ($alerts as $alert) {
            $this->assertSame('Flare', $alert->fresh()->folder);
        }
        $this->assertSame('INBOX', $other->fresh()->folder);

        // Both results went back to Claude in one user turn, in call order.
        $results = $this->model->requests[2]['messages'][4]['content'];
        $this->assertCount(2, $results);
        $this->assertSame('Flare', json_decode($results[0]['content'], true)['folder']);
        $this->assertSame(2, json_decode($results[1]['content'], true)['existing_mail']['matched']);
    }

    public function test_a_declined_change_is_not_made_and_claude_hears_so(): void
    {
        $alert = $this->alert('shop');
        MailFolder::create(['mail_account_id' => $this->account->id, 'local_name' => 'Flare', 'remote_path' => 'Flare']);

        $this->model->replies[] = FakeAssistantModel::tools([['move_mail', ['email_ids' => [$alert->id], 'folder' => 'Flare']]]);
        $this->model->replies[] = FakeAssistantModel::text('Okay, left it where it is.');

        $id = $this->actingAs($this->user)->postJson(route('assistant.store'), ['message' => 'Move this to Flare', 'email_id' => $alert->id])->json('id');
        $this->runQueuedTurn();

        $card = collect($this->state($id)['items'])->firstWhere('kind', 'action');
        $this->assertSame('Move 1 conversation to “Flare” on info@example.test', $card['summary']);

        $this->postJson(route('assistant.decline', $card['id']))->assertOk();
        $this->runQueuedTurn();

        $this->assertSame('INBOX', $alert->fresh()->folder);
        $result = $this->model->requests[1]['messages'][2]['content'][0];
        $this->assertTrue($result['is_error']);
        $this->assertStringContainsString('declined', $result['content']);
        $this->assertSame(AssistantAction::DECLINED, AssistantAction::first()->status);

        // The context named the open conversation.
        $this->assertStringContainsString("email_id {$alert->id}", $this->model->requests[0]['messages'][0]['content'][0]['text']);
    }

    public function test_a_change_that_cannot_work_is_reported_without_asking_the_user(): void
    {
        $stranger = MailAccount::factory()->create(['user_id' => User::factory()->create()->id]);

        $this->model->replies[] = FakeAssistantModel::tools([['create_folder', ['account_id' => $stranger->id, 'name' => 'Flare']]]);
        $this->model->replies[] = FakeAssistantModel::text('I could not find that account.');

        $id = $this->actingAs($this->user)->postJson(route('assistant.store'), ['message' => 'Make a folder'])->json('id');
        $this->runQueuedTurn();

        $this->assertSame(AssistantConversation::IDLE, $this->state($id)['status']);
        $result = $this->model->requests[1]['messages'][2]['content'][0];
        $this->assertTrue($result['is_error']);
        $this->assertDatabaseMissing('mail_folders', ['mail_account_id' => $stranger->id]);
    }

    public function test_tools_never_reach_other_peoples_mail(): void
    {
        $stranger = MailAccount::factory()->create(['user_id' => User::factory()->create()->id]);
        $theirs = Email::factory()->create(['mail_account_id' => $stranger->id, 'subject' => 'Secret new or regressed error']);
        $this->alert('shop');

        $this->model->replies[] = FakeAssistantModel::tools([
            ['search_mail', ['subject_contains' => 'regressed']],
            ['read_thread', ['email_id' => $theirs->id]],
        ]);
        $this->model->replies[] = FakeAssistantModel::text('Found one.');

        $this->actingAs($this->user)->postJson(route('assistant.store'), ['message' => 'Find errors', 'email_id' => $theirs->id]);
        $this->runQueuedTurn();

        [$search, $read] = $this->model->requests[1]['messages'][2]['content'];
        $this->assertSame(1, json_decode($search['content'], true)['total']);
        $this->assertTrue($read['is_error']);
        $this->assertStringNotContainsString('Secret', json_encode($this->model->requests));
    }

    public function test_conversations_are_private(): void
    {
        $conversation = AssistantConversation::create(['user_id' => User::factory()->create()->id]);

        $this->actingAs($this->user)->getJson(route('assistant.show', $conversation))->assertNotFound();
        $this->postJson(route('assistant.message', $conversation), ['message' => 'hi'])->assertNotFound();
    }

    public function test_without_a_key_the_conversation_says_so(): void
    {
        $this->model->configured = false;

        $id = $this->actingAs($this->user)->postJson(route('assistant.store'), ['message' => 'Hi'])->json('id');
        $this->runQueuedTurn();

        $state = $this->state($id);
        $this->assertSame(AssistantConversation::FAILED, $state['status']);
        $this->assertStringContainsString('ANTHROPIC_API_KEY', $state['error']);
        $this->assertFalse($this->getJson(route('assistant.index'))->json('configured'));
    }

    public function test_a_failed_turn_can_be_retried_and_new_words_join_the_unanswered_message(): void
    {
        $this->model->failNext = true;
        $this->model->replies[] = FakeAssistantModel::text('Here you go.');

        $id = $this->actingAs($this->user)->postJson(route('assistant.store'), ['message' => 'First'])->json('id');
        $this->runQueuedTurn();
        $this->assertSame(AssistantConversation::FAILED, $this->state($id)['status']);

        $this->postJson(route('assistant.message', $id), ['message' => 'Second'])->assertOk();
        $this->runQueuedTurn();

        $messages = $this->model->requests[0]['messages'];
        $this->assertCount(1, $messages);
        $this->assertSame(['First', 'Second'], [$messages[0]['content'][1]['text'], $messages[0]['content'][3]['text']]);
        $this->assertSame(AssistantConversation::IDLE, $this->state($id)['status']);
    }

    public function test_the_user_cannot_talk_over_pending_changes(): void
    {
        $this->model->replies[] = FakeAssistantModel::tools([['create_folder', ['account_id' => $this->account->id, 'name' => 'Flare']]]);

        $id = $this->actingAs($this->user)->postJson(route('assistant.store'), ['message' => 'Make Flare'])->json('id');
        $this->runQueuedTurn();

        $this->postJson(route('assistant.message', $id), ['message' => 'never mind'])->assertStatus(409);
    }
}

/**
 * Scripted replies in the API's own shape, and a record of every request.
 */
class FakeAssistantModel implements AssistantModel
{
    /** @var list<AssistantReply> */
    public array $replies = [];

    /** @var list<array{system: string, messages: list<array<string, mixed>>, tools: list<array<string, mixed>>}> */
    public array $requests = [];

    public bool $configured = true;

    public bool $failNext = false;

    private static int $ids = 0;

    public function configured(): bool
    {
        return $this->configured;
    }

    public function reply(string $system, array $messages, array $tools): AssistantReply
    {
        if ($this->failNext) {
            $this->failNext = false;

            throw new \RuntimeException('overloaded');
        }

        // Through JSON, as the real request would be.
        $this->requests[] = json_decode((string) json_encode(compact('system', 'messages', 'tools')), true);

        return array_shift($this->replies) ?? self::text('(no more scripted replies)');
    }

    public static function text(string $text): AssistantReply
    {
        return new AssistantReply([['type' => 'text', 'text' => $text]], 'end_turn');
    }

    /** @param  list<array{0: string, 1: array<string, mixed>}>  $calls */
    public static function tools(array $calls): AssistantReply
    {
        $content = [['type' => 'thinking', 'thinking' => '', 'signature' => 'sig']];

        foreach ($calls as [$name, $input]) {
            $content[] = ['type' => 'tool_use', 'id' => 'toolu_'.(++self::$ids), 'name' => $name, 'input' => $input];
        }

        return new AssistantReply($content, 'tool_use');
    }
}
