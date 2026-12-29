<?php

namespace Tests\Feature\Mail;

use App\Jobs\SyncMailAccountJob;
use App\Models\Email;
use App\Models\MailAccount;
use App\Models\MailFolder;
use App\Models\PendingMirrorAction;
use App\Models\User;
use App\Services\Mail\ImapClientFactory;
use App\Services\Mail\ImapSyncService;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;
use Webklex\PHPIMAP\Client;
use Webklex\PHPIMAP\Connection\Protocols\ImapProtocol;
use Webklex\PHPIMAP\Connection\Protocols\Response;
use Webklex\PHPIMAP\Folder;
use Webklex\PHPIMAP\Support\FolderCollection;

/** Records which folders a run opens instead of syncing them. */
class FolderRecordingSyncService extends ImapSyncService
{
    /** @var list<string> */
    public array $opened = [];

    public int $unfiledRuns = 0;

    protected function syncFolder(MailAccount $account, Folder $folder, MailFolder $folderRecord, string $folderName, int $limit, ?CarbonInterface $deadline = null): void
    {
        $this->opened[] = $folderRecord->remote_path;
    }

    protected function syncGmailUnfiled(MailAccount $account, Client $client, CarbonInterface $deadline): void
    {
        $this->unfiledRuns++;
    }
}

class GmailChangedFoldersTest extends TestCase
{
    use RefreshDatabase;

    private const FOLDERS = ['INBOX', 'A', 'B', 'C', 'D', 'E', 'Caf&AOk-'];

    private MailAccount $account;

    private int $marker = 100;

    /** @var array<string, array{int, int, int, int}> messages, uidnext, uidvalidity, unseen */
    private array $counts = [];

    /** @var list<string> */
    private array $capabilities = ['X-GM-EXT-1', 'LIST-STATUS', 'CONDSTORE'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->account = MailAccount::factory()->create(['user_id' => User::factory()->create()->id]);
        $this->counts = array_fill_keys(self::FOLDERS, [5, 6, 1, 0]);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        Mockery::close();
    }

    private function syncOnce(): FolderRecordingSyncService
    {
        $this->travel(1)->minutes();

        $rows = [];
        foreach ($this->counts as $name => [$messages, $uidNext, $validity, $unseen]) {
            $rows[] = ['LIST', ['\HasNoChildren'], '/', $name];
            $rows[] = ['STATUS', $name, ['HIGHESTMODSEQ', (string) $this->marker, 'MESSAGES', (string) $messages, 'UIDNEXT', (string) $uidNext, 'UIDVALIDITY', (string) $validity, 'UNSEEN', (string) $unseen]];
        }

        $connection = Mockery::mock(ImapProtocol::class);
        $connection->shouldReceive('getCapabilities')->andReturn($this->response($this->capabilities));
        $connection->shouldReceive('requestAndResponse')->andReturn($this->response($rows));

        $folders = collect(self::FOLDERS)->map(function (string $name): Folder {
            $folder = Mockery::mock(Folder::class);
            $folder->path = $name;
            $folder->full_name = mb_convert_encoding($name, 'UTF-8', 'UTF7-IMAP');
            $folder->name = $folder->full_name;
            $folder->shouldReceive('examine')->andReturn(['exists' => 5]);

            return $folder;
        });

        $client = Mockery::mock(Client::class);
        $client->shouldReceive('connect');
        $client->shouldReceive('getConnection')->andReturn($connection);
        $client->shouldReceive('getFolders')->andReturn(new FolderCollection($folders->all()));
        $client->shouldReceive('getFolder')->andReturnUsing(fn (string $path) => $folders->firstWhere('full_name', $path));

        $factory = Mockery::mock(ImapClientFactory::class);
        $factory->shouldReceive('make')->andReturn($client);

        $service = new FolderRecordingSyncService($factory);
        $service->sync($this->account);

        return $service;
    }

    private function response(mixed $data): Response
    {
        $response = Mockery::mock(Response::class);
        $response->shouldReceive('validatedData')->andReturn($data);

        return $response;
    }

    public function test_nothing_is_opened_when_the_account_did_not_change(): void
    {
        $this->assertCount(7, $this->syncOnce()->opened);

        $second = $this->syncOnce();

        $this->assertSame([], $second->opened);
        $this->assertSame(0, $second->unfiledRuns);
        $this->assertSame('idle', $this->account->fresh()->sync_status);
    }

    public function test_a_folder_with_other_counts_is_opened_and_so_is_the_inbox(): void
    {
        $this->syncOnce();
        $this->marker++;
        $this->counts['E'] = [6, 7, 1, 1];
        $this->counts['Caf&AOk-'] = [4, 6, 1, 0];

        $run = $this->syncOnce();

        $this->assertContains('E', $run->opened);
        $this->assertContains('Café', $run->opened);
        $this->assertContains('INBOX', $run->opened);
        $this->assertSame(1, $run->unfiledRuns);
    }

    public function test_quiet_folders_take_turns_until_each_was_seen_at_the_new_marker(): void
    {
        $this->syncOnce();
        $this->marker++;

        $first = array_diff($this->syncOnce()->opened, ['INBOX']);
        $second = $this->syncOnce()->opened;

        $this->assertCount(3, $first);
        $this->assertCount(3, $second);
        $this->assertSame([], array_intersect($first, $second));
        $this->assertSame([], $this->syncOnce()->opened);
    }

    public function test_a_folder_is_opened_again_while_our_own_action_is_on_its_way(): void
    {
        $email = Email::factory()->create(['mail_account_id' => $this->account->id, 'folder' => 'A', 'uid' => '1']);
        $action = PendingMirrorAction::create([
            'mail_account_id' => $this->account->id, 'email_id' => $email->id, 'action' => 'mark_read', 'uid' => '1', 'remote_folder_path' => 'A',
        ]);

        $this->syncOnce();
        $this->assertCount(7, $this->syncOnce()->opened);

        $action->delete();
        $this->assertCount(7, $this->syncOnce()->opened);
        $this->assertSame([], $this->syncOnce()->opened);
    }

    public function test_every_folder_is_opened_on_a_server_without_these_counts(): void
    {
        $this->capabilities = ['IMAP4rev1', 'LIST-STATUS', 'CONDSTORE'];

        $this->syncOnce();

        $this->assertCount(7, $this->syncOnce()->opened);
    }

    public function test_a_provider_can_be_synced_on_its_own(): void
    {
        Queue::fake();
        MailAccount::factory()->create(['user_id' => $this->account->user_id, 'provider' => MailAccount::PROVIDER_OUTLOOK]);
        MailAccount::factory()->create(['user_id' => $this->account->user_id, 'provider' => MailAccount::PROVIDER_GMAIL]);

        $this->artisan('mail:sync', ['--provider' => 'outlook'])->assertSuccessful();

        Queue::assertPushed(SyncMailAccountJob::class, 1);
    }
}
