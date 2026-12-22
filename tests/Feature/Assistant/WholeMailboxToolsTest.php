<?php

namespace Tests\Feature\Assistant;

use App\Models\Email;
use App\Models\MailAccount;
use App\Models\MailFolder;
use App\Models\User;
use App\Services\Assistant\AssistantTools;
use App\Services\Assistant\ToolFailed;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WholeMailboxToolsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private MailAccount $account;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->user = User::factory()->create();
        $this->account = MailAccount::factory()->outlook()->create(['user_id' => $this->user->id]);
    }

    /** @param  array<string, mixed>  $with */
    private function mail(int $count, array $with = []): void
    {
        foreach (range(1, $count) as $i) {
            Email::factory()->create($with + [
                'mail_account_id' => $this->account->id,
                'folder' => 'INBOX',
                'subject' => "Message {$i}",
                'sent_at' => now()->startOfDay()->subDays($i),
                'is_read' => false,
                'is_archived' => false,
                'is_deleted' => false,
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function callTool(string $tool, array $input = []): array
    {
        return app(AssistantTools::class)->run($this->user, $tool, $input);
    }

    // --- search_mail ---------------------------------------------------------

    public function test_nothing_found_is_one_empty_page(): void
    {
        $this->assertSame(['total' => 0, 'shown' => 0, 'has_more' => false, 'results' => []], $this->callTool('search_mail'));
    }

    public function test_without_new_parameters_the_newest_twenty_come_back(): void
    {
        $this->mail(25);

        $found = $this->callTool('search_mail');

        $this->assertSame([25, 20], [$found['total'], $found['shown']]);
        $this->assertSame('Message 1', $found['results'][0]['subject']);
        $this->assertSame('Message 20', $found['results'][19]['subject']);
    }

    /** @return array<string, array{int, list<int>}> */
    public static function mailboxes(): array
    {
        return [
            'an exact multiple of the page size' => [6, [3, 3]],
            'a shorter last page' => [7, [3, 3, 1]],
            'less than a page' => [2, [2]],
        ];
    }

    /** @param  list<int>  $pages */
    #[DataProvider('mailboxes')]
    public function test_following_next_offset_shows_every_message_once(int $messages, array $pages): void
    {
        // The same moment for all, so only the id keeps the order steady.
        $this->mail($messages, ['sent_at' => now()]);

        $sizes = [];
        $seen = [];
        $offset = 0;

        do {
            $page = $this->callTool('search_mail', ['limit' => 3, 'offset' => $offset]);
            $sizes[] = $page['shown'];
            $seen = [...$seen, ...array_column($page['results'], 'email_id')];
            $this->assertSame($page['has_more'], array_key_exists('next_offset', $page));
            $offset = $page['next_offset'] ?? null;
        } while ($offset !== null);

        $this->assertSame($pages, $sizes);
        $this->assertSame(Email::orderByDesc('id')->pluck('id')->all(), $seen);
    }

    public function test_an_offset_past_the_end_and_a_limit_over_the_maximum(): void
    {
        $this->mail(55);

        $past = $this->callTool('search_mail', ['offset' => 55]);
        $this->assertSame([55, 0, false], [$past['total'], $past['shown'], $past['has_more']]);

        $page = $this->callTool('search_mail', ['limit' => 500]);
        $this->assertSame([50, 50], [$page['shown'], $page['next_offset']]);
    }

    public function test_dates_are_the_users_own_and_combine_with_other_filters(): void
    {
        config(['app.display_timezone' => 'Europe/Amsterdam']);

        // 23:30 UTC on 31 May is already 1 June in Amsterdam.
        foreach (['2026-05-31 21:30:00' => 'may', '2026-05-31 23:30:00' => 'june first', '2026-06-30 21:59:00' => 'june last', '2026-06-30 22:00:00' => 'july'] as $at => $subject) {
            $this->mail(1, ['sent_at' => $at, 'subject' => $subject]);
        }
        $this->mail(1, ['sent_at' => '2026-06-10 12:00:00', 'subject' => 'read', 'is_read' => true]);

        $subjects = fn (array $input): array => array_column($this->callTool('search_mail', $input)['results'], 'subject');

        $this->assertSame(['june last', 'read', 'june first'], $subjects(['after' => '2026-06-01', 'before' => '2026-07-01']));
        $this->assertSame(['june first', 'june last'], $subjects(['after' => '2026-06-01', 'before' => '2026-07-01', 'unread_only' => true, 'sort' => 'oldest']));
        $this->assertSame(['july', 'june last'], $subjects(['after' => '2026-06-30T21:00:00Z']));
        $this->assertSame(['may'], $subjects(['before' => '2026-06-01']));
    }

    /** @return array<string, array{string, array<string, mixed>}> */
    public static function mistakes(): array
    {
        return [
            'words for a date' => ['search_mail', ['after' => 'last week']],
            'a day that does not exist' => ['search_mail', ['before' => '2026-02-30']],
            'an hour that does not exist' => ['search_mail', ['before' => '2026-02-01T25:00']],
            'an unknown order' => ['search_mail', ['sort' => 'largest']],
            'an unknown grouping' => ['count_by_sender', ['group_by' => 'name']],
        ];
    }

    /** @param  array<string, mixed>  $input */
    #[DataProvider('mistakes')]
    public function test_a_filter_that_makes_no_sense_is_refused_and_not_ignored(string $tool, array $input): void
    {
        $this->expectException(ToolFailed::class);

        $this->callTool($tool, $input);
    }

    // --- count_by_sender -----------------------------------------------------

    private function fixtureMailbox(): void
    {
        $this->mail(5, ['from_address' => 'news@shop.example', 'from_name' => 'Shop']);
        $this->mail(2, ['from_address' => 'News@Shop.example', 'from_name' => 'Shop', 'is_read' => true]);
        $this->mail(3, ['from_address' => 'orders@shop.example', 'from_name' => 'Orders', 'is_archived' => true]);
        $this->mail(4, ['from_address' => 'bank@bank.example', 'from_name' => 'Bank', 'folder' => 'INBOX/Bank']);
        $this->mail(2, ['from_address' => 'anna@home.example', 'from_name' => 'Anna', 'sent_at' => '2020-01-15 12:00:00']);
        $this->mail(9, ['from_address' => 'spam@trash.example', 'folder' => 'TRASH']);
        $this->mail(9, ['from_address' => 'gone@gone.example', 'is_deleted' => true]);
        $this->mail(9, ['from_address' => 'other@other.example', 'mail_account_id' => MailAccount::factory()->create()->id]);
    }

    public function test_senders_are_counted_largest_first(): void
    {
        $this->fixtureMailbox();

        $counted = $this->callTool('count_by_sender');

        $this->assertSame([16, 4, 4, false], [$counted['total_messages'], $counted['total_senders'], $counted['shown'], $counted['has_more']]);
        $this->assertSame(['address' => 'news@shop.example', 'domain' => 'shop.example', 'name' => 'Shop', 'messages' => 7, 'unread' => 5], $counted['results'][0]);
        $this->assertSame(['news@shop.example', 'bank@bank.example', 'orders@shop.example', 'anna@home.example'], array_column($counted['results'], 'address'));
    }

    public function test_domains_add_up_their_addresses(): void
    {
        $this->fixtureMailbox();

        $counted = $this->callTool('count_by_sender', ['group_by' => 'domain']);

        $this->assertSame(3, $counted['total_domains']);
        $this->assertSame([
            ['domain' => 'shop.example', 'addresses' => 2, 'messages' => 10, 'unread' => 8],
            ['domain' => 'bank.example', 'addresses' => 1, 'messages' => 4, 'unread' => 4],
            ['domain' => 'home.example', 'addresses' => 1, 'messages' => 2, 'unread' => 2],
        ], $counted['results']);
    }

    public function test_sender_counts_take_the_same_filters_as_the_search(): void
    {
        $this->fixtureMailbox();

        foreach ([
            ['folder' => 'INBOX', 'include_archived' => false],
            ['folder' => 'TRASH'],
            ['unread_only' => true, 'account_id' => $this->account->id],
            ['before' => '2021-01-01'],
            ['after' => '2021-01-01', 'folder' => 'INBOX'],
        ] as $filters) {
            $counted = $this->callTool('count_by_sender', $filters);

            $this->assertGreaterThan(0, $counted['total_messages']);
            $this->assertSame($this->callTool('search_mail', $filters)['total'], $counted['total_messages'], json_encode($filters));
            $this->assertSame($counted['total_messages'], array_sum(array_column($counted['results'], 'messages')));
        }
    }

    public function test_senders_come_in_pages(): void
    {
        $this->fixtureMailbox();

        $first = $this->callTool('count_by_sender', ['limit' => 2]);
        $last = $this->callTool('count_by_sender', ['limit' => 2, 'offset' => $first['next_offset']]);

        $this->assertTrue($first['has_more']);
        $this->assertFalse($last['has_more']);
        $this->assertSame(['orders@shop.example', 'anna@home.example'], array_column($last['results'], 'address'));
        $this->assertSame([], $this->callTool('count_by_sender', ['folder' => 'Nope'])['results']);
    }

    // --- a folder that is still coming in ------------------------------------

    public function test_a_half_imported_folder_says_so(): void
    {
        $this->mail(3, ['from_address' => 'news@shop.example']);
        $inbox = MailFolder::create(['mail_account_id' => $this->account->id, 'local_name' => 'INBOX', 'remote_path' => 'inbox-id', 'delta_link' => 'https://graph.test/delta?$skiptoken=2']);
        $rule = ['field' => 'from', 'operator' => 'domain', 'value' => 'shop.example', 'action' => 'star', 'apply_to_existing_mail' => true];

        $this->assertSame([['name' => 'INBOX', 'messages' => 3, 'unread' => 3, 'importing' => true]], $this->callTool('list_folders')[0]['folders']);
        $this->assertStringContainsString('still importing', $this->callTool('create_rule', $rule)['existing_mail']['note']);

        $inbox->update(['delta_link' => 'https://graph.test/delta?$deltatoken=3']);

        $this->assertSame([['name' => 'INBOX', 'messages' => 3, 'unread' => 3]], $this->callTool('list_folders')[0]['folders']);
        $this->assertArrayNotHasKey('note', $this->callTool('create_rule', ['value' => 'news'] + ['operator' => 'contains'] + $rule)['existing_mail']);
    }
}
