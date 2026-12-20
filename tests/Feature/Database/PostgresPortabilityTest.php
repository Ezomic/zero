<?php

namespace Tests\Feature\Database;

use App\Models\Contact;
use App\Models\Email;
use App\Models\MailAccount;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * What changed for PostgreSQL that SQLite let through on its own (ZERO-149).
 * Every test here runs on both drivers; the ones about SQLite's own leftovers
 * say so and skip elsewhere.
 */
class PostgresPortabilityTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private MailAccount $account;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->account = MailAccount::factory()->create(['user_id' => $this->user->id]);
        Contact::forgetHandledThisRun();
    }

    public function test_text_longer_than_255_characters_is_stored_whole(): void
    {
        $long = str_repeat('Re: ', 80).'the original subject';
        $threadId = '<'.str_repeat('a', 300).'@mail.example>';

        $email = Email::factory()->create([
            'mail_account_id' => $this->account->id,
            'subject' => $long,
            'thread_id' => $threadId,
            'message_id' => $threadId,
            'in_reply_to' => $threadId,
            'from_name' => str_repeat('Name ', 60),
            'remote_folder_path' => str_repeat('Archive/', 40).'2026',
        ]);

        $fresh = $email->fresh();
        $this->assertSame($long, $fresh->subject);
        $this->assertSame($threadId, $fresh->thread_id);
    }

    public function test_invalid_utf8_and_nul_bytes_from_a_mail_server_do_not_stop_the_write(): void
    {
        $email = Email::factory()->create([
            'mail_account_id' => $this->account->id,
            'subject' => "Invoice \xff 2026",
            'body_text' => "line one\0line two",
        ]);

        $fresh = $email->fresh();

        if (DB::getDriverName() === 'pgsql') {
            $this->assertSame('Invoice ? 2026', $fresh->subject);
            $this->assertSame('line oneline two', $fresh->body_text);
        } else {
            // SQLite keeps the bytes; mail:clean-text deals with them before a copy.
            $this->assertSame("Invoice \xff 2026", $fresh->subject);
        }
    }

    public function test_a_lookup_by_a_value_with_invalid_utf8_finds_the_row_it_stored(): void
    {
        Email::factory()->create(['mail_account_id' => $this->account->id, 'message_id' => "<id-\xfe@x.test>"]);

        $this->assertSame(1, Email::query()->where('message_id', "<id-\xfe@x.test>")->count());
    }

    public function test_a_contact_another_worker_inserted_meanwhile_is_updated_not_duplicated(): void
    {
        $raced = false;

        // Lets the existence check run, then puts the row in before the
        // insert, which is the window two syncs meeting one address share.
        DB::listen(function (QueryExecuted $query) use (&$raced): void {
            if ($raced || ! str_starts_with($query->sql, 'select') || ! str_contains($query->sql, '"contacts"')) {
                return;
            }

            $raced = true;
            DB::table('contacts')->insert([
                'user_id' => $this->user->id,
                'email' => 'sam@example.com',
                'name' => null,
                'created_at' => now()->subDay(),
                'updated_at' => now()->subDay(),
            ]);
        });

        Contact::remember($this->user->id, 'Sam@Example.com', 'Sam');

        $this->assertTrue($raced);
        $this->assertSame(1, Contact::query()->where('email', 'sam@example.com')->count());
        $this->assertSame('Sam', Contact::query()->where('email', 'sam@example.com')->value('name'));
    }

    public function test_contact_search_ignores_case(): void
    {
        Contact::query()->create(['user_id' => $this->user->id, 'email' => 'marie@example.fr', 'name' => 'Marie Dubois']);

        $this->actingAs($this->user)
            ->getJson(route('contacts.search', ['q' => 'DUBOIS']))
            ->assertOk()
            ->assertSee('marie@example.fr');
    }

    public function test_a_suggested_folder_matches_the_sender_domain_in_any_case(): void
    {
        Email::factory()->create(['mail_account_id' => $this->account->id, 'from_address' => 'billing@Acme.Example', 'folder' => 'Bills']);
        $email = Email::factory()->create(['mail_account_id' => $this->account->id, 'from_address' => 'support@acme.example', 'folder' => 'INBOX']);

        $this->assertSame('Bills', $email->suggestedFolder());
    }

    public function test_an_account_with_api_tokens_and_their_messages_can_be_deleted(): void
    {
        $tokenId = DB::table('outbound_tokens')->insertGetId([
            'name' => 'filebox', 'token_hash' => hash('sha256', Str::random()), 'mail_account_id' => $this->account->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('outgoing_messages')->insert([
            'user_id' => $this->user->id, 'mail_account_id' => $this->account->id, 'status' => 'sent', 'send_at' => now(),
            'to_addresses' => '[]', 'cc_addresses' => '[]', 'subject' => 's', 'body' => 'b', 'attachments' => '[]',
            'via_api' => true, 'outbound_token_id' => $tokenId, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->account->delete();

        $row = DB::table('outgoing_messages')->first();
        $this->assertNull($row->mail_account_id);
        $this->assertNull($row->outbound_token_id);
        $this->assertSame(0, DB::table('outbound_tokens')->count());
    }

    public function test_clean_text_repairs_what_sqlite_stored_and_is_safe_to_run_twice(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Only SQLite can hold text PostgreSQL would refuse.');
        }

        $email = Email::factory()->create(['mail_account_id' => $this->account->id, 'subject' => "Bad \xff byte", 'body_text' => "nul\0byte"]);
        $clean = Email::factory()->create(['mail_account_id' => $this->account->id, 'subject' => 'Fine']);

        $this->assertSame(0, Artisan::call('mail:clean-text', ['--dry-run' => true]));
        $this->assertStringContainsString('emails: 1 rows would change', Artisan::output());
        $this->assertSame("Bad \xff byte", $email->fresh()->subject);

        Artisan::call('mail:clean-text');
        $this->assertSame('Bad ? byte', $email->fresh()->subject);
        $this->assertSame('nulbyte', $email->fresh()->body_text);
        $this->assertSame('Fine', $clean->fresh()->subject);

        Artisan::call('mail:clean-text');
        $this->assertStringContainsString('Nothing to clean.', Artisan::output());
    }
}
