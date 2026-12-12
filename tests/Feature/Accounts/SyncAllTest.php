<?php

namespace Tests\Feature\Accounts;

use App\Jobs\SyncMailAccountJob;
use App\Models\MailAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class SyncAllTest extends TestCase
{
    use RefreshDatabase;

    public function test_queues_a_sync_for_every_active_account_of_the_user(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $a = MailAccount::factory()->create(['user_id' => $user->id, 'is_active' => true]);
        $b = MailAccount::factory()->create(['user_id' => $user->id, 'is_active' => true]);
        $inactive = MailAccount::factory()->create(['user_id' => $user->id, 'is_active' => false]);
        $someoneElses = MailAccount::factory()->create(['is_active' => true]);

        $this->actingAs($user)
            ->from(route('inbox.index'))
            ->post(route('accounts.syncAll'))
            ->assertRedirect(route('inbox.index'))
            ->assertSessionHas('status', 'Sync queued for 2 accounts.');

        $synced = Queue::pushed(SyncMailAccountJob::class)->map(fn ($job) => (int) $job->uniqueId())->sort()->values()->all();
        $this->assertSame([$a->id, $b->id], $synced);
    }

    public function test_syncs_only_the_filtered_account(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $a = MailAccount::factory()->create(['user_id' => $user->id, 'is_active' => true]);
        MailAccount::factory()->create(['user_id' => $user->id, 'is_active' => true]);

        $this->actingAs($user)->post(route('accounts.syncAll'), ['account' => $a->id])->assertRedirect();

        Queue::assertPushed(SyncMailAccountJob::class, 1);
        Queue::assertPushed(SyncMailAccountJob::class, fn ($job) => $job->uniqueId() === (string) $a->id);
    }

    public function test_cannot_sync_another_users_account_by_id(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $other = MailAccount::factory()->create(['is_active' => true]);

        $this->actingAs($user)->post(route('accounts.syncAll'), ['account' => $other->id])
            ->assertSessionHas('status', 'No active accounts to sync.');

        Queue::assertNothingPushed();
    }

    public function test_inbox_shows_the_sync_button(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('inbox.index'))
            ->assertOk()
            ->assertSee(route('accounts.syncAll'), false);
    }
}
