<?php

namespace Tests\Feature\Inbox;

use App\Jobs\DrainMirrorActionsJob;
use App\Models\Email;
use App\Models\MailAccount;
use App\Models\PendingMirrorAction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class SelectWholeListTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private MailAccount $account;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->user = User::factory()->create();
        $this->account = MailAccount::factory()->create(['user_id' => $this->user->id]);
    }

    /** @param  array<string, mixed>  $with */
    private function mail(string $thread, array $with = []): Email
    {
        return Email::factory()->create($with + [
            'mail_account_id' => $this->account->id,
            'thread_id' => $thread,
            'folder' => 'Bulk',
            'uid' => 'uid-'.$thread.'-'.uniqid(),
            'remote_folder_path' => 'remote-bulk',
            'is_read' => false,
            'is_archived' => false,
            'is_deleted' => false,
        ]);
    }

    /** @param  array<string, mixed>  $with */
    private function act(string $action, array $with = []): TestResponse
    {
        return $this->actingAs($this->user)->post(route('inbox.bulk'), $with + [
            'all' => 1,
            'action' => $action,
            'account' => $this->account->id,
            'folder' => 'Bulk',
            'up_to' => (int) Email::max('id'),
        ]);
    }

    public function test_every_conversation_is_deleted_and_not_only_the_first_page(): void
    {
        foreach (range(1, 60) as $i) {
            $this->mail("t{$i}");
        }
        $elsewhere = $this->mail('elsewhere', ['folder' => 'INBOX']);
        $stranger = $this->mail('t1', ['mail_account_id' => MailAccount::factory()->create()->id]);

        $this->act('delete')->assertRedirect()->assertSessionHas('status', '60 conversations updated.');

        $this->assertSame(0, Email::where('mail_account_id', $this->account->id)->where('folder', 'Bulk')->where('is_deleted', false)->count());
        $this->assertFalse($elsewhere->fresh()->is_deleted);
        $this->assertFalse($stranger->fresh()->is_deleted);
        $this->assertSame(60, PendingMirrorAction::where('action', 'delete')->where('remote_folder_path', 'remote-bulk')->count());
        Queue::assertPushed(DrainMirrorActionsJob::class, 1);
    }

    public function test_unticked_conversations_are_left_alone(): void
    {
        $gone = $this->mail('gone');
        $kept = [$this->mail('kept'), $this->mail('kept')];

        $this->act('delete', ['except' => (string) $kept[1]->id])->assertSessionHas('status', '1 conversation updated.');

        $this->assertTrue($gone->fresh()->is_deleted);
        $this->assertFalse($kept[0]->fresh()->is_deleted);
        $this->assertFalse($kept[1]->fresh()->is_deleted);
    }

    public function test_mail_that_arrived_after_the_page_loaded_is_left_alone(): void
    {
        $old = $this->mail('old');
        $answered = $this->mail('answered');
        $upTo = (int) Email::max('id');
        $reply = $this->mail('answered');
        $new = $this->mail('new');

        $this->act('delete', ['up_to' => $upTo]);

        $this->assertTrue($old->fresh()->is_deleted);
        foreach ([$answered, $reply, $new] as $email) {
            $this->assertFalse($email->fresh()->is_deleted);
        }
    }

    public function test_it_follows_the_list_the_page_shows(): void
    {
        $match = $this->mail('a', ['folder' => 'INBOX', 'subject' => 'Invoice March']);
        $other = $this->mail('b', ['folder' => 'INBOX', 'subject' => 'Lunch']);

        $this->act('archive', ['folder' => null, 'q' => 'invoice']);

        $this->assertTrue($match->fresh()->is_archived);
        $this->assertFalse($other->fresh()->is_archived);

        $this->act('unarchive', ['folder' => null, 'archived' => 1]);
        $this->assertFalse($match->fresh()->is_archived);
    }

    public function test_marking_the_unread_list_read_reaches_all_of_it_and_skips_read_mail(): void
    {
        foreach (range(1, 520) as $i) {
            $this->mail("t{$i}");
        }
        $this->mail('read', ['is_read' => true]);

        $this->act('read', ['folder' => null, 'unread' => 1]);

        $this->assertSame(0, Email::where('is_read', false)->count());
        $this->assertSame(520, PendingMirrorAction::where('action', 'mark_read')->count());
    }

    public function test_it_needs_to_know_what_the_page_had_seen(): void
    {
        $email = $this->mail('a');

        $this->act('delete', ['up_to' => null])->assertSessionHasErrors('up_to');
        $this->act('nuke')->assertSessionHasErrors('action');
        $this->act('delete', ['except' => '1,x'])->assertSessionHasErrors('except');
        $this->assertFalse($email->fresh()->is_deleted);
    }

    public function test_the_page_names_its_list_and_its_size(): void
    {
        foreach (range(1, 30) as $i) {
            $this->mail("t{$i}", ['folder' => 'SENT']);
        }

        $this->actingAs($this->user)->get(route('inbox.index', ['folder' => 'SENT']))
            ->assertOk()
            ->assertSee('data-total="30"', false)
            ->assertSee('<input type="hidden" name="folder" value="SENT">', false)
            ->assertSee('<input type="hidden" name="up_to" value="'.Email::max('id').'">', false);
    }
}
