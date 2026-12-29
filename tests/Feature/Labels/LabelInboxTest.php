<?php

namespace Tests\Feature\Labels;

use App\Models\Email;
use App\Models\MailAccount;
use App\Models\SavedSearch;
use App\Models\User;
use App\Support\MailLabel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class LabelInboxTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private MailAccount $account;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();

        $this->user = User::factory()->create();
        $this->account = MailAccount::factory()->create(['user_id' => $this->user->id, 'email_address' => 'Me@example.com', 'smart_labels' => true]);
        $this->actingAs($this->user);
    }

    /** @param array<string, mixed> $attributes */
    private function labelled(?string $label, array $attributes = []): Email
    {
        return Email::factory()->create([
            'mail_account_id' => $this->account->id,
            'label' => $label,
            'ai_label' => $label,
            'label_source' => 'ai',
            'labelled_at' => now()->subHour(),
            'sent_at' => now()->subHours(2),
            ...$attributes,
        ]);
    }

    /** @param array<string, mixed> $attributes */
    private function reply(Email $to, array $attributes = []): Email
    {
        return Email::factory()->create([
            'mail_account_id' => $to->mail_account_id,
            'thread_id' => $to->thread_id,
            'folder' => 'SENT',
            'from_address' => 'me@example.com',
            'sent_at' => now()->subMinutes(30),
            ...$attributes,
        ]);
    }

    /** @return list<int> */
    private function listed(string $label): array
    {
        return $this->get(route('inbox.index', ['label' => $label]))->assertOk()->viewData('emails')->pluck('id')->sort()->values()->all();
    }

    public function test_a_row_shows_its_label(): void
    {
        $this->labelled('receipt');

        $this->get(route('inbox.index'))->assertOk()->assertSee('<span class="trow-label label-receipt">Receipt</span>', false);
    }

    public function test_a_label_view_spans_folders_but_not_archived_or_deleted_mail(): void
    {
        $inbox = $this->labelled('needs_reply');
        $filed = $this->labelled('needs_reply', ['folder' => 'Work']);
        $this->labelled('needs_reply', ['is_archived' => true]);
        $this->labelled('needs_reply', ['is_deleted' => true]);
        $this->labelled('needs_reply', ['folder' => 'TRASH']);
        $this->labelled('fyi');
        $this->labelled(null);
        Email::factory()->create(['label' => 'needs_reply', 'label_source' => 'ai', 'labelled_at' => now()]);

        $this->assertSame([$inbox->id, $filed->id], $this->listed('needs_reply'));
    }

    public function test_an_unknown_label_shows_the_inbox(): void
    {
        $email = $this->labelled(null);

        $this->assertSame([$email->id], $this->listed('nonsense'));
    }

    public function test_needs_reply_ends_with_the_reply(): void
    {
        $email = $this->labelled('needs_reply');
        $this->assertSame(MailLabel::NeedsReply, $email->visibleLabel());

        $this->reply($email);

        $this->assertNull($email->fresh()->visibleLabel());
        $this->assertSame([], $this->listed('needs_reply'));
        $this->get(route('inbox.index'))->assertDontSee('trow-label label-needs_reply', false);
    }

    public function test_a_reply_filed_under_a_label_counts_and_a_draft_or_older_mail_does_not(): void
    {
        $filed = $this->labelled('needs_reply');
        $this->reply($filed, ['folder' => 'Work', 'from_address' => 'ME@example.com']);
        $this->assertNull($filed->fresh()->visibleLabel());

        $drafted = $this->labelled('needs_reply');
        $this->reply($drafted, ['folder' => 'DRAFTS']);
        $this->assertSame(MailLabel::NeedsReply, $drafted->fresh()->visibleLabel());

        $asked = $this->labelled('needs_reply');
        $this->reply($asked, ['sent_at' => now()->subDay()]);
        $this->assertSame(MailLabel::NeedsReply, $asked->fresh()->visibleLabel());
    }

    public function test_marking_an_answered_message_needs_reply_sticks_until_the_next_reply(): void
    {
        $email = $this->labelled('fyi');
        $this->reply($email);

        $this->post(route('inbox.label', $email), ['label' => 'needs_reply'])->assertRedirect();
        $this->assertSame([$email->id], $this->listed('needs_reply'));

        $this->reply($email, ['sent_at' => now()->addMinute()]);
        $this->assertSame([], $this->listed('needs_reply'));
    }

    public function test_a_correction_covers_every_copy_and_keeps_what_claude_said(): void
    {
        $email = $this->labelled('fyi');
        $copy = $this->labelled('fyi', ['ulid' => $email->ulid, 'folder' => 'Work']);

        $this->post(route('inbox.label', $email), ['label' => 'receipt'])->assertRedirect();

        foreach ([$email, $copy] as $row) {
            $row->refresh();
            $this->assertSame(MailLabel::Receipt, $row->label);
            $this->assertSame(MailLabel::Fyi, $row->ai_label);
            $this->assertSame('user', $row->label_source);
        }

        $this->post(route('inbox.label', $email), ['label' => ''])->assertRedirect();
        $this->assertNull($email->fresh()->label);
        $this->assertSame('user', $email->fresh()->label_source);
    }

    public function test_a_label_must_exist_and_the_mail_must_be_yours(): void
    {
        $email = $this->labelled('fyi');
        $this->post(route('inbox.label', $email), ['label' => 'urgent'])->assertSessionHasErrors('label');

        $this->actingAs(User::factory()->create())->post(route('inbox.label', $email), ['label' => 'receipt'])->assertForbidden();
        $this->assertSame(MailLabel::Fyi, $email->fresh()->label);
    }

    public function test_the_rail_counts_conversations_waiting_for_a_reply(): void
    {
        $email = $this->labelled('needs_reply');
        $this->labelled('needs_reply', ['thread_id' => $email->thread_id]);
        $this->reply($this->labelled('needs_reply'));

        $this->get(route('inbox.index'))->assertOk()
            ->assertSeeInOrder(['Labels', 'Needs reply', '<span class="count">1</span>', 'FYI', 'Receipt', 'Newsletter'], false);
    }

    public function test_the_rail_has_no_labels_while_the_switch_is_off(): void
    {
        $this->account->update(['smart_labels' => false]);

        $this->get(route('inbox.index'))->assertOk()->assertDontSee('label-dot', false);
    }

    public function test_the_reading_pane_offers_a_correction(): void
    {
        $page = $this->get(route('inbox.show', $this->labelled('fyi')))->assertOk()->assertSee('Label set by Claude', false)->getContent();

        $this->assertMatchesRegularExpression('/<option value="fyi"\s+selected\s*>/', (string) $page);
    }

    public function test_a_search_within_a_label_can_be_saved(): void
    {
        $match = $this->labelled('receipt', ['subject' => 'Boiler invoice']);
        $this->labelled('fyi', ['subject' => 'Boiler manual']);

        $this->post(route('savedSearches.store'), ['name' => 'Boiler', 'query' => 'boiler', 'label' => 'receipt'])
            ->assertRedirect(route('inbox.index', ['q' => 'boiler', 'label' => 'receipt', 'in' => 'here']));

        $this->assertSame(MailLabel::Receipt, SavedSearch::sole()->label);
        $this->assertSame([$match->id], $this->get(route('inbox.index', ['q' => 'boiler', 'label' => 'receipt', 'in' => 'here']))->viewData('emails')->pluck('id')->all());
        $this->get(route('savedSearches.index'))->assertOk()->assertSee('Receipt');
    }

    public function test_the_live_inbox_picks_up_labels_that_arrive_after_the_mail(): void
    {
        $email = $this->labelled('receipt');
        $foreign = Email::factory()->create(['label' => 'fyi', 'label_source' => 'ai', 'labelled_at' => now()]);

        $labels = $this->getJson(route('inbox.newEmails', ['since' => $foreign->id, 'unlabelled' => "{$email->id},{$foreign->id},x"]))->assertOk()->json('labels');

        $this->assertSame([$email->id], array_keys($labels));
        $this->assertStringContainsString('Receipt', $labels[$email->id]);
    }

    public function test_the_list_does_not_query_per_row(): void
    {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get(route('inbox.index'))->assertOk();

            return count(DB::getQueryLog());
        };

        $this->labelled('needs_reply');
        $count();
        $one = $count();
        foreach (range(1, 8) as $ignored) {
            $this->labelled('needs_reply');
        }

        $this->assertSame($one, $count());
    }
}
