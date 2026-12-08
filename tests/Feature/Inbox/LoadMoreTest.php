<?php

namespace Tests\Feature\Inbox;

use App\Models\Email;
use App\Models\MailAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class LoadMoreTest extends TestCase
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

    private function threads(int $count, array $attributes = []): void
    {
        Email::factory()->count($count)->create(['mail_account_id' => $this->account->id, ...$attributes]);
    }

    public function test_a_full_page_ends_in_a_load_more_link_instead_of_pagination(): void
    {
        $this->threads(26);

        $this->actingAs($this->user)
            ->get(route('inbox.index', ['unread' => 1]))
            ->assertOk()
            ->assertSee('id="load-more"', false)
            ->assertSee('href="'.e(route('inbox.index', ['unread' => 1, 'page' => 2])).'"', false)
            ->assertDontSee('Showing');
    }

    public function test_the_last_page_has_no_load_more_link(): void
    {
        $this->threads(25);

        $this->actingAs($this->user)
            ->get(route('inbox.index'))
            ->assertOk()
            ->assertDontSee('id="load-more"', false);
    }

    public function test_the_next_page_never_reopens_a_thread(): void
    {
        $this->threads(26);
        $opened = Email::query()->first();

        $this->actingAs($this->user)
            ->get(route('inbox.index', ['open' => $opened->id]))
            ->assertOk()
            ->assertSee('href="'.e(route('inbox.index', ['page' => 2])).'"', false);
    }

    public function test_an_opened_mail_loads_more_of_its_own_list_from_the_inbox_route(): void
    {
        $this->threads(26);
        $opened = Email::query()->first();

        $this->actingAs($this->user)
            ->get(route('inbox.show', $opened))
            ->assertOk()
            ->assertSee('href="'.e(route('inbox.index', ['account' => $this->account->id, 'page' => 2])).'"', false);
    }
}
