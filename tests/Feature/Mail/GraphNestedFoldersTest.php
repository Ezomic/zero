<?php

namespace Tests\Feature\Mail;

use App\Models\Email;
use App\Models\MailAccount;
use App\Models\MailFolder;
use App\Services\Mail\GraphMailSyncService;
use App\Services\Mail\OAuthTokenRefresher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

class GraphNestedFoldersTest extends TestCase
{
    use RefreshDatabase;

    private const GRAPH = 'https://graph.microsoft.com/v1.0/me/mailFolders';

    private const KNOWN = ['inbox' => 'inbox-id', 'deleteditems' => 'trash-id', 'archive' => 'archive-id', 'conversationhistory' => 'history-id'];

    private MailAccount $account;

    private GraphMailSyncService $service;

    /** @var array<string, list<array{string, string}>> parent id => [id, name] */
    private array $tree = [];

    private ?string $failing = null;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();

        $refresher = Mockery::mock(OAuthTokenRefresher::class);
        $refresher->shouldReceive('freshAccessToken')->andReturn('graph-token');
        $this->service = new GraphMailSyncService($refresher);
        $this->account = MailAccount::factory()->outlook()->create();

        $this->tree = [
            '' => [['inbox-id', 'Postvak IN'], ['trash-id', 'Verwijderde items'], ['archive-id', 'Archive'], ['history-id', 'Gesprekgeschiedenis'], ['top-id', 'Huis']],
            'inbox-id' => [['huis-id', 'Huis'], ['hosting-id', 'Hosting / Ontwikkeling']],
            'hosting-id' => [['spatie-id', 'Spatie']],
            'trash-id' => [['gone-id', 'Oud']],
            'history-id' => [['chat-id', 'Teamchat']],
        ];

        // One folder per page, so every listing has to follow its next link.
        // Each folder holds one message, which only a first listing reports.
        Http::fake(function (Request $request) {
            $url = rawurldecode($request->url());
            $path = (string) parse_url($url, PHP_URL_PATH);
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

            if (preg_match('#/mailFolders/([^/]+)/messages/delta$#', $path, $m)) {
                return Http::response([
                    'value' => isset($query['$deltatoken']) ? [] : [['id' => "msg-{$m[1]}", 'subject' => $m[1], 'conversationId' => $m[1], 'receivedDateTime' => '2020-01-01T00:00:00Z']],
                    '@odata.deltaLink' => self::GRAPH."/{$m[1]}/messages/delta?\$deltatoken=1",
                ]);
            }

            if (preg_match('#/mailFolders(?:/([^/]+)/childFolders)?$#', $path, $m)) {
                $all = $this->tree[$m[1] ?? ''] ?? [];
                $at = (int) ($query['$skip'] ?? 0);
                [$id, $name] = $all[$at];

                return Http::response(
                    ['value' => [['id' => $id, 'displayName' => $name, 'childFolderCount' => count($this->tree[$id] ?? [])]]]
                    + (isset($all[$at + 1]) ? ['@odata.nextLink' => strtok($url, '?').'?$skip='.($at + 1)] : [])
                );
            }

            if (basename($path) === $this->failing) {
                return Http::response([], 503);
            }

            $id = self::KNOWN[basename($path)] ?? null;

            return $id === null ? Http::response([], 404) : Http::response(['id' => $id, 'displayName' => basename($path)]);
        });
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        Mockery::close();
    }

    /** @return array<string, string> uid => folder */
    private function filed(): array
    {
        return Email::where('mail_account_id', $this->account->id)->orderBy('uid')->pluck('folder', 'uid')->all();
    }

    public function test_nested_folders_and_the_archive_come_in(): void
    {
        $this->service->sync($this->account);

        // Not in here: the deleted folder in the trash, and Teams' chat history.
        $this->assertSame([
            'msg-archive-id' => 'Archive',
            'msg-hosting-id' => "INBOX/Hosting \u{2215} Ontwikkeling",
            'msg-huis-id' => 'INBOX/Huis',
            'msg-inbox-id' => 'INBOX',
            'msg-spatie-id' => "INBOX/Hosting \u{2215} Ontwikkeling/Spatie",
            'msg-top-id' => 'Huis',
            'msg-trash-id' => 'TRASH',
        ], $this->filed());
    }

    public function test_a_renamed_folder_takes_its_mail_along(): void
    {
        $this->service->sync($this->account);
        $this->tree['inbox-id'][1][1] = 'Servers';

        $this->service->sync($this->account);

        $filed = $this->filed();
        $this->assertSame('INBOX/Servers', $filed['msg-hosting-id']);
        $this->assertSame('INBOX/Servers/Spatie', $filed['msg-spatie-id']);
        $this->assertSame('INBOX/Huis', $filed['msg-huis-id']);
        $this->assertCount(7, $filed);
        $this->assertSame(1, MailFolder::where('remote_path', 'hosting-id')->count());
    }

    public function test_a_failed_lookup_stops_the_sync_and_renames_nothing(): void
    {
        $this->service->sync($this->account);
        $before = $this->filed();
        $this->failing = 'inbox';

        try {
            $this->service->sync($this->account);
            $this->fail('The sync should have stopped.');
        } catch (\RuntimeException) {
            $this->assertSame('error', $this->account->fresh()->sync_status);
        }

        $this->assertSame($before, $this->filed());
    }

    public function test_the_sidebar_lists_them_by_name_and_level(): void
    {
        $this->service->sync($this->account);

        $html = (string) $this->actingAs($this->account->user)->get(route('inbox.index', ['account' => $this->account->id]))->assertOk()->getContent();

        preg_match_all('/class="folder-item depth-(\d)[^>]*>.*?<span class="n">([^<]+)</s', $html, $m, PREG_SET_ORDER);
        $this->assertSame(
            ['0 Archive', "0 Hosting \u{2215} Ontwikkeling", '1 Spatie', '0 Huis', '0 Huis'],
            array_map(fn (array $row): string => "{$row[1]} {$row[2]}", $m),
        );
    }

    public function test_mail_in_a_nested_folder_can_be_listed(): void
    {
        $this->service->sync($this->account);

        $this->actingAs($this->account->user)
            ->get(route('inbox.index', ['account' => $this->account->id, 'folder' => "INBOX/Hosting \u{2215} Ontwikkeling/Spatie"]))
            ->assertOk()
            ->assertSee('spatie-id');
    }
}
