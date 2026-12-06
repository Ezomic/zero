<?php

namespace Tests\Feature\Console;

use App\Models\Email;
use App\Models\MailAccount;
use App\Models\User;
use App\Services\Mail\ImapClientFactory;
use App\Services\Mail\ImapSyncService;
use App\Services\Mail\OAuthTokenRefresher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;
use Webklex\PHPIMAP\Client;
use Webklex\PHPIMAP\Config;
use Webklex\PHPIMAP\Connection\Protocols\ProtocolInterface;
use Webklex\PHPIMAP\Connection\Protocols\Response;
use Webklex\PHPIMAP\IMAP;

class TestableImapSyncServiceForRepair extends ImapSyncService
{
    public function __construct(private Client $client)
    {
        parent::__construct(new ImapClientFactory(Mockery::mock(OAuthTokenRefresher::class)));
    }

    protected function buildClient(MailAccount $account): Client
    {
        return $this->client;
    }
}

class RepairSentAtCommandTest extends TestCase
{
    use RefreshDatabase;

    private MailAccount $account;

    protected function setUp(): void
    {
        parent::setUp();

        $this->account = MailAccount::factory()->create([
            'user_id' => User::factory(),
            'provider' => MailAccount::PROVIDER_IMAP,
            'is_active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        Mockery::close();
    }

    /**
     * Only SELECT and a header FETCH are expected; any flag STORE would be an
     * unexpected call on the mock and fail the test.
     *
     * @param  array<int, string>  $dateHeaders  uid => Date header value
     */
    private function fakeServer(array $dateHeaders): ProtocolInterface&MockInterface
    {
        $selected = Mockery::mock(Response::class);
        $selected->shouldReceive('validate')->andReturnSelf();

        $fetched = Mockery::mock(Response::class);
        $fetched->shouldReceive('validatedData')->andReturn(array_map(fn (string $date): string => "Date: {$date}\r\nSubject: x\r\n", $dateHeaders));

        $connection = Mockery::mock(ProtocolInterface::class);
        $connection->shouldReceive('selectFolder')->with('INBOX')->andReturn($selected);
        $connection->shouldReceive('headers')->with(Mockery::type('array'), 'RFC822', IMAP::ST_UID)->andReturn($fetched);

        $client = Mockery::mock(Client::class);
        $client->shouldReceive('connect')->andReturnSelf();
        $client->shouldReceive('getConnection')->andReturn($connection);
        $client->shouldReceive('getConfig')->andReturn(Config::make());

        $this->app->instance(ImapSyncService::class, new TestableImapSyncServiceForRepair($client));

        return $connection;
    }

    private function email(?string $uid, string $sentAt): Email
    {
        return Email::factory()->create([
            'mail_account_id' => $this->account->id,
            'folder' => 'INBOX',
            'remote_folder_path' => 'INBOX',
            'uid' => $uid,
            'sent_at' => $sentAt,
        ]);
    }

    private function storedSentAt(Email $email): mixed
    {
        return DB::table('emails')->where('id', $email->id)->value('sent_at');
    }

    public function test_it_fixes_a_shifted_row_and_leaves_a_correct_one_alone(): void
    {
        $wrong = $this->email('101', '2026-12-06 08:29:16');
        $right = $this->email('102', '2026-12-06 09:00:00');
        $gone = $this->email('103', '2026-12-01 10:00:00');
        $noUid = $this->email(null, '2026-12-01 11:00:00');
        $rightUpdatedAt = DB::table('emails')->where('id', $right->id)->value('updated_at');

        $this->fakeServer([
            101 => 'Sun, 06 Dec 2026 08:29:16 -0800',
            102 => 'Sun, 06 Dec 2026 10:00:00 +0100',
        ]);

        $this->artisan('mail:repair-sent-at', ['--account' => $this->account->id])
            ->expectsOutputToContain('checked 3, fixed 1, unchanged 1, not found 1, no uid 1')
            ->assertSuccessful();

        $this->assertSame('2026-12-06 16:29:16', $this->storedSentAt($wrong));
        $this->assertSame('2026-12-06 09:00:00', $this->storedSentAt($right));
        $this->assertSame($rightUpdatedAt, DB::table('emails')->where('id', $right->id)->value('updated_at'));
        $this->assertSame('2026-12-01 10:00:00', $this->storedSentAt($gone));
        $this->assertSame('2026-12-01 11:00:00', $this->storedSentAt($noUid));
        $this->assertFalse((bool) $wrong->fresh()?->is_read);
    }

    public function test_a_second_run_changes_nothing(): void
    {
        $this->email('101', '2026-12-06 08:29:16');
        $this->fakeServer([101 => 'Sun, 06 Dec 2026 08:29:16 -0800']);

        $this->artisan('mail:repair-sent-at')->assertSuccessful();

        $this->artisan('mail:repair-sent-at')
            ->expectsOutputToContain('fixed 0, unchanged 1')
            ->assertSuccessful();
    }

    public function test_dry_run_counts_without_writing(): void
    {
        $wrong = $this->email('101', '2026-12-06 08:29:16');
        $this->fakeServer([101 => 'Sun, 06 Dec 2026 08:29:16 -0800']);

        $this->artisan('mail:repair-sent-at', ['--dry-run' => true])
            ->expectsOutputToContain('would fix 1')
            ->assertSuccessful();

        $this->assertSame('2026-12-06 08:29:16', $this->storedSentAt($wrong));
    }

    public function test_a_missing_folder_is_counted_not_fatal(): void
    {
        $email = $this->email('101', '2026-12-06 08:29:16');

        $connection = $this->fakeServer([]);
        $connection->shouldReceive('selectFolder')->with('Gone')->andThrow(new \RuntimeException('NO such mailbox'));
        $email->update(['remote_folder_path' => 'Gone']);

        $this->artisan('mail:repair-sent-at')
            ->expectsOutputToContain('checked 1, fixed 0, unchanged 0, not found 1')
            ->assertSuccessful();

        $this->assertSame('2026-12-06 08:29:16', $this->storedSentAt($email));
    }

    public function test_outlook_accounts_are_skipped(): void
    {
        $this->account->update(['provider' => MailAccount::PROVIDER_OUTLOOK]);

        $this->artisan('mail:repair-sent-at')
            ->expectsOutputToContain('skipped, Graph dates were always stored in UTC')
            ->assertSuccessful();
    }
}
