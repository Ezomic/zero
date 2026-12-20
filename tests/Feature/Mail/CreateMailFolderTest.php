<?php

namespace Tests\Feature\Mail;

use App\Actions\Mail\CreateMailFolder;
use App\Models\MailAccount;
use App\Models\MailFolder;
use App\Models\User;
use App\Services\Mail\ImapSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;
use Webklex\PHPIMAP\Client;
use Webklex\PHPIMAP\Folder;
use Webklex\PHPIMAP\Support\FolderCollection;

class CreateMailFolderTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        Mockery::close();
    }

    private function imapAccount(): MailAccount
    {
        return MailAccount::factory()->create(['user_id' => $this->user->id, 'provider' => MailAccount::PROVIDER_IMAP]);
    }

    private function folder(string $fullName, string $delimiter = '/'): Folder
    {
        /** @var Folder&MockInterface $folder */
        $folder = Mockery::mock(Folder::class);
        $folder->full_name = $fullName;
        $folder->path = $fullName;
        $folder->delimiter = $delimiter;

        return $folder;
    }

    /** @param  array<int, Folder>  $existing */
    private function fakeImap(array $existing, string $expectedPath): void
    {
        $client = Mockery::mock(Client::class);
        $client->shouldReceive('getFolders')->with(false)->andReturn(new FolderCollection($existing));
        $client->shouldReceive('createFolder')->once()->with($expectedPath, false)->andReturn($this->folder($expectedPath));
        $client->shouldReceive('disconnect')->andReturnSelf();

        $this->mock(ImapSyncService::class, fn (MockInterface $mock) => $mock->shouldReceive('connect')->andReturn($client));
    }

    public function test_it_creates_a_top_level_imap_folder_and_records_it_like_the_sync_would(): void
    {
        $account = $this->imapAccount();
        $this->fakeImap([$this->folder('INBOX'), $this->folder('Archive')], 'Flare');

        $folder = app(CreateMailFolder::class)->handle($account, '  Flare ');

        $this->assertSame('Flare', $folder->local_name);
        $this->assertSame('Flare', $folder->remote_path);
        $this->assertSame(1, MailFolder::where('mail_account_id', $account->id)->count());
    }

    public function test_it_puts_the_folder_under_inbox_on_servers_that_keep_folders_there(): void
    {
        $account = $this->imapAccount();
        $this->fakeImap([$this->folder('INBOX', '.'), $this->folder('INBOX.Sent', '.'), $this->folder('INBOX.Work', '.')], 'INBOX.Flare');

        $folder = app(CreateMailFolder::class)->handle($account, 'Flare');

        $this->assertSame('INBOX.Flare', $folder->local_name);
    }

    public function test_an_existing_folder_is_returned_without_asking_the_server(): void
    {
        $account = $this->imapAccount();
        $existing = MailFolder::create(['mail_account_id' => $account->id, 'local_name' => 'Flare', 'remote_path' => 'Flare']);
        $this->mock(ImapSyncService::class, fn (MockInterface $mock) => $mock->shouldNotReceive('connect'));

        $folder = app(CreateMailFolder::class)->handle($account, 'flare');

        $this->assertTrue($folder->is($existing));
    }

    public function test_it_creates_an_outlook_folder_through_graph(): void
    {
        $account = MailAccount::factory()->create([
            'user_id' => $this->user->id,
            'provider' => MailAccount::PROVIDER_OUTLOOK,
            'oauth_access_token' => 'token',
            'oauth_expires_at' => now()->addHour(),
        ]);

        Http::fake(['graph.microsoft.com/v1.0/me/mailFolders' => Http::response(['id' => 'graph-id-1', 'displayName' => 'Flare'], 201)]);

        $folder = app(CreateMailFolder::class)->handle($account, 'Flare');

        $this->assertSame('graph-id-1', $folder->remote_path);
        $this->assertSame('Flare', $folder->local_name);
        Http::assertSent(fn ($request) => $request['displayName'] === 'Flare');
    }

    public function test_it_refuses_names_that_cannot_be_folders(): void
    {
        $account = $this->imapAccount();

        foreach (['', 'a/b', 'Inbox', str_repeat('x', 101)] as $name) {
            try {
                app(CreateMailFolder::class)->handle($account, $name);
                $this->fail("Accepted '{$name}'.");
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_the_folder_form_creates_the_folder_and_opens_it(): void
    {
        $account = $this->imapAccount();
        $this->fakeImap([$this->folder('INBOX')], 'Flare');

        $this->actingAs($this->user)
            ->post(route('folders.store', $account), ['name' => 'Flare'])
            ->assertRedirect(route('inbox.index', ['account' => $account->id, 'folder' => 'Flare']));
    }

    public function test_the_folder_form_is_only_for_your_own_accounts(): void
    {
        $other = MailAccount::factory()->create(['user_id' => User::factory()->create()->id]);

        $this->actingAs($this->user)
            ->post(route('folders.store', $other), ['name' => 'Flare'])
            ->assertNotFound();
    }
}
