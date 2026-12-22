<?php

namespace Tests\Feature\Labels;

use App\Jobs\LabelEmail;
use App\Models\Email;
use App\Models\MailAccount;
use App\Models\MutedThread;
use App\Services\Labels\LabelModel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

class LabelExistingMailTest extends TestCase
{
    use RefreshDatabase;

    private MailAccount $account;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->configured(true);
        $this->account = MailAccount::factory()->create(['smart_labels' => true, 'email_address' => 'me@example.com']);
    }

    private function configured(bool $configured): void
    {
        $model = Mockery::mock(LabelModel::class);
        $model->shouldReceive('configured')->andReturn($configured);
        $this->app->instance(LabelModel::class, $model);
    }

    /** @param array<string, mixed> $attributes */
    private function email(array $attributes = []): Email
    {
        return Email::factory()->create(['mail_account_id' => $this->account->id, 'from_address' => 'shop@example.com', ...$attributes]);
    }

    /** @return list<int> */
    private function queued(): array
    {
        return Queue::pushed(LabelEmail::class)->map(fn (LabelEmail $job): int => $job->email->id)->all();
    }

    public function test_it_queues_the_newest_unlabelled_mail_behind_new_mail_and_without_rules(): void
    {
        $this->email();
        $second = $this->email();
        $third = $this->email(['folder' => 'Work']);

        $this->artisan('mail:label', ['--limit' => 2])
            ->expectsConfirmation('Send 2 message(s) to Claude for a label, for about $0.01?', 'yes')
            ->assertSuccessful();

        $this->assertSame([$third->id, $second->id], $this->queued());
        Queue::assertPushedOn('labels-backlog', LabelEmail::class, fn (LabelEmail $job): bool => ! $job->applyRules);
    }

    public function test_it_sends_nothing_without_a_yes(): void
    {
        $this->email();

        $this->artisan('mail:label')
            ->expectsConfirmation('Send 1 message(s) to Claude for a label, for about $0.01?', 'no')
            ->assertSuccessful();

        Queue::assertNotPushed(LabelEmail::class);
    }

    public function test_it_leaves_out_mail_that_is_never_labelled(): void
    {
        $this->email(['labelled_at' => now()]);
        $this->email(['folder' => 'SENT']);
        $this->email(['folder' => 'TRASH']);
        $this->email(['is_deleted' => true]);
        $this->email(['from_address' => 'ME@example.com']);
        MutedThread::create(['mail_account_id' => $this->account->id, 'thread_id' => $this->email()->thread_id]);
        Email::factory()->create(['mail_account_id' => MailAccount::factory()->create(['smart_labels' => false])->id]);

        $this->artisan('mail:label', ['--force' => true])->expectsOutputToContain('Nothing to label')->assertSuccessful();

        Queue::assertNotPushed(LabelEmail::class);
    }

    public function test_it_can_be_held_to_one_account_and_needs_a_key(): void
    {
        $this->email();
        $other = Email::factory()->create(['mail_account_id' => MailAccount::factory()->create(['smart_labels' => true])->id, 'from_address' => 'a@example.com']);

        $this->artisan('mail:label', ['--account' => $other->mail_account_id, '--force' => true])->assertSuccessful();
        $this->assertSame([$other->id], $this->queued());

        $this->configured(false);
        $this->artisan('mail:label', ['--force' => true])->assertFailed();
    }

    public function test_the_report_counts_corrections_once_per_message(): void
    {
        $by = fn (?string $ai, ?string $label, string $source, array $more = []): Email => $this->email(['ai_label' => $ai, 'label' => $label, 'label_source' => $source, 'labelled_at' => now(), ...$more]);

        $by('fyi', 'fyi', 'ai');
        $by('receipt', 'receipt', 'user');
        $by(null, null, 'ai');
        $missed = $by('fyi', 'needs_reply', 'user');
        $by('fyi', 'needs_reply', 'user', ['ulid' => $missed->ulid, 'folder' => 'Work']);
        $this->email();

        $this->assertSame(0, Artisan::call('mail:label-report'));
        $output = Artisan::output();

        $this->assertStringContainsString('3 of 4 right (75.0%)', $output);
        $this->assertMatchesRegularExpression('/Needs reply\s+\|\s+0\s+\|\s+0\s+\|\s+1/', $output);
        $this->assertMatchesRegularExpression('/FYI\s+\|\s+2\s+\|\s+1\s+\|\s+0/', $output);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        Mockery::close();
    }
}
