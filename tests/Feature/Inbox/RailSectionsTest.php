<?php

namespace Tests\Feature\Inbox;

use App\Models\Email;
use App\Models\MailAccount;
use App\Models\MailFolder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RailSectionsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private MailAccount $work;

    private MailAccount $home;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->work = MailAccount::factory()->create(['user_id' => $this->user->id, 'display_name' => 'Work']);
        $this->home = MailAccount::factory()->create(['user_id' => $this->user->id, 'display_name' => 'Home']);

        foreach (['INBOX', 'SENT', 'DRAFTS', 'TRASH', 'Flare', 'Spam'] as $name) {
            MailFolder::create(['mail_account_id' => $this->work->id, 'local_name' => $name, 'remote_path' => $name]);
        }
        MailFolder::create(['mail_account_id' => $this->home->id, 'local_name' => 'Bills', 'remote_path' => 'Bills']);
    }

    private function unread(MailAccount $account, string $folder, int $times = 1): void
    {
        Email::factory()->count($times)->create(['mail_account_id' => $account->id, 'folder' => $folder, 'is_read' => false]);
    }

    /** The rail's HTML, without the account pills and the message list around it. */
    private function rail(array $query = []): string
    {
        $html = $this->actingAs($this->user)->get(route('inbox.index', $query))->assertOk()->getContent();
        $start = strpos($html, '<div class="rail-scroll">');
        $this->assertNotFalse($start);

        return substr($html, $start, strpos($html, '<div class="rail-tools">', $start) - $start);
    }

    public function test_the_rail_groups_mail_folders_and_more(): void
    {
        $rail = $this->rail();

        $this->assertMatchesRegularExpression('/>Mail<.*>Folders<.*>\s*More\s*</s', $rail);
        $this->assertStringNotContainsString('Unified inbox', $rail);
    }

    public function test_folders_show_without_picking_an_account_grouped_by_account(): void
    {
        $rail = $this->rail();

        $this->assertMatchesRegularExpression('/Work.*Flare.*Home.*Bills/s', $rail);
    }

    public function test_system_folders_appear_once_and_not_in_the_folder_list(): void
    {
        $rail = $this->rail(['account' => $this->work->id]);
        $folders = substr($rail, strpos($rail, '>Folders<'), strpos($rail, 'rail-more') - strpos($rail, '>Folders<'));

        $this->assertStringNotContainsString('folder=TRASH', $folders);
        $this->assertStringNotContainsString('folder=SENT', $folders);
        $this->assertSame(1, substr_count($rail, 'folder=TRASH'));
        $this->assertStringContainsString('folder=Flare', $folders);
    }

    public function test_trash_and_spam_get_no_unread_badge_but_a_real_folder_does(): void
    {
        $this->unread($this->work, 'TRASH', 120);
        $this->unread($this->work, 'Spam', 4);
        $this->unread($this->work, 'Flare', 22);

        $rail = $this->rail(['account' => $this->work->id]);

        $this->assertStringNotContainsString('99+', $rail);
        $this->assertMatchesRegularExpression('/Flare<\/span>\s*<span class="unreadct">22</', $rail);
        $this->assertDoesNotMatchRegularExpression('/Spam<\/span>\s*<span class="unreadct">/', $rail);
    }

    public function test_the_mail_counts_follow_the_picked_account(): void
    {
        $this->unread($this->work, 'INBOX', 3);
        $this->unread($this->home, 'INBOX', 5);

        $this->assertMatchesRegularExpression('/Inbox\s*<span class="count">8</', $this->rail());
        $this->assertMatchesRegularExpression('/Inbox\s*<span class="count">3</', $this->rail(['account' => $this->work->id]));
        $this->assertStringContainsString(
            'href="'.e(route('inbox.index', ['unread' => 1, 'account' => $this->work->id])).'"',
            $this->rail(['account' => $this->work->id]),
        );
    }

    public function test_a_picked_folder_is_highlighted_and_more_opens_for_trash(): void
    {
        $flare = $this->rail(['account' => $this->work->id, 'folder' => 'Flare']);
        $this->assertMatchesRegularExpression('/class="folder-item depth-0 active"[^>]*>\s*<svg[^>]*><path[^>]*\/><\/svg>\s*<span class="n">Flare/', $flare);

        $trash = $this->rail(['account' => $this->work->id, 'folder' => 'TRASH']);
        $this->assertStringContainsString('open: true ||', $trash);
        $this->assertMatchesRegularExpression('/class="nav-item active">\s*<svg class="ic"><use href="#i-trash"/', $trash);
    }

    public function test_a_phone_gets_a_button_that_opens_the_rail(): void
    {
        $html = $this->actingAs($this->user)->get(route('inbox.index'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<button[^>]*rail-toggle[^>]*aria-controls="folder-rail"/s', $html);
        $this->assertStringContainsString('id="folder-rail"', $html);
        $this->assertStringContainsString('railOpen: false', $html);
    }

    public function test_the_rail_starts_open_when_a_new_folder_was_refused(): void
    {
        $this->actingAs($this->user)
            ->from(route('inbox.index', ['account' => $this->work->id]))
            ->followingRedirects()
            ->post(route('folders.store', $this->work), ['name' => ''])
            ->assertOk()
            ->assertSee('railOpen: true', false);
    }
}
