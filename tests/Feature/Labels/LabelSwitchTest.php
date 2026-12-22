<?php

namespace Tests\Feature\Labels;

use App\Models\MailAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LabelSwitchTest extends TestCase
{
    use RefreshDatabase;

    public function test_smart_labels_are_off_until_switched_on_for_an_account(): void
    {
        $user = User::factory()->create();
        $account = MailAccount::factory()->gmail()->create(['user_id' => $user->id]);
        $other = MailAccount::factory()->gmail()->create(['user_id' => $user->id]);

        $this->assertFalse($account->fresh()->smart_labels);

        $this->actingAs($user)->get(route('accounts.edit', $account))->assertOk()->assertSee('Smart labels');
        $this->actingAs($user)->put(route('accounts.update', $account), ['is_active' => 1, 'smart_labels' => 1])->assertRedirect();

        $this->assertTrue($account->fresh()->smart_labels);
        $this->assertFalse($other->fresh()->smart_labels);

        $this->actingAs($user)->put(route('accounts.update', $account), ['is_active' => 1])->assertRedirect();
        $this->assertFalse($account->fresh()->smart_labels);
    }

    public function test_the_privacy_policy_says_mail_is_sent_without_asking_each_time(): void
    {
        $this->get('/privacy')->assertOk()->assertSee('Smart labels are off until you switch them on', false)->assertSee('without you asking each time');
    }
}
