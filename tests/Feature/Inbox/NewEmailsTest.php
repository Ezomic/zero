<?php

namespace Tests\Feature\Inbox;

use App\Models\Email;
use App\Models\MailAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NewEmailsTest extends TestCase
{
    use RefreshDatabase;

    public function test_returns_rows_newer_than_since_id(): void
    {
        $user = User::factory()->create();
        $account = MailAccount::factory()->create(['user_id' => $user->id]);

        $old = Email::factory()->create(['mail_account_id' => $account->id]);
        $new = Email::factory()->create(['mail_account_id' => $account->id]);

        $response = $this->actingAs($user)
            ->getJson(route('inbox.newEmails', ['since' => $old->id]));

        $response->assertOk()
            ->assertJson(['newest_id' => $new->id])
            ->assertJsonCount(1, 'html');
    }

    public function test_returns_empty_html_when_no_new_emails(): void
    {
        $user = User::factory()->create();
        $account = MailAccount::factory()->create(['user_id' => $user->id]);
        $email = Email::factory()->create(['mail_account_id' => $account->id]);

        $response = $this->actingAs($user)
            ->getJson(route('inbox.newEmails', ['since' => $email->id]));

        $response->assertOk()
            ->assertJson(['html' => [], 'newest_id' => $email->id]);
    }

    public function test_does_not_return_another_users_emails(): void
    {
        $user = User::factory()->create();
        $otherAccount = MailAccount::factory()->create();
        Email::factory()->create(['mail_account_id' => $otherAccount->id]);

        $response = $this->actingAs($user)
            ->getJson(route('inbox.newEmails', ['since' => 0]));

        $response->assertOk()->assertJson(['html' => []]);
    }

    public function test_no_watermark_returns_one_instead_of_every_thread(): void
    {
        $user = User::factory()->create();
        $account = MailAccount::factory()->create(['user_id' => $user->id]);
        Email::factory()->count(3)->create(['mail_account_id' => $account->id]);
        $newest = Email::factory()->create(['mail_account_id' => $account->id]);

        $this->actingAs($user)
            ->getJson(route('inbox.newEmails', ['since' => 0]))
            ->assertOk()
            ->assertJson(['html' => [], 'newest_id' => $newest->id]);
    }

    public function test_only_returns_new_mail_that_belongs_in_the_polled_view(): void
    {
        $user = User::factory()->create();
        $account = MailAccount::factory()->create(['user_id' => $user->id]);
        $watermark = Email::factory()->create(['mail_account_id' => $account->id]);
        Email::factory()->create(['mail_account_id' => $account->id, 'subject' => 'Already read', 'is_read' => true]);
        Email::factory()->create(['mail_account_id' => $account->id, 'subject' => 'Unread and new', 'is_read' => false]);

        $response = $this->actingAs($user)
            ->getJson(route('inbox.newEmails', ['since' => $watermark->id, 'unread' => 1]));

        $response->assertOk()->assertJsonCount(1, 'html');
        $this->assertStringContainsString('Unread and new', $response->json('html.0'));
    }

    public function test_the_list_starts_polling_from_the_newest_stored_mail_not_its_first_row(): void
    {
        $user = User::factory()->create();
        $account = MailAccount::factory()->create(['user_id' => $user->id]);
        $older = Email::factory()->create(['mail_account_id' => $account->id, 'sent_at' => now()->subDays(2)]);
        $newer = Email::factory()->create(['mail_account_id' => $account->id, 'sent_at' => now()]);
        $older->forceFill(['subject' => 'Searched for'])->save();

        $this->actingAs($user)
            ->get(route('inbox.index', ['q' => 'Searched']))
            ->assertOk()
            ->assertSee('data-newest-id="'.$newer->id.'"', false);
    }

    public function test_pages_after_the_first_do_not_poll(): void
    {
        $user = User::factory()->create();
        $account = MailAccount::factory()->create(['user_id' => $user->id]);
        Email::factory()->count(26)->create(['mail_account_id' => $account->id]);

        $this->actingAs($user)->get(route('inbox.index'))->assertSee('data-poll-params', false);
        $this->actingAs($user)->get(route('inbox.index', ['page' => 2]))->assertDontSee('data-poll-params', false);
    }
}
