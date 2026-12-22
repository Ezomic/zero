<?php

namespace Tests\Feature\Labels;

use App\Actions\Mail\ApplyLabelRules;
use App\Actions\Mail\ApplyRuleToExistingMail;
use App\Actions\Mail\CreateMailRule;
use App\Jobs\DrainMirrorActionsJob;
use App\Jobs\LabelEmail;
use App\Models\Email;
use App\Models\MailAccount;
use App\Models\MailFolder;
use App\Models\MailRule;
use App\Models\PendingMirrorAction;
use App\Models\User;
use App\Services\Labels\LabelModel;
use App\Support\MailLabel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Mockery;
use Tests\TestCase;

class LabelRulesTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private MailAccount $account;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        MailRule::forgetMemo();

        $this->user = User::factory()->create();
        $this->account = MailAccount::factory()->create(['user_id' => $this->user->id, 'smart_labels' => true]);
        MailFolder::create(['mail_account_id' => $this->account->id, 'local_name' => 'Money', 'remote_path' => 'Money']);
    }

    /** @param array<string, mixed> $attributes */
    private function rule(array $attributes = []): MailRule
    {
        return MailRule::create([
            'user_id' => $this->user->id,
            'position' => (int) MailRule::max('position') + 1,
            'field' => 'label',
            'operator' => 'is',
            'value' => 'newsletter',
            'action' => 'archive',
            ...$attributes,
        ]);
    }

    /** @param array<string, mixed> $attributes */
    private function email(array $attributes = []): Email
    {
        return Email::factory()->create(['mail_account_id' => $this->account->id, 'from_address' => 'shop@example.com', ...$attributes]);
    }

    private function labelJob(Email $email, MailLabel $label, bool $rules = true): Email
    {
        $model = Mockery::mock(LabelModel::class);
        $model->shouldReceive('configured')->andReturnTrue();
        $model->shouldReceive('label')->andReturn($label);
        $this->app->instance(LabelModel::class, $model);

        $job = new LabelEmail($email->fresh());
        $this->app->call([$rules ? $job : $job->forExistingMail(), 'handle']);

        return $email->fresh();
    }

    public function test_a_label_rule_acts_once_claude_has_answered(): void
    {
        $rule = $this->rule();

        $email = $this->labelJob($this->email(), MailLabel::Newsletter);
        $this->assertTrue($email->is_archived);
        $this->assertSame($rule->id, (int) $email->archived_by_rule_id);

        $this->assertFalse($this->labelJob($this->email(), MailLabel::Fyi)->is_archived);
    }

    public function test_filing_starring_and_reading_reach_the_server(): void
    {
        $this->rule(['value' => 'receipt', 'action' => 'star']);
        $this->rule(['value' => 'receipt', 'action' => 'mark_read']);
        $this->rule(['value' => 'receipt', 'action' => 'file', 'folder' => 'Money', 'mail_account_id' => $this->account->id]);

        $email = $this->labelJob($this->email(), MailLabel::Receipt);

        $this->assertSame('Money', $email->folder);
        $this->assertTrue($email->is_starred);
        $this->assertTrue($email->is_read);
        $this->assertSame(['star', 'mark_read', 'move:Money'], PendingMirrorAction::orderBy('id')->pluck('action')->all());
        Queue::assertPushed(DrainMirrorActionsJob::class, 1);
    }

    public function test_other_rules_are_not_run_a_second_time(): void
    {
        $this->rule(['field' => 'from', 'value' => 'shop@example.com', 'action' => 'star']);
        $this->rule();

        $email = $this->labelJob($this->email(), MailLabel::Newsletter);

        $this->assertTrue($email->is_archived);
        $this->assertFalse($email->is_starred);
    }

    public function test_a_stop_rule_above_holds_back_a_label_rule_and_one_below_does_not(): void
    {
        $label = $this->rule(['position' => 2]);
        $stop = $this->rule(['position' => 1, 'field' => 'from', 'value' => 'shop@example.com', 'action' => 'star', 'stop_on_match' => true]);
        $this->assertFalse($this->labelJob($this->email(), MailLabel::Newsletter)->is_archived);

        $stop->update(['position' => 3]);
        $this->assertTrue($this->labelJob($this->email(), MailLabel::Newsletter)->is_archived);
        $this->assertNotNull($label->fresh());
    }

    public function test_mail_dealt_with_in_the_meantime_is_left_alone(): void
    {
        $this->rule(['action' => 'star']);

        foreach ([['folder' => 'Money'], ['is_archived' => true], ['is_deleted' => true], ['uid' => null]] as $state) {
            $email = $this->email([...$state, 'label' => 'newsletter', 'label_source' => 'ai', 'labelled_at' => now()]);
            app(ApplyLabelRules::class)->handle($email);
            $this->assertFalse($email->fresh()->is_starred, (string) json_encode($state));
        }
    }

    public function test_labelling_existing_mail_runs_no_rules(): void
    {
        $this->rule();

        $email = $this->labelJob($this->email(), MailLabel::Newsletter, rules: false);

        $this->assertSame(MailLabel::Newsletter, $email->label);
        $this->assertFalse($email->is_archived);
    }

    public function test_someone_elses_rule_does_nothing(): void
    {
        $this->rule(['user_id' => User::factory()->create()->id]);

        $this->assertFalse($this->labelJob($this->email(), MailLabel::Newsletter)->is_archived);
    }

    public function test_a_label_rule_can_be_applied_to_existing_mail(): void
    {
        $rule = $this->rule(['value' => 'needs_reply', 'action' => 'star']);
        $labelled = ['label' => 'needs_reply', 'label_source' => 'ai', 'labelled_at' => now(), 'sent_at' => now()->subHour()];
        $waiting = $this->email($labelled);
        $answered = $this->email($labelled);
        $this->email(['folder' => 'SENT', 'thread_id' => $answered->thread_id]);
        $this->email(['label' => 'fyi']);

        $this->assertSame(1, app(ApplyRuleToExistingMail::class)->apply($rule, null)->matched);
        $this->assertTrue($waiting->fresh()->is_starred);
        $this->assertFalse($answered->fresh()->is_starred);
    }

    public function test_only_real_labels_matched_exactly_make_a_rule(): void
    {
        $create = app(CreateMailRule::class);
        $rule = $create->handle($this->user, ['field' => 'label', 'operator' => 'is', 'value' => 'needs_reply', 'action' => 'star']);
        $this->assertSame('Needs reply', $rule->valueTitle());

        foreach ([['operator' => 'is', 'value' => 'urgent'], ['operator' => 'contains', 'value' => 'receipt'], ['operator' => 'domain', 'value' => 'receipt']] as $bad) {
            try {
                $create->handle($this->user, ['field' => 'label', 'action' => 'star', ...$bad]);
                $this->fail((string) json_encode($bad));
            } catch (ValidationException) {
                $this->assertSame(1, MailRule::count());
            }
        }
    }

    public function test_the_rules_page_reads_well_and_says_when_a_rule_is_paused(): void
    {
        $this->rule(['value' => 'needs_reply', 'action' => 'star']);
        $this->actingAs($this->user);

        $this->get(route('mailRules.index'))->assertOk()->assertSee('<strong>Needs reply</strong>', false)->assertDontSee('smart labels are off');

        $this->account->update(['smart_labels' => false]);
        $this->actingAs($this->user->fresh())->get(route('mailRules.index'))->assertSee('smart labels are off, rule is paused');
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        Mockery::close();
    }
}
