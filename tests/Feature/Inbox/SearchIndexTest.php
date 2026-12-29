<?php

namespace Tests\Feature\Inbox;

use App\Models\Email;
use App\Models\MailAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The search index is maintained by SQLite triggers, which are invisible to
 * the rest of the app: nothing throws when they go missing, and a stale index
 * answers a MATCH happily with whatever it still holds. A recreation of the
 * emails table silently destroyed them once already (ZERO-98), so these
 * assert the index is live rather than merely present.
 *
 * On PostgreSQL the index is the generated emails.search_vector column
 * (ZERO-149), and the same questions are asked of it.
 */
class SearchIndexTest extends TestCase
{
    use RefreshDatabase;

    private function email(array $attributes = []): Email
    {
        $account = MailAccount::factory()->create(['user_id' => User::factory()]);

        return Email::factory()->create([
            'mail_account_id' => $account->id,
            'folder' => 'INBOX',
            ...$attributes,
        ]);
    }

    private function isPostgres(): bool
    {
        return DB::getDriverName() === 'pgsql';
    }

    /** @return list<string> */
    private function triggers(): array
    {
        return array_map(
            fn (object $row): string => (string) $row->name,
            DB::select("select name from sqlite_master where type = 'trigger' and name like 'emails_fts%'"),
        );
    }

    /** The FTS5 expression for a prefix, or its tsquery twin on PostgreSQL. */
    private function hitsFor(string $expression): int
    {
        if ($this->isPostgres()) {
            $word = trim($expression, '"*');

            return DB::table('emails')->whereRaw("search_vector @@ to_tsquery('zero_search', ?)", ["'{$word}':*"])->count();
        }

        return DB::table('emails_fts')->whereRaw('emails_fts MATCH ?', [$expression])->count();
    }

    public function test_all_three_index_triggers_survive_the_migrations(): void
    {
        if ($this->isPostgres()) {
            $this->markTestSkipped('SQLite only; see the generated column test for PostgreSQL.');
        }

        $this->assertEqualsCanonicalizing(
            ['emails_fts_ai', 'emails_fts_ad', 'emails_fts_au'],
            $this->triggers(),
        );
    }

    /**
     * Generated, not trigger-maintained: there is nothing to lose, and a row
     * bin/db-copy puts in is indexed as it lands.
     */
    public function test_on_postgres_the_index_is_a_generated_column_with_a_gin_index(): void
    {
        if (! $this->isPostgres()) {
            $this->markTestSkipped('PostgreSQL only.');
        }

        $column = DB::selectOne("select is_generated, data_type from information_schema.columns where table_name = 'emails' and column_name = 'search_vector'");
        $this->assertNotNull($column);
        $this->assertSame('ALWAYS', $column->is_generated);
        $this->assertSame('tsvector', $column->data_type);

        $index = DB::selectOne("select indexdef from pg_indexes where tablename = 'emails' and indexname = 'emails_search_vector_index'");
        $this->assertNotNull($index);
        $this->assertStringContainsString('USING gin (search_vector)', $index->indexdef);
    }

    public function test_a_new_email_is_immediately_findable(): void
    {
        $this->email(['subject' => 'Zeppelin maintenance schedule']);

        $this->assertSame(1, $this->hitsFor('"zeppelin"*'));
    }

    public function test_an_edited_subject_is_reindexed(): void
    {
        $email = $this->email(['subject' => 'Zeppelin maintenance schedule']);

        $email->update(['subject' => 'Dirigible maintenance schedule']);

        $this->assertSame(0, $this->hitsFor('"zeppelin"*'));
        $this->assertSame(1, $this->hitsFor('"dirigible"*'));
    }

    public function test_a_deleted_email_leaves_the_index(): void
    {
        $email = $this->email(['subject' => 'Zeppelin maintenance schedule']);

        $email->delete();

        $this->assertSame(0, $this->hitsFor('"zeppelin"*'));
    }

    public function test_the_body_and_sender_are_indexed_too(): void
    {
        $this->email([
            'subject' => 'Nothing useful here',
            'from_address' => 'captain@zeppelin.example',
            'body_text' => 'The mooring mast needs inspecting.',
        ]);

        $this->assertSame(1, $this->hitsFor('"zeppelin"*'));
        $this->assertSame(1, $this->hitsFor('"mooring"*'));
    }

    public function test_the_senders_name_is_indexed(): void
    {
        $this->email(['subject' => 'Hello', 'from_address' => 'ap@example.org', 'from_name' => 'Zeppelin Works']);

        $this->assertSame(1, $this->hitsFor('"zeppelin"*'));
    }

    /**
     * On received mail the recipient is the user, so indexing it would make
     * their own name or domain match everything.
     */
    public function test_recipients_are_indexed_on_sent_mail_only(): void
    {
        $to = ['to_addresses' => ['Renée Zeppelin <renee@example.org>'], 'cc_addresses' => ['mooring@example.org']];

        $this->email(['folder' => 'INBOX', ...$to]);
        $this->assertSame(0, $this->hitsFor('"zeppelin"*'));

        $sent = $this->email(['folder' => 'SENT', ...$to]);
        $this->assertSame(1, $this->hitsFor('"zeppelin"*'));
        $this->assertSame(1, $this->hitsFor('"mooring"*'));
        $this->assertSame(1, $this->hitsFor('"renée"*'));

        $sent->update(['folder' => 'TRASH']);
        $this->assertSame(0, $this->hitsFor('"zeppelin"*'));
    }
}
