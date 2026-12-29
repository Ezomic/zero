<?php

namespace Tests\Feature\Inbox;

use App\Models\Email;
use App\Models\MailAccount;
use App\Models\MailFolder;
use App\Models\SavedSearch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The search box covers every folder and archived mail of the selected
 * account, or of all accounts, unless it is told to stay in the current list.
 */
class SearchEverywhereTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private MailAccount $account;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->account = MailAccount::factory()->create(['user_id' => $this->user->id]);
        MailFolder::create(['mail_account_id' => $this->account->id, 'local_name' => 'Hosting', 'remote_path' => 'Hosting']);
    }

    /** @param array<string, mixed> $attributes */
    private function email(string $folder, array $attributes = []): Email
    {
        return Email::factory()->create([
            'mail_account_id' => $this->account->id,
            'folder' => $folder,
            'subject' => 'netcup in '.$folder,
            'is_read' => true,
            'is_archived' => false,
            'is_deleted' => false,
            ...$attributes,
        ]);
    }

    /** @param array<string, mixed> $params */
    private function search(array $params): TestResponse
    {
        return $this->actingAs($this->user)->get(route('inbox.index', ['q' => 'netcup', ...$params]))->assertOk();
    }

    /** @return list<int> */
    private function found(TestResponse $response): array
    {
        return $response->viewData('emails')->pluck('id')->sort()->values()->all();
    }

    public function test_it_finds_mail_in_every_folder_and_archived_and_snoozed_mail(): void
    {
        $expected = [
            $this->email('INBOX')->id,
            $this->email('Hosting')->id,
            $this->email('SENT')->id,
            $this->email('INBOX', ['is_archived' => true])->id,
            $this->email('INBOX', ['snoozed_until' => now()->addDay()])->id,
        ];

        $this->assertSame($expected, $this->found($this->search([])));
    }

    public function test_it_leaves_out_trash_spam_and_deleted_mail(): void
    {
        $this->email('TRASH');
        $this->email('Spam');
        $this->email('[Gmail]/Spam');
        $this->email('Hosting', ['is_deleted' => true]);

        $this->assertSame([], $this->found($this->search([])));
    }

    public function test_trash_can_still_be_searched_from_trash_itself(): void
    {
        $trashed = $this->email('TRASH');
        $this->email('Hosting');

        $this->assertSame([$trashed->id], $this->found($this->search(['folder' => 'TRASH', 'in' => 'here'])));
    }

    public function test_with_an_account_selected_it_searches_only_that_account(): void
    {
        $other = MailAccount::factory()->create(['user_id' => $this->user->id]);
        $here = $this->email('Hosting');
        $there = $this->email('INBOX', ['mail_account_id' => $other->id]);

        $this->assertSame([$here->id], $this->found($this->search(['account' => $this->account->id])));
        $this->assertSame([$here->id, $there->id], $this->found($this->search([])));
    }

    public function test_the_list_it_was_started_from_does_not_limit_it_unless_asked(): void
    {
        $hosting = $this->email('Hosting');
        $inbox = $this->email('INBOX');
        $from = ['account' => $this->account->id, 'folder' => 'Hosting'];

        $this->assertSame([$hosting->id, $inbox->id], $this->found($this->search($from)));
        $this->assertSame([$hosting->id], $this->found($this->search([...$from, 'in' => 'here'])));
    }

    public function test_results_show_their_folder_and_the_box_offers_the_folder_it_came_from(): void
    {
        $this->email('Hosting');

        $this->search(['account' => $this->account->id, 'folder' => 'Hosting'])
            ->assertSee('Search results')
            ->assertSee('Only Hosting')
            ->assertSee('class="trow-folder" title="Hosting"', false);

        $this->search(['account' => $this->account->id, 'folder' => 'Hosting', 'in' => 'here'])
            ->assertDontSee('class="trow-folder"', false);
    }

    public function test_the_next_page_searches_the_same_mail(): void
    {
        foreach (range(1, 27) as $i) {
            $this->email('Hosting', ['thread_id' => 'thread-'.$i]);
        }

        $next = $this->search([])->viewData('emails')->nextPageUrl();

        $this->assertCount(2, $this->found($this->actingAs($this->user)->get($next)));
    }

    public function test_select_all_reaches_every_folder_only_when_the_page_showed_every_folder(): void
    {
        $hosting = $this->email('Hosting');
        $inbox = $this->email('INBOX');
        $act = fn (array $params) => $this->actingAs($this->user)
            ->post(route('inbox.bulk'), ['action' => 'archive', 'all' => 1, 'up_to' => $inbox->id, 'q' => 'netcup', ...$params])
            ->assertSessionHasNoErrors();

        // A page opened before search covered all mail sends no `in`.
        $act([]);
        $this->assertTrue($inbox->refresh()->is_archived);
        $this->assertFalse($hosting->refresh()->is_archived);

        $act($this->search([])->viewData('scopeParams'));
        $this->assertTrue($hosting->refresh()->is_archived);
    }

    public function test_new_mail_in_another_folder_joins_the_open_results_with_its_folder(): void
    {
        $since = $this->email('INBOX')->id;
        $this->email('Hosting');

        $html = $this->actingAs($this->user)
            ->getJson(route('inbox.newEmails', ['q' => 'netcup', 'in' => 'all', 'since' => $since]))
            ->assertOk()
            ->json('html');

        $this->assertCount(1, $html);
        $this->assertStringContainsString('trow-folder', $html[0]);
    }

    public function test_a_search_of_all_mail_is_saved_and_recognised_as_one(): void
    {
        $this->email('Hosting');

        $this->actingAs($this->user)
            ->post(route('savedSearches.store'), ['name' => 'Netcup', 'query' => 'netcup'])
            ->assertRedirect(route('inbox.index', ['q' => 'netcup', 'in' => 'all']));

        $this->assertNull(SavedSearch::sole()->folder);
        $this->search(['in' => 'all'])->assertSee('class="nav-item active"', false);
        $this->assertCount(1, $this->found($this->search(['in' => 'all'])));
    }

    public function test_an_empty_narrow_search_offers_all_folders(): void
    {
        $this->email('Hosting');

        $this->search(['in' => 'here'])->assertSee('Search all folders');
    }
}
