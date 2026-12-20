<?php

namespace Tests\Feature\Mail;

use App\Models\Email;
use App\Models\MailAccount;
use App\Models\MailFolder;
use App\Models\PendingMirrorAction;
use App\Models\User;
use App\Services\Mail\ImapClientFactory;
use App\Services\Mail\ImapSyncService;
use App\Services\Mail\OAuthTokenRefresher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;
use Webklex\PHPIMAP\Client;
use Webklex\PHPIMAP\Connection\Protocols\ProtocolInterface;
use Webklex\PHPIMAP\Connection\Protocols\Response;
use Webklex\PHPIMAP\Exceptions\MessageHeaderFetchingException;
use Webklex\PHPIMAP\Folder;
use Webklex\PHPIMAP\Query\WhereQuery;

// Swaps in a pre-built client so the batching can be exercised without a live
// IMAP connection.
class TestableImapSyncServiceForBatch extends ImapSyncService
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

class ImapSyncServiceBatchActionsTest extends TestCase
{
    use RefreshDatabase;

    private MailAccount $account;

    protected function setUp(): void
    {
        parent::setUp();

        $user = User::factory()->create();
        $this->account = MailAccount::factory()->create([
            'user_id' => $user->id,
            'provider' => MailAccount::PROVIDER_IMAP,
        ]);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    private function response(bool $ok): Response&MockInterface
    {
        $response = Mockery::mock(Response::class);
        $response->shouldReceive('boolean')->andReturn($ok);

        return $response;
    }

    /** @return array{0: Client&MockInterface, 1: ProtocolInterface&MockInterface} */
    private function client(): array
    {
        $connection = Mockery::mock(ProtocolInterface::class);
        $client = Mockery::mock(Client::class);
        $client->shouldReceive('connect')->andReturnSelf();
        $client->shouldReceive('getConnection')->andReturn($connection);

        return [$client, $connection];
    }

    private function queue(string $action, string $uid, string $path = 'INBOX'): PendingMirrorAction
    {
        $email = Email::factory()->create([
            'mail_account_id' => $this->account->id,
            'folder' => 'INBOX',
            'uid' => $uid,
        ]);

        return PendingMirrorAction::create([
            'mail_account_id' => $this->account->id,
            'email_id' => $email->id,
            'action' => $action,
            'remote_folder_path' => $path,
            'uid' => $uid,
        ]);
    }

    public function test_contiguous_uids_collapse_into_one_store_command(): void
    {
        [$client, $connection] = $this->client();
        $connection->shouldReceive('selectFolder')->once()->with('INBOX');

        // The whole point of the ticket: three messages, one round-trip.
        $connection->shouldReceive('store')
            ->once()
            ->with(['\Seen'], 10, 12, '+')
            ->andReturn($this->response(true));

        $actions = collect(['10', '11', '12'])->map(fn ($uid) => $this->queue('mark_read', $uid));

        (new TestableImapSyncServiceForBatch($client))->applyPendingActions($this->account, $actions);

        $this->assertSame(0, PendingMirrorAction::count());
    }

    public function test_gaps_in_the_uid_set_become_separate_ranges(): void
    {
        [$client, $connection] = $this->client();
        $connection->shouldReceive('selectFolder')->once();

        $connection->shouldReceive('store')->once()->with(['\Seen'], 10, 11, '+')->andReturn($this->response(true));
        $connection->shouldReceive('store')->once()->with(['\Seen'], 20, null, '+')->andReturn($this->response(true));

        $actions = collect(['10', '11', '20'])->map(fn ($uid) => $this->queue('mark_read', $uid));

        (new TestableImapSyncServiceForBatch($client))->applyPendingActions($this->account, $actions);

        $this->assertSame(0, PendingMirrorAction::count());
    }

    public function test_deletes_go_out_as_one_move_and_one_expunge(): void
    {
        MailFolder::create([
            'mail_account_id' => $this->account->id,
            'local_name' => 'TRASH',
            'remote_path' => '[Gmail]/Trash',
        ]);

        [$client, $connection] = $this->client();
        $connection->shouldReceive('selectFolder')->once();

        // MOVE takes an arbitrary set, so a gap costs nothing here.
        $connection->shouldReceive('moveManyMessages')
            ->once()
            ->with(['5', '9'], '[Gmail]/Trash')
            ->andReturn($this->response(true));
        $connection->shouldReceive('expunge')->once();

        $actions = collect(['5', '9'])->map(fn ($uid) => $this->queue('delete', $uid));

        (new TestableImapSyncServiceForBatch($client))->applyPendingActions($this->account, $actions);

        $this->assertSame(0, PendingMirrorAction::count());
    }

    public function test_a_failed_range_retries_each_uid_so_one_bad_message_does_not_sink_the_batch(): void
    {
        [$client, $connection] = $this->client();
        $connection->shouldReceive('selectFolder')->once();

        $connection->shouldReceive('store')->once()->with(['\Seen'], 10, 12, '+')->andReturn($this->response(false));
        $connection->shouldReceive('store')->once()->with(['\Seen'], 10, null, '+')->andReturn($this->response(true));
        $connection->shouldReceive('store')->once()->with(['\Seen'], 11, null, '+')->andReturn($this->response(false));
        $connection->shouldReceive('store')->once()->with(['\Seen'], 12, null, '+')->andReturn($this->response(true));

        $actions = collect(['10', '11', '12'])->map(fn ($uid) => $this->queue('mark_read', $uid));

        (new TestableImapSyncServiceForBatch($client))->applyPendingActions($this->account, $actions);

        $remaining = PendingMirrorAction::sole();
        $this->assertSame('11', $remaining->uid);
        $this->assertSame(1, $remaining->attempts);
        $this->assertNull($remaining->failed_at);
    }

    public function test_each_folder_gets_its_own_select(): void
    {
        [$client, $connection] = $this->client();

        $connection->shouldReceive('selectFolder')->once()->with('INBOX');
        $connection->shouldReceive('selectFolder')->once()->with('Receipts');
        $connection->shouldReceive('store')->twice()->andReturn($this->response(true));

        $actions = collect([
            $this->queue('mark_read', '10', 'INBOX'),
            $this->queue('mark_read', '77', 'Receipts'),
        ]);

        (new TestableImapSyncServiceForBatch($client))->applyPendingActions($this->account, $actions);

        $this->assertSame(0, PendingMirrorAction::count());
    }

    public function test_an_unselectable_folder_fails_only_its_own_actions(): void
    {
        [$client, $connection] = $this->client();

        $connection->shouldReceive('selectFolder')->with('INBOX')->andThrow(new \RuntimeException('no such folder'));
        $connection->shouldReceive('selectFolder')->with('Receipts');
        $connection->shouldReceive('store')->once()->with(['\Seen'], 77, null, '+')->andReturn($this->response(true));

        $inbox = $this->queue('mark_read', '10', 'INBOX');
        $receipts = $this->queue('mark_read', '77', 'Receipts');

        (new TestableImapSyncServiceForBatch($client))->applyPendingActions($this->account, collect([$inbox, $receipts]));

        $this->assertNull($receipts->fresh());
        $this->assertSame('no such folder', $inbox->fresh()->last_error);
    }

    public function test_an_action_is_abandoned_after_three_attempts(): void
    {
        $action = $this->queue('mark_read', '10');

        foreach (range(1, 3) as $attempt) {
            [$client, $connection] = $this->client();
            $connection->shouldReceive('selectFolder')->once();
            $connection->shouldReceive('store')->andReturn($this->response(false));

            (new TestableImapSyncServiceForBatch($client))->applyPendingActions(
                $this->account,
                PendingMirrorAction::query()->pending()->get(),
            );
        }

        $action->refresh();
        $this->assertSame(3, $action->attempts);
        $this->assertNotNull($action->failed_at);
        $this->assertSame(0, PendingMirrorAction::query()->pending()->count());
    }

    /**
     * Star rides the same batching as the read flag, so a burst of stars is
     * one UID STORE rather than one IMAP session each (ZERO-113).
     */
    public function test_stars_batch_into_one_flagged_store(): void
    {
        [$client, $connection] = $this->client();
        $connection->shouldReceive('selectFolder')->once()->with('INBOX');

        $connection->shouldReceive('store')
            ->once()
            ->with(['\\Flagged'], 20, 22, '+')
            ->andReturn($this->response(true));

        $actions = collect(['20', '21', '22'])->map(fn ($uid) => $this->queue('star', $uid));

        (new TestableImapSyncServiceForBatch($client))->applyPendingActions($this->account, $actions);

        $this->assertSame(0, PendingMirrorAction::count());
    }

    public function test_unstarring_removes_the_flag(): void
    {
        [$client, $connection] = $this->client();
        $connection->shouldReceive('selectFolder')->once()->with('INBOX');

        $connection->shouldReceive('store')
            ->once()
            ->with(['\\Flagged'], 30, null, '-')
            ->andReturn($this->response(true));

        (new TestableImapSyncServiceForBatch($client))->applyPendingActions(
            $this->account,
            collect([$this->queue('unstar', '30')]),
        );

        $this->assertSame(0, PendingMirrorAction::count());
    }

    /**
     * Read state and stars are separate flags, so a folder holding both kinds
     * of pending action issues one command per flag rather than mixing them.
     */
    public function test_read_and_star_actions_do_not_share_a_command(): void
    {
        [$client, $connection] = $this->client();
        $connection->shouldReceive('selectFolder')->once()->with('INBOX');

        $connection->shouldReceive('store')->once()->with(['\\Seen'], 40, null, '+')->andReturn($this->response(true));
        $connection->shouldReceive('store')->once()->with(['\\Flagged'], 41, null, '+')->andReturn($this->response(true));

        (new TestableImapSyncServiceForBatch($client))->applyPendingActions(
            $this->account,
            collect([$this->queue('mark_read', '40'), $this->queue('star', '41')]),
        );

        $this->assertSame(0, PendingMirrorAction::count());
    }

    private function outreachFolder(): void
    {
        MailFolder::create(['mail_account_id' => $this->account->id, 'local_name' => 'Outreach', 'remote_path' => 'INBOX.Outreach']);
    }

    private function moveResponse(bool $ok, array $lines = []): Response&MockInterface
    {
        $response = $this->response($ok);
        $response->shouldReceive('getResponse')->andReturn($lines);

        return $response;
    }

    /**
     * A client whose set move is refused, and whose one-at-a-time lookup by
     * UID then throws the given error.
     */
    private function clientWhereTheMoveLookupThrows(\Throwable $error): Client&MockInterface
    {
        [$client, $connection] = $this->client();
        $connection->shouldReceive('selectFolder')->once();
        $connection->shouldReceive('moveManyMessages')->andReturn($this->moveResponse(false));

        $query = Mockery::mock(WhereQuery::class);
        $query->shouldReceive('getMessageByUid')->andThrow($error);
        $folder = Mockery::mock(Folder::class);
        $folder->shouldReceive('messages')->andReturn($query);
        $client->shouldReceive('getFolder')->with('INBOX')->andReturn($folder);

        return $client;
    }

    /**
     * A message moved twice (or moved by another client) is no longer in the
     * source folder, and the server answers "no headers found". Retrying could
     * never work, so the move counts as done instead of ending as "gave up
     * after 3 attempts" on the accounts page. The stale row is hidden so the
     * next sync's copy does not show beside it.
     */
    public function test_a_move_whose_message_already_left_the_folder_counts_as_done(): void
    {
        $this->outreachFolder();
        $action = $this->queue('move:Outreach', '2255');

        (new TestableImapSyncServiceForBatch($this->clientWhereTheMoveLookupThrows(new MessageHeaderFetchingException('no headers found'))))
            ->applyPendingActions($this->account, PendingMirrorAction::query()->pending()->get());

        $this->assertDatabaseMissing('pending_mirror_actions', ['id' => $action->id]);
        $email = $action->email->refresh();
        $this->assertNull($email->uid);
        $this->assertTrue($email->is_deleted);
    }

    public function test_any_other_move_error_still_counts_as_a_failed_attempt(): void
    {
        $this->outreachFolder();
        $action = $this->queue('move:Outreach', '2255');

        (new TestableImapSyncServiceForBatch($this->clientWhereTheMoveLookupThrows(new \RuntimeException('connection reset'))))
            ->applyPendingActions($this->account, PendingMirrorAction::query()->pending()->get());

        $action->refresh();
        $this->assertSame(1, $action->attempts);
        $this->assertSame('connection reset', $action->last_error);
        $this->assertSame('2255', $action->email->refresh()->uid);
    }

    /**
     * The whole point: many moves to one folder are one UID MOVE, not one
     * folder lookup and full message download each, and the COPYUID reply
     * gives every message its UID in the new folder.
     */
    public function test_moves_to_one_folder_go_out_as_one_command_and_take_their_new_uids(): void
    {
        $this->outreachFolder();
        $a = $this->queue('move:Outreach', '10');
        $b = $this->queue('move:Outreach', '11');
        $c = $this->queue('move:Outreach', '14');

        [$client, $connection] = $this->client();
        $connection->shouldReceive('selectFolder')->once();
        $connection->shouldReceive('moveManyMessages')->once()
            ->with(['10', '11', '14'], 'INBOX.Outreach')
            ->andReturn($this->moveResponse(true, ['OK [COPYUID 1700000000 10:11,14 501:503] (Success)']));
        $client->shouldNotReceive('getFolder');

        (new TestableImapSyncServiceForBatch($client))->applyPendingActions($this->account, PendingMirrorAction::query()->pending()->get());

        $this->assertSame(0, PendingMirrorAction::count());
        $this->assertSame(['501', '502', '503'], [$a->email->refresh()->uid, $b->email->refresh()->uid, $c->email->refresh()->uid]);
        $this->assertSame('INBOX.Outreach', $a->email->remote_folder_path);
    }

    public function test_each_target_folder_gets_its_own_move(): void
    {
        $this->outreachFolder();
        MailFolder::create(['mail_account_id' => $this->account->id, 'local_name' => 'Flare', 'remote_path' => 'INBOX.Flare']);
        $this->queue('move:Outreach', '10');
        $this->queue('move:Flare', '11');

        [$client, $connection] = $this->client();
        $connection->shouldReceive('selectFolder')->once();
        $connection->shouldReceive('moveManyMessages')->once()->with(['10'], 'INBOX.Outreach')->andReturn($this->moveResponse(true, ['OK [COPYUID 1 10 7]']));
        $connection->shouldReceive('moveManyMessages')->once()->with(['11'], 'INBOX.Flare')->andReturn($this->moveResponse(true, ['OK [COPYUID 1 11 8]']));

        (new TestableImapSyncServiceForBatch($client))->applyPendingActions($this->account, PendingMirrorAction::query()->pending()->get());

        $this->assertSame(0, PendingMirrorAction::count());
    }

    /**
     * A server without UIDPLUS moves the messages but does not say where they
     * landed. The old UIDs must go, and the rows are hidden so the next sync's
     * copies replace them instead of showing twice.
     */
    public function test_a_move_without_a_copyuid_reply_hands_the_message_to_the_next_sync(): void
    {
        $this->outreachFolder();
        $action = $this->queue('move:Outreach', '10');

        [$client, $connection] = $this->client();
        $connection->shouldReceive('selectFolder')->once();
        $connection->shouldReceive('moveManyMessages')->once()->andReturn($this->moveResponse(true, ['OK Done']));

        (new TestableImapSyncServiceForBatch($client))->applyPendingActions($this->account, PendingMirrorAction::query()->pending()->get());

        $this->assertSame(0, PendingMirrorAction::count());
        $email = $action->email->refresh();
        $this->assertNull($email->uid);
        $this->assertTrue($email->is_deleted);
    }

    public function test_a_move_to_an_unknown_folder_fails_without_touching_the_server(): void
    {
        $action = $this->queue('move:Nowhere', '10');

        [$client, $connection] = $this->client();
        $connection->shouldReceive('selectFolder')->once();
        $connection->shouldNotReceive('moveManyMessages');

        (new TestableImapSyncServiceForBatch($client))->applyPendingActions($this->account, PendingMirrorAction::query()->pending()->get());

        $action->refresh();
        $this->assertSame(1, $action->attempts);
        $this->assertSame('Unknown target folder: Nowhere', $action->last_error);
    }

    /**
     * Moving in Zero clears the email's UID before the move is queued, with
     * the old UID on the action. The batch must still give it the new UID, or
     * the next sync stores the moved message as a second row beside it (prod,
     * 2026-12-20: 62 Gmail emails shown twice).
     */
    public function test_a_move_queued_the_usual_way_with_the_uid_already_cleared_takes_its_new_uid(): void
    {
        $this->outreachFolder();
        $action = $this->queue('move:Outreach', '10');
        $action->email->update(['folder' => 'Outreach', 'uid' => null]);

        [$client, $connection] = $this->client();
        $connection->shouldReceive('selectFolder')->once();
        $connection->shouldReceive('moveManyMessages')->once()->andReturn($this->moveResponse(true, ['* OK [COPYUID 9 10 77]']));

        (new TestableImapSyncServiceForBatch($client))->applyPendingActions($this->account, PendingMirrorAction::query()->pending()->get());

        $email = $action->email->refresh();
        $this->assertSame('77', $email->uid);
        $this->assertFalse($email->is_deleted);
    }

    public function test_an_email_a_sync_already_placed_elsewhere_is_left_alone(): void
    {
        $this->outreachFolder();
        $action = $this->queue('move:Outreach', '10');
        $action->email->update(['folder' => 'Outreach', 'uid' => '300']);

        [$client, $connection] = $this->client();
        $connection->shouldReceive('selectFolder')->once();
        $connection->shouldReceive('moveManyMessages')->once()->andReturn($this->moveResponse(true, ['* OK [COPYUID 9 10 77]']));

        (new TestableImapSyncServiceForBatch($client))->applyPendingActions($this->account, PendingMirrorAction::query()->pending()->get());

        $this->assertSame('300', $action->email->refresh()->uid);
    }
}
