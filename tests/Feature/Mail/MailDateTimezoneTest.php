<?php

namespace Tests\Feature\Mail;

use App\Models\Email;
use App\Models\MailAccount;
use App\Models\User;
use App\Services\Mail\ImapClientFactory;
use App\Services\Mail\ImapSyncService;
use App\Services\Mail\OAuthTokenRefresher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;
use Webklex\PHPIMAP\Address;
use Webklex\PHPIMAP\Config;
use Webklex\PHPIMAP\Folder;
use Webklex\PHPIMAP\Header;
use Webklex\PHPIMAP\Message;
use Webklex\PHPIMAP\Support\FlagCollection;

class TestableImapSyncServiceForDates extends ImapSyncService
{
    public function callMessageDate(Message $message): ?string
    {
        return $this->messageDate($message)?->toIso8601String();
    }

    public function callStoreMessage(MailAccount $account, Folder $folder, Message $message): int
    {
        return $this->storeMessage($account, $folder, 'INBOX', $message, broadcastNew: false);
    }
}

class MailDateTimezoneTest extends TestCase
{
    use RefreshDatabase;

    private TestableImapSyncServiceForDates $service;

    private User $user;

    private MailAccount $account;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config(['app.display_timezone' => 'Europe/Amsterdam']);

        $this->service = new TestableImapSyncServiceForDates(new ImapClientFactory(Mockery::mock(OAuthTokenRefresher::class)));
        $this->user = User::factory()->create();
        $this->account = MailAccount::factory()->create(['user_id' => $this->user->id]);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        Mockery::close();
    }

    private function message(int $uid, string $date, string $subject = 'Subject'): Message
    {
        $header = new Header("Date: {$date}\r\n", Config::make());

        $message = Mockery::mock(Message::class);
        $message->shouldReceive('getHeader')->andReturn($header);
        $message->shouldReceive('getDate')->andReturn($header->get('date'));
        $message->shouldReceive('getUid')->andReturn($uid);
        $message->shouldReceive('getFlags')->andReturn(new FlagCollection([]));
        $message->shouldReceive('getMessageId')->andReturn(null);
        $message->shouldReceive('getInReplyTo')->andReturn(null);
        $message->shouldReceive('getReferences')->andReturn(null);
        $message->shouldReceive('getFrom')->andReturn([new Address((object) ['mail' => 'sender@example.com', 'personal' => 'Sender'])]);
        $message->shouldReceive('getTo')->andReturn(null);
        $message->shouldReceive('getCc')->andReturn(null);
        $message->shouldReceive('getSubject')->andReturn(new class($subject)
        {
            public function __construct(private string $subject) {}

            public function toString(): string
            {
                return $this->subject;
            }
        });

        return $message;
    }

    private function inboxFolder(): Folder
    {
        $folder = Mockery::mock(Folder::class);
        $folder->full_name = 'INBOX';
        $folder->path = 'INBOX';

        return $folder;
    }

    public function test_a_pacific_date_header_is_normalised_to_utc(): void
    {
        $date = $this->service->callMessageDate($this->message(1, 'Sun, 06 Dec 2026 08:29:16 -0800'));

        $this->assertSame('2026-12-06T16:29:16+00:00', $date);
    }

    public function test_a_dutch_date_header_is_normalised_to_utc(): void
    {
        $date = $this->service->callMessageDate($this->message(1, 'Sun, 06 Dec 2026 17:29:16 +0100'));

        $this->assertSame('2026-12-06T16:29:16+00:00', $date);
    }

    public function test_sent_at_is_persisted_as_utc_wall_clock(): void
    {
        $this->service->callStoreMessage($this->account, $this->inboxFolder(), $this->message(11166, 'Sun, 06 Dec 2026 08:29:16 -0800'));

        $this->assertSame('2026-12-06 16:29:16', DB::table('emails')->where('uid', '11166')->value('sent_at'));
    }

    public function test_inbox_orders_a_pacific_mail_by_its_real_instant(): void
    {
        $folder = $this->inboxFolder();
        $this->service->callStoreMessage($this->account, $folder, $this->message(1, 'Sun, 06 Dec 2026 12:00:00 +0000', 'Noon UTC'));
        $this->service->callStoreMessage($this->account, $folder, $this->message(2, 'Sun, 06 Dec 2026 08:29:16 -0800', 'From California'));
        $this->service->callStoreMessage($this->account, $folder, $this->message(3, 'Sun, 06 Dec 2026 17:00:00 +0000', 'Five UTC'));

        $this->actingAs($this->user)
            ->get(route('inbox.index'))
            ->assertOk()
            ->assertSeeInOrder(['Five UTC', 'From California', 'Noon UTC']);
    }

    public function test_the_inbox_row_shows_sent_at_in_amsterdam_time(): void
    {
        Email::factory()->create([
            'mail_account_id' => $this->account->id,
            'subject' => 'Timed',
            'sent_at' => '2026-12-06 16:29:16',
        ]);

        $this->actingAs($this->user)
            ->get(route('inbox.index'))
            ->assertOk()
            ->assertSee('Dec 6, 5:29 PM')
            ->assertDontSee('Dec 6, 4:29 PM');
    }

    public function test_the_reading_pane_shows_sent_at_in_amsterdam_time(): void
    {
        $email = Email::factory()->create([
            'mail_account_id' => $this->account->id,
            'sent_at' => '2026-07-01 10:00:00',
            'is_read' => true,
        ]);

        $this->actingAs($this->user)
            ->get(route('inbox.panel', $email))
            ->assertOk()
            ->assertSee('Jul 1, 2026 12:00 PM');
    }

    public function test_a_typed_snooze_time_is_read_in_amsterdam_and_stored_in_utc(): void
    {
        $this->travelTo('2026-12-06 10:00:00');

        $email = Email::factory()->create([
            'mail_account_id' => $this->account->id,
            'body_text' => 'Body',
        ]);

        $this->actingAs($this->user)
            ->post(route('inbox.snooze', $email), ['until' => '2026-12-07T09:00'])
            ->assertRedirect();

        $this->assertSame('2026-12-07 08:00:00', DB::table('emails')->where('id', $email->id)->value('snoozed_until'));
    }
}
