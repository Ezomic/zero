<?php

namespace Tests\Feature\Inbox;

use App\Jobs\DrainMirrorActionsJob;
use App\Models\Email;
use App\Models\MailAccount;
use App\Models\PendingMirrorAction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ReadingPaneTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Mail HTML in the same-origin frame can make the browser request these
     * pages with the owner's session, so rendering one must not mark anything
     * read (ZERO-141).
     */
    public function test_rendering_a_thread_leaves_it_unread_however_it_is_requested(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $account = MailAccount::factory()->create(['user_id' => $user->id]);
        $email = Email::factory()->create([
            'mail_account_id' => $account->id,
            'subject' => 'Q3 invoice',
            'is_read' => false,
        ]);

        $this->actingAs($user)->get(route('inbox.panel', $email))->assertOk()->assertSee('Q3 invoice');
        $this->actingAs($user)->get(route('inbox.show', $email))->assertOk();
        $this->actingAs($user)->get(route('inbox.index', ['open' => $email->id]))->assertOk();

        $this->assertFalse($email->fresh()->is_read);
        $this->assertSame(0, PendingMirrorAction::count());
        Queue::assertNotPushed(DrainMirrorActionsJob::class);
    }

    public function test_marking_read_takes_the_whole_thread_and_mirrors_only_what_changed(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $account = MailAccount::factory()->create(['user_id' => $user->id]);
        $unread = Email::factory()->count(2)->create(['mail_account_id' => $account->id, 'thread_id' => 't1', 'is_read' => false]);
        $alreadyRead = Email::factory()->create(['mail_account_id' => $account->id, 'thread_id' => 't1', 'is_read' => true]);
        $otherThread = Email::factory()->create(['mail_account_id' => $account->id, 'thread_id' => 't2', 'is_read' => false]);

        $this->actingAs($user)->postJson(route('inbox.markRead', $unread[0]))->assertOk()->assertExactJson(['read' => true]);

        $this->assertTrue($unread[0]->fresh()->is_read);
        $this->assertTrue($unread[1]->fresh()->is_read);
        $this->assertTrue($alreadyRead->fresh()->is_read);
        $this->assertFalse($otherThread->fresh()->is_read);
        $this->assertSame(2, PendingMirrorAction::where('action', 'mark_read')->count());
        Queue::assertPushed(DrainMirrorActionsJob::class);
    }

    public function test_marking_read_only_takes_a_post(): void
    {
        $user = User::factory()->create();
        $account = MailAccount::factory()->create(['user_id' => $user->id]);
        $email = Email::factory()->create(['mail_account_id' => $account->id, 'is_read' => false]);

        $this->actingAs($user)->get("/emails/{$email->id}/read")->assertMethodNotAllowed();

        $this->assertFalse($email->fresh()->is_read);
    }

    public function test_marking_read_is_forbidden_for_another_users_email(): void
    {
        $user = User::factory()->create();
        $email = Email::factory()->create(['mail_account_id' => MailAccount::factory()->create()->id, 'is_read' => false]);

        $this->actingAs($user)->postJson(route('inbox.markRead', $email))->assertForbidden();

        $this->assertFalse($email->fresh()->is_read);
    }

    public function test_panel_forbidden_for_another_users_email(): void
    {
        $user = User::factory()->create();
        $otherAccount = MailAccount::factory()->create();
        $email = Email::factory()->create(['mail_account_id' => $otherAccount->id]);

        $this->actingAs($user)
            ->get(route('inbox.panel', $email))
            ->assertForbidden();
    }

    public function test_index_with_open_param_preloads_that_thread(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $account = MailAccount::factory()->create(['user_id' => $user->id]);
        $email = Email::factory()->create([
            'mail_account_id' => $account->id,
            'subject' => 'Preloaded thread',
        ]);

        $response = $this->actingAs($user)->get(route('inbox.index', ['open' => $email->id]));

        $response->assertOk();
        $response->assertViewHas('openThread', fn ($openThread) => $openThread['email']->is($email));
        $response->assertSee('Preloaded thread');
    }

    public function test_index_ignores_open_param_for_another_users_email(): void
    {
        $user = User::factory()->create();
        MailAccount::factory()->create(['user_id' => $user->id]);
        $otherAccount = MailAccount::factory()->create();
        $email = Email::factory()->create(['mail_account_id' => $otherAccount->id]);

        $response = $this->actingAs($user)->get(route('inbox.index', ['open' => $email->id]));

        $response->assertOk();
        $response->assertViewHas('openThread', null);
    }

    public function test_show_derives_list_context_from_the_opened_email(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $account = MailAccount::factory()->create(['user_id' => $user->id]);
        $email = Email::factory()->create([
            'mail_account_id' => $account->id,
            'folder' => 'SENT',
        ]);

        $response = $this->actingAs($user)->get(route('inbox.show', $email));

        $response->assertOk();
        $response->assertViewHas('folder', 'SENT');
        $response->assertViewHas('selectedAccountId', $account->id);
        $response->assertViewHas('openThread', fn ($openThread) => $openThread['email']->is($email));
    }
}
