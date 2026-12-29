<?php

namespace Tests\Feature\Mail;

use App\Models\MailAccount;
use App\Models\User;
use App\Services\Mail\ImapClientFactory;
use App\Services\Mail\InboxListener;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;
use Webklex\PHPIMAP\Client;
use Webklex\PHPIMAP\Connection\Protocols\ImapProtocol;
use Webklex\PHPIMAP\Connection\Protocols\Response;

class InboxListenerTest extends TestCase
{
    use RefreshDatabase;

    private MailAccount $account;

    private int $changes = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->account = MailAccount::factory()->create(['user_id' => User::factory()->create()->id]);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        Mockery::close();
    }

    /** A session in which the server says $says and then hangs up. */
    private function serverSession(string $says, int $uidNext = 10): Client
    {
        [$ours, $theirs] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        fwrite($theirs, $says);
        fclose($theirs);

        $examined = Mockery::mock(Response::class);
        $examined->shouldReceive('validatedData')->andReturn(['exists' => 5, 'uidnext' => $uidNext]);

        $connection = Mockery::mock(ImapProtocol::class);
        $connection->shouldReceive('examineFolder')->with('INBOX')->andReturn($examined);
        $connection->shouldReceive('idle')->once();
        $connection->shouldReceive('getStream')->andReturn($ours);

        $client = Mockery::mock(Client::class);
        $client->shouldReceive('connect')->once();
        $client->shouldReceive('getConnection')->andReturn($connection);

        return $client;
    }

    /** Runs the sessions in turn; the account is deactivated during the last. */
    private function listen(Client ...$sessions): void
    {
        $factory = Mockery::mock(ImapClientFactory::class);
        $factory->shouldReceive('make')->times(count($sessions))->andReturnUsing(function () use (&$sessions): Client {
            $session = array_shift($sessions);

            if ($sessions === []) {
                $this->account->update(['is_active' => false]);
            }

            return $session;
        });

        (new InboxListener($factory))->listen($this->account, function (): void {
            $this->changes++;
        });
    }

    public function test_new_removed_and_changed_messages_are_reported(): void
    {
        $this->listen($this->serverSession("* 6 EXISTS\r\n* 2 EXPUNGE\r\n* 3 FETCH (FLAGS (\\Seen))\r\n"));

        $this->assertSame(3, $this->changes);
    }

    public function test_keep_alive_lines_are_not_changes(): void
    {
        $this->listen($this->serverSession("* OK Still here\r\n* 0 RECENT\r\n* BYE timeout\r\n* 6 EXISTS\r\n"));

        $this->assertSame(0, $this->changes);
    }

    public function test_mail_that_arrived_between_two_sessions_is_reported(): void
    {
        $this->listen($this->serverSession('', uidNext: 10), $this->serverSession('', uidNext: 11));

        $this->assertSame(1, $this->changes);
    }

    public function test_a_new_session_without_new_mail_reports_nothing(): void
    {
        $this->listen($this->serverSession(''), $this->serverSession(''));

        $this->assertSame(0, $this->changes);
    }
}
