<?php

namespace Tests\Feature\Mail;

use App\Actions\Mail\UnarchiveMessages;
use App\Exceptions\SyncBudgetExceededException;
use App\Models\Email;
use App\Models\MailAccount;
use App\Models\MailFolder;
use App\Models\PendingMirrorAction;
use App\Models\User;
use App\Services\Mail\ImapClientFactory;
use App\Services\Mail\ImapSyncService;
use App\Services\Mail\OAuthTokenRefresher;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;
use Webklex\PHPIMAP\Address;
use Webklex\PHPIMAP\Client;
use Webklex\PHPIMAP\Connection\Protocols\ProtocolInterface;
use Webklex\PHPIMAP\Connection\Protocols\Response;
use Webklex\PHPIMAP\Folder;
use Webklex\PHPIMAP\Message;
use Webklex\PHPIMAP\Query\WhereQuery;
use Webklex\PHPIMAP\Support\FlagCollection;
use Webklex\PHPIMAP\Support\MessageCollection;

class TestableImapSyncServiceForGmailUnfiled extends ImapSyncService
{
    public function callSyncGmailUnfiled(MailAccount $account, Client $client, CarbonInterface $deadline): void
    {
        $this->syncGmailUnfiled($account, $client, $deadline);
    }

    public function callReconcileRemoteState(MailAccount $account, Folder $folder, string $folderName, array $serverUids): void
    {
        $this->reconcileRemoteState($account, $folder, $folderName, $serverUids);
    }
}

/**
 * Gmail mail archived without a label, or sent while Sent is hidden from IMAP,
 * lives only in All Mail. It is imported by Gmail's own search rather than by
 * syncing All Mail, which would duplicate every labelled message.
 */
class GmailUnfiledSyncTest extends TestCase
{
    use RefreshDatabase;

    private const ALL_MAIL = '[Gmail]/All Mail';

    private const QUERY = 'has:nouserlabels -in:inbox -in:drafts -in:chats -in:spam -in:trash';

    private TestableImapSyncServiceForGmailUnfiled $service;

    private MailAccount $account;

    /** @var list<array<int>> uid batches handed to curate_messages() */
    private array $fetched = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = new TestableImapSyncServiceForGmailUnfiled(new ImapClientFactory(Mockery::mock(OAuthTokenRefresher::class)));
        $this->account = MailAccount::factory()->create(['user_id' => User::factory()->create()->id]);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        Mockery::close();
    }

    private function response(mixed $data): Response
    {
        $response = Mockery::mock(Response::class);
        $response->shouldReceive('validatedData')->andReturn($data);

        return $response;
    }

    private function message(int $uid, bool $read = true): Message
    {
        $message = Mockery::mock(Message::class);
        $message->shouldReceive('getUid')->andReturn($uid);
        $message->shouldReceive('getFlags')->andReturn(new FlagCollection($read ? ['Seen' => 'Seen'] : []));
        $message->shouldReceive('getMessageId')->andReturn(null);
        $message->shouldReceive('getInReplyTo')->andReturn(null);
        $message->shouldReceive('getReferences')->andReturn(null);
        $message->shouldReceive('getFrom')->andReturn([new Address((object) ['mail' => 'someone@example.com', 'personal' => 'Someone'])]);
        $message->shouldReceive('getTo')->andReturn(null);
        $message->shouldReceive('getCc')->andReturn(null);
        $message->shouldReceive('getSubject')->andReturn(new class
        {
            public function toString(): string
            {
                return 'Subject';
            }
        });
        $message->shouldReceive('getDate')->andReturn(new class
        {
            public function toDate(): Carbon
            {
                return Carbon::parse('2026-01-01T00:00:00Z');
            }
        });

        return $message;
    }

    /**
     * @param  list<int>  $archived  uids Gmail's search reports as archived
     * @param  list<int>  $sent  uids it reports as sent
     * @param  list<int>  $unseen
     */
    private function gmail(array $archived, array $sent, array $unseen = [], bool $isGmail = true, int $uidValidity = 7): Client
    {
        $connection = Mockery::mock(ProtocolInterface::class);
        $connection->shouldReceive('getCapabilities')->andReturn($this->response($isGmail ? ['IMAP4rev1', 'X-GM-EXT-1'] : ['IMAP4rev1']));
        $connection->shouldReceive('folders')->with('', '*')->andReturn($this->response([
            'INBOX' => ['delimiter' => '/', 'flags' => ['\HasNoChildren']],
            self::ALL_MAIL => ['delimiter' => '/', 'flags' => ['\All', '\HasNoChildren']],
        ]));
        $connection->shouldReceive('search')->with(['X-GM-RAW', '"'.self::QUERY.' in:sent"'])->andReturn($this->response($sent));
        $connection->shouldReceive('search')->with(['X-GM-RAW', '"'.self::QUERY.' -in:sent"'])->andReturn($this->response($archived));
        $connection->shouldReceive('search')->with(['UNSEEN'])->andReturn($this->response($unseen));
        $connection->shouldReceive('search')->with(['FLAGGED'])->andReturn($this->response([]));

        $client = Mockery::mock(Client::class);
        $client->shouldReceive('getConnection')->andReturn($connection);

        /** @var Folder&MockInterface $folder */
        $folder = Mockery::mock(Folder::class);
        $folder->full_name = self::ALL_MAIL;
        $folder->path = self::ALL_MAIL;
        $folder->shouldReceive('examine')->andReturn(['uidvalidity' => $uidValidity]);
        $folder->shouldReceive('getClient')->andReturn($client);

        $query = Mockery::mock(WhereQuery::class);
        $query->shouldReceive('setFetchBody')->with(false)->andReturnSelf();
        $query->shouldReceive('curate_messages')->andReturnUsing(function ($uids) {
            $this->fetched[] = array_map('intval', $uids->all());

            return new MessageCollection(array_map(fn ($uid) => $this->message((int) $uid), $uids->all()));
        });
        $folder->shouldReceive('query')->andReturn($query);

        $client->shouldReceive('getFolder')->with(self::ALL_MAIL)->andReturn($folder);

        return $client;
    }

    private function syncWith(Client $client): void
    {
        $this->service->callSyncGmailUnfiled($this->account, $client, now()->addHour());
    }

    private function stored(int $uid, string $folder, array $attributes = []): Email
    {
        return Email::factory()->create(array_merge([
            'mail_account_id' => $this->account->id,
            'folder' => $folder,
            'remote_folder_path' => self::ALL_MAIL,
            'uid' => (string) $uid,
            'is_archived' => $folder !== 'SENT',
            'is_read' => true,
        ], $attributes));
    }

    public function test_archived_mail_lands_archived_and_sent_mail_lands_in_sent(): void
    {
        $this->syncWith($this->gmail(archived: [10, 11], sent: [12]));

        $archived = Email::where('folder', self::ALL_MAIL)->orderBy('uid')->get();
        $this->assertSame(['10', '11'], $archived->pluck('uid')->all());
        $this->assertTrue($archived->every(fn (Email $e) => $e->is_archived && $e->remote_folder_path === self::ALL_MAIL));

        $sent = Email::where('folder', 'SENT')->sole();
        $this->assertSame('12', $sent->uid);
        $this->assertFalse($sent->is_archived);
        $this->assertSame(self::ALL_MAIL, $sent->remote_folder_path);
    }

    public function test_only_messages_not_yet_stored_are_fetched(): void
    {
        $this->stored(10, self::ALL_MAIL);

        $this->syncWith($this->gmail(archived: [10, 11], sent: []));

        $this->assertSame([[11]], $this->fetched);
        $this->assertSame(2, Email::count());
    }

    public function test_a_caught_up_account_fetches_nothing(): void
    {
        $this->stored(10, self::ALL_MAIL);
        $this->stored(12, 'SENT');

        $this->syncWith($this->gmail(archived: [10], sent: [12]));

        $this->assertSame([], $this->fetched);
    }

    public function test_a_message_that_gained_a_label_is_removed_since_its_folder_now_syncs_it(): void
    {
        $labelled = $this->stored(10, self::ALL_MAIL);
        $kept = $this->stored(11, self::ALL_MAIL);

        $this->syncWith($this->gmail(archived: [11], sent: []));

        $this->assertTrue($labelled->fresh()->is_deleted);
        $this->assertFalse($kept->fresh()->is_deleted);
    }

    public function test_a_message_unfiled_again_is_revived_not_fetched_twice(): void
    {
        $email = $this->stored(10, self::ALL_MAIL, ['is_deleted' => true]);

        $this->syncWith($this->gmail(archived: [10], sent: []));

        $this->assertFalse($email->fresh()->is_deleted);
        $this->assertSame([], $this->fetched);
    }

    public function test_an_empty_search_deletes_nothing(): void
    {
        $email = $this->stored(10, self::ALL_MAIL);

        $this->syncWith($this->gmail(archived: [], sent: []));

        $this->assertFalse($email->fresh()->is_deleted);
    }

    public function test_read_state_is_reconciled_from_gmail(): void
    {
        $email = $this->stored(10, self::ALL_MAIL, ['is_read' => true]);

        $this->syncWith($this->gmail(archived: [10], sent: [], unseen: [10]));

        $this->assertFalse($email->fresh()->is_read);
    }

    public function test_a_row_with_a_queued_action_is_left_alone(): void
    {
        $email = $this->stored(10, self::ALL_MAIL);
        PendingMirrorAction::create([
            'mail_account_id' => $this->account->id,
            'email_id' => $email->id,
            'action' => 'delete',
            'remote_folder_path' => self::ALL_MAIL,
            'uid' => '10',
        ]);

        $this->syncWith($this->gmail(archived: [11], sent: []));

        $this->assertFalse($email->fresh()->is_deleted);
    }

    public function test_accounts_without_gmail_extensions_are_skipped(): void
    {
        $this->syncWith($this->gmail(archived: [10], sent: [], isGmail: false));

        $this->assertSame(0, Email::count());
    }

    public function test_a_changed_uidvalidity_drops_the_stored_rows_and_imports_afresh(): void
    {
        $this->syncWith($this->gmail(archived: [10], sent: [], uidValidity: 7));
        $old = Email::sole();

        $this->fetched = [];
        $this->syncWith($this->gmail(archived: [10], sent: [], uidValidity: 8));

        $this->assertTrue($old->fresh()->is_deleted);
        $this->assertSame([[10]], $this->fetched);
        $this->assertSame(1, Email::where('is_deleted', false)->count());
    }

    public function test_the_import_stops_at_the_time_budget(): void
    {
        $this->expectException(SyncBudgetExceededException::class);

        $this->service->callSyncGmailUnfiled($this->account, $this->gmail(archived: range(1, 60), sent: []), now()->subSecond());
    }

    public function test_reconciling_a_sent_label_leaves_unfiled_sent_mail_alone(): void
    {
        // "Sent Items" is a label mapped to SENT by name, with its own uids.
        $unfiled = $this->stored(5, 'SENT');

        $connection = Mockery::mock(ProtocolInterface::class);
        $connection->shouldReceive('search')->andReturn($this->response([]));
        $client = Mockery::mock(Client::class);
        $client->shouldReceive('getConnection')->andReturn($connection);
        $folder = Mockery::mock(Folder::class);
        $folder->full_name = 'Sent Items';
        $folder->path = 'Sent Items';
        $folder->shouldReceive('getClient')->andReturn($client);

        $this->service->callReconcileRemoteState($this->account, $folder, 'SENT', [99]);

        $this->assertFalse($unfiled->fresh()->is_deleted);
    }

    public function test_unarchiving_unfiled_gmail_mail_files_it_in_the_inbox(): void
    {
        Bus::fake();
        $email = $this->stored(10, self::ALL_MAIL);

        app(UnarchiveMessages::class)->handle(collect([$email]));

        $email->refresh();
        $this->assertSame('INBOX', $email->folder);
        $this->assertNull($email->uid);
        $this->assertFalse($email->is_archived);

        $action = PendingMirrorAction::sole();
        $this->assertSame('move:INBOX', $action->action);
        $this->assertSame(self::ALL_MAIL, $action->remote_folder_path);
        $this->assertSame('10', (string) $action->uid);
    }

    public function test_unarchiving_ordinary_mail_only_clears_the_flag(): void
    {
        Bus::fake();
        MailFolder::create(['mail_account_id' => $this->account->id, 'local_name' => 'Work', 'remote_path' => 'Work']);
        $inbox = Email::factory()->create(['mail_account_id' => $this->account->id, 'folder' => 'INBOX', 'remote_folder_path' => 'INBOX', 'uid' => '1', 'is_archived' => true]);
        $label = Email::factory()->create(['mail_account_id' => $this->account->id, 'folder' => 'Work', 'remote_folder_path' => 'Work', 'uid' => '2', 'is_archived' => true]);

        app(UnarchiveMessages::class)->handle(collect([$inbox, $label]));

        $this->assertSame('INBOX', $inbox->fresh()->folder);
        $this->assertSame('Work', $label->fresh()->folder);
        $this->assertFalse($label->fresh()->is_archived);
        $this->assertSame(0, PendingMirrorAction::count());
    }
}
