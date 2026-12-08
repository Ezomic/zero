<?php

namespace Tests\Feature\Inbox;

use App\Models\Email;
use App\Models\MailAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class UnreadViewTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private MailAccount $account;

    private int $uid = 1;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();

        $this->user = User::factory()->create();
        $this->account = MailAccount::factory()->create(['user_id' => $this->user->id]);
    }

    private function message(array $attributes = []): Email
    {
        $uid = (string) $this->uid++;

        return Email::factory()->create([
            'mail_account_id' => $this->account->id,
            'folder' => 'INBOX',
            'remote_folder_path' => 'INBOX',
            'uid' => $uid,
            'thread_id' => "standalone:{$this->account->id}:INBOX:{$uid}",
            'is_read' => false,
            'is_archived' => false,
            'is_deleted' => false,
            ...$attributes,
        ]);
    }

    public function test_the_unread_view_shows_unread_mail_from_the_inbox_and_filed_folders(): void
    {
        $this->message(['subject' => 'Unread in the inbox']);
        $this->message(['subject' => 'Unread in a folder', 'folder' => 'Receipts']);
        $this->message(['subject' => 'Already read', 'is_read' => true]);
        $this->message(['subject' => 'Unread but archived', 'is_archived' => true]);
        $this->message(['subject' => 'Unread but deleted', 'is_deleted' => true]);

        $this->actingAs($this->user)
            ->get(route('inbox.index', ['unread' => 1]))
            ->assertOk()
            ->assertSee('Unread in the inbox')
            ->assertSee('Unread in a folder')
            ->assertDontSee('Already read')
            ->assertDontSee('Unread but archived')
            ->assertDontSee('Unread but deleted');
    }

    public function test_the_unread_view_leaves_out_sent_drafts_and_trash(): void
    {
        $this->message(['subject' => 'Unread in sent', 'folder' => 'SENT']);
        $this->message(['subject' => 'Unread in drafts', 'folder' => 'DRAFTS']);
        $this->message(['subject' => 'Unread in trash', 'folder' => 'TRASH']);

        $this->actingAs($this->user)
            ->get(route('inbox.index', ['unread' => 1]))
            ->assertOk()
            ->assertDontSee('Unread in sent')
            ->assertDontSee('Unread in drafts')
            ->assertDontSee('Unread in trash');
    }

    public function test_the_unread_view_and_its_count_leave_out_spam(): void
    {
        $this->message(['subject' => 'Real unread mail']);
        $this->message(['subject' => 'Unread in spam', 'folder' => 'Spam']);
        $this->message(['subject' => 'Unread in junk', 'folder' => 'Junk E-mail']);
        $this->message(['subject' => 'Unread in nested junk', 'folder' => 'INBOX/Junk']);

        $this->actingAs($this->user)
            ->get(route('inbox.index', ['unread' => 1]))
            ->assertOk()
            ->assertSee('Real unread mail')
            ->assertDontSee('Unread in spam')
            ->assertDontSee('Unread in junk')
            ->assertDontSee('Unread in nested junk')
            ->assertSeeInOrder(['Unread', '<span class="count">1</span>'], false);
    }

    public function test_a_folder_that_only_mentions_spam_still_counts(): void
    {
        $this->message(['subject' => 'Unread in a spam report folder', 'folder' => 'Spam reports']);

        $this->actingAs($this->user)
            ->get(route('inbox.index', ['unread' => 1]))
            ->assertOk()
            ->assertSee('Unread in a spam report folder');
    }

    public function test_the_rail_count_adds_up_every_account(): void
    {
        $second = MailAccount::factory()->create(['user_id' => $this->user->id]);
        $this->message();
        $this->message();
        $this->message(['mail_account_id' => $second->id]);

        $this->actingAs($this->user)
            ->get(route('inbox.index', ['unread' => 1]))
            ->assertOk()
            ->assertSeeInOrder(['Unread', '<span class="count">3</span>'], false);
    }

    public function test_the_unread_view_shows_nobody_elses_mail(): void
    {
        $stranger = MailAccount::factory()->create();
        $this->message(['subject' => 'Someone elses unread', 'mail_account_id' => $stranger->id]);

        $this->actingAs($this->user)
            ->get(route('inbox.index', ['unread' => 1]))
            ->assertOk()
            ->assertDontSee('Someone elses unread');
    }

    public function test_the_rail_links_the_unread_view_with_its_count(): void
    {
        $this->message();
        $this->message(['folder' => 'Receipts']);
        $this->message(['folder' => 'SENT']);
        $this->message(['is_read' => true]);

        $this->actingAs($this->user)
            ->get(route('inbox.index', ['unread' => 1]))
            ->assertOk()
            ->assertSee(route('inbox.index', ['unread' => 1]), false)
            ->assertSeeInOrder(['Unread', '<span class="count">2</span>'], false)
            ->assertSee('<h2>Unread</h2>', false);
    }
}
