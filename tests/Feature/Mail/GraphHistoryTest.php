<?php

namespace Tests\Feature\Mail;

use App\Models\Email;
use App\Models\MailAccount;
use App\Models\MailFolder;
use App\Models\MailRule;
use App\Services\Mail\GraphMailSyncService;
use App\Services\Mail\OAuthTokenRefresher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

class GraphHistoryTest extends TestCase
{
    use RefreshDatabase;

    private const GRAPH = 'https://graph.microsoft.com/v1.0/me/mailFolders';

    private MailAccount $account;

    private GraphMailSyncService $service;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::preventStrayRequests();
        MailRule::forgetMemo();

        $refresher = Mockery::mock(OAuthTokenRefresher::class);
        $refresher->shouldReceive('freshAccessToken')->andReturn('graph-token');
        $this->service = new GraphMailSyncService($refresher);
        $this->account = MailAccount::factory()->outlook()->create();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        Mockery::close();
    }

    /**
     * A mailbox that pages the way Graph does: by the Prefer header, with
     * `$top` capping the whole result.
     *
     * @param  array<string, list<array<string, mixed>>>  $folders
     */
    private function mailbox(array $folders): void
    {
        Http::fake(function (Request $request) use ($folders) {
            $path = (string) parse_url(rawurldecode($request->url()), PHP_URL_PATH);
            parse_str((string) parse_url(rawurldecode($request->url()), PHP_URL_QUERY), $query);

            if (preg_match('#/mailFolders/([^/]+)/messages/delta$#', $path, $m)) {
                $size = preg_match('/maxpagesize=(\d+)/', $request->header('Prefer')[0] ?? '', $p) ? (int) $p[1] : 10;
                $all = isset($query['$top']) ? array_slice($folders[$m[1]], 0, (int) $query['$top']) : $folders[$m[1]];
                $from = (int) ($query['$skiptoken'] ?? $query['$deltatoken'] ?? 0);
                $next = min($from + $size, count($all));
                $link = self::GRAPH."/{$m[1]}/messages/delta?";

                return Http::response(['value' => array_slice($all, $from, $size)] + ($next < count($all)
                    ? ['@odata.nextLink' => $link.'$skiptoken='.$next]
                    : ['@odata.deltaLink' => $link.'$deltatoken='.$next]));
            }

            $known = ['inbox' => 'inbox-id', 'sentitems' => 'sent-id'];
            $name = basename($path);

            return match (true) {
                isset($known[$name], $folders[$known[$name]]) => Http::response(['id' => $known[$name], 'displayName' => $name]),
                $name === 'mailFolders' => Http::response(['value' => []]),
                default => Http::response([], 404),
            };
        });
    }

    /** @return list<array<string, mixed>> */
    private function messages(string $prefix, int $count, string $receivedAt = '2020-01-01T00:00:00Z'): array
    {
        return array_map(fn (int $i): array => [
            'id' => "{$prefix}-{$i}",
            'subject' => "Message {$i}",
            'from' => ['emailAddress' => ['address' => 'news@example.com', 'name' => 'News']],
            'receivedDateTime' => $receivedAt,
            'isRead' => false,
            'conversationId' => "{$prefix}-{$i}",
            'internetMessageId' => "<{$prefix}-{$i}@example.com>",
        ], range(1, $count));
    }

    private function stored(string $folder): int
    {
        return Email::where('mail_account_id', $this->account->id)->where('folder', $folder)->count();
    }

    public function test_the_whole_history_comes_in_and_not_only_the_newest_fifty(): void
    {
        $this->mailbox(['inbox-id' => $this->messages('in', 450), 'sent-id' => $this->messages('sent', 60)]);

        $this->service->sync($this->account);

        $this->assertSame(450, $this->stored('INBOX'));
        $this->assertSame(60, $this->stored('SENT'));
        $this->assertStringContainsString('deltatoken=', (string) MailFolder::where('local_name', 'INBOX')->value('delta_link'));
        Http::assertNotSent(fn (Request $request): bool => str_contains(rawurldecode($request->url()), '/delta') && str_contains(rawurldecode($request->url()), '$top'));
    }

    public function test_a_run_out_of_time_continues_in_the_next_one(): void
    {
        $this->mailbox(['inbox-id' => $this->messages('in', 450)]);
        $refresher = Mockery::mock(OAuthTokenRefresher::class);
        $refresher->shouldReceive('freshAccessToken')->andReturn('graph-token');
        $service = new class($refresher) extends GraphMailSyncService
        {
            protected const int HISTORY_SECONDS = 0;
        };

        $service->sync($this->account);
        $this->assertSame(200, $this->stored('INBOX'));

        $service->sync($this->account);
        $service->sync($this->account);
        $this->assertSame(450, $this->stored('INBOX'));
    }

    public function test_rules_leave_history_alone_and_act_on_mail_that_arrives_meanwhile(): void
    {
        MailRule::create(['user_id' => $this->account->user_id, 'position' => 1, 'field' => 'from', 'operator' => 'is', 'value' => 'news@example.com', 'action' => 'archive']);
        $this->mailbox(['inbox-id' => [
            ...$this->messages('new', 1, now()->addMinute()->toIso8601ZuluString()),
            ...$this->messages('old', 3),
        ]]);

        $this->service->sync($this->account);

        $this->assertSame(['new-1'], Email::where('is_archived', true)->pluck('uid')->all());
        $this->assertSame(4, $this->stored('INBOX'));
    }

    public function test_folders_that_stopped_early_are_listed_again_without_duplicates(): void
    {
        $this->mailbox(['inbox-id' => $this->messages('in', 60)]);
        MailFolder::create(['mail_account_id' => $this->account->id, 'local_name' => 'INBOX', 'remote_path' => 'inbox-id', 'delta_link' => self::GRAPH.'/inbox-id/messages/delta?$deltatoken=60']);
        $imap = MailFolder::create(['mail_account_id' => MailAccount::factory()->create()->id, 'local_name' => 'INBOX', 'remote_path' => 'INBOX', 'delta_link' => 'kept']);
        Email::factory()->create(['mail_account_id' => $this->account->id, 'folder' => 'INBOX', 'uid' => 'in-1']);

        (require database_path('migrations/2026_12_22_110000_restart_outlook_folder_sync.php'))->up();
        $this->service->sync($this->account);

        $this->assertSame(60, $this->stored('INBOX'));
        $this->assertSame('kept', $imap->fresh()->delta_link);
    }
}
