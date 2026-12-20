<?php

namespace Tests\Feature\Inbox;

use App\Models\Email;
use App\Models\MailAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AccountPillsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private MailAccount $work;

    private MailAccount $home;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->work = MailAccount::factory()->create(['user_id' => $this->user->id, 'email_address' => 'work@example.test', 'display_name' => null]);
        $this->home = MailAccount::factory()->create(['user_id' => $this->user->id, 'email_address' => 'home@example.test', 'display_name' => 'Home']);
    }

    private function mail(MailAccount $account, array $attributes = []): Email
    {
        return Email::factory()->create(['mail_account_id' => $account->id, 'folder' => 'INBOX', 'is_read' => false, ...$attributes]);
    }

    public function test_every_account_gets_a_pill_and_there_is_no_all_accounts_choice(): void
    {
        $this->actingAs($this->user)->get(route('inbox.index'))
            ->assertOk()
            ->assertSee('work@example.test')
            ->assertSee('Home')
            ->assertDontSee('All accounts')
            ->assertSee('href="'.route('inbox.index', ['account' => $this->work->id]).'"', false);
    }

    public function test_a_pill_counts_the_accounts_unread_inbox_mail(): void
    {
        $this->mail($this->work);
        $this->mail($this->work);
        $this->mail($this->work, ['is_read' => true]);
        $this->mail($this->work, ['folder' => 'Flare']);
        $this->mail($this->work, ['is_archived' => true]);
        $this->mail($this->work, ['snoozed_until' => now()->addDay()]);
        $this->mail($this->home, ['is_read' => true]);

        $html = $this->actingAs($this->user)->get(route('inbox.index'))->getContent();

        $this->assertStringContainsString('aria-label="2 unread"', $html);
        $this->assertSame(1, substr_count($html, 'class="account-pill-badge"'));
    }

    public function test_the_selected_pill_is_marked_and_clicking_it_again_shows_every_account(): void
    {
        $response = $this->actingAs($this->user)->get(route('inbox.index', ['account' => $this->work->id]));

        $this->assertMatchesRegularExpression(
            '#<a href="'.preg_quote(route('inbox.index'), '#').'"\s+class="account-pill active"\s+aria-current="page"#',
            (string) $response->getContent(),
        );
    }

    public function test_other_peoples_accounts_get_no_pill(): void
    {
        MailAccount::factory()->create(['user_id' => User::factory()->create()->id, 'email_address' => 'stranger@example.test']);

        $this->actingAs($this->user)->get(route('inbox.index'))->assertDontSee('stranger@example.test');
    }
}
