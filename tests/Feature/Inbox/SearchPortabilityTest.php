<?php

namespace Tests\Feature\Inbox;

use App\Actions\Mail\BuildScopedEmailQuery;
use App\Models\Email;
use App\Models\MailAccount;
use App\Models\User;
use App\Support\MailScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Search must answer the same on SQLite (emails_fts) and PostgreSQL (the
 * generated search_vector column), so this suite runs unchanged on both
 * (ZERO-149). Each case is a query and the subjects it should find among a
 * fixed mailbox of Dutch and English mail.
 */
class SearchPortabilityTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $account = MailAccount::factory()->create(['user_id' => $this->user->id]);

        foreach ($this->mailbox() as [$subject, $from, $body]) {
            Email::factory()->create([
                'mail_account_id' => $account->id,
                'folder' => 'INBOX',
                'subject' => $subject,
                'from_address' => $from,
                'body_text' => $body,
            ]);
        }
    }

    /** @return list<array{0: string, 1: string, 2: string}> */
    private function mailbox(): array
    {
        return [
            ['Quarterly invoice attached', 'billing@acme.example', 'Please find the invoice for Q3 attached.'],
            ['Uw overschrijving is verwerkt', 'noreply@bunq.com', 'Er is 25 euro naar je spaarrekening overgemaakt.'],
            ['Café opening on Friday', 'events@example.org', 'Join us for coffee and cake.'],
            ['Afspraak bij de tandarts', 'praktijk@tandarts.example', 'Uw afspraak is op dinsdag om 09:30.'],
            ['Lunch plans', 'sam@example.com', 'Shall we try the new Thai place?'],
            ['Re: Été plans', 'Marie.Dubois@Example.FR', 'We could go to the coast in August.'],
        ];
    }

    /** @return list<string> */
    private function search(string $query): array
    {
        return app(BuildScopedEmailQuery::class)
            ->handle($this->user, new MailScope(query: $query))
            ->orderBy('subject')
            ->pluck('subject')
            ->all();
    }

    /** @return array<string, array{0: string, 1: list<string>}> */
    public static function cases(): array
    {
        return [
            'an exact English word in the subject' => ['invoice', ['Quarterly invoice attached']],
            'an exact Dutch word in the subject' => ['overschrijving', ['Uw overschrijving is verwerkt']],
            'the start of a word' => ['overschr', ['Uw overschrijving is verwerkt']],
            'the start of a Dutch word in the body' => ['spaarrek', ['Uw overschrijving is verwerkt']],
            'not the middle of a word' => ['voice', []],
            'upper case finds lower case' => ['INVOICE', ['Quarterly invoice attached']],
            'lower case finds mixed case' => ['dubois', ['Re: Été plans']],
            'one part of the sender address' => ['bunq', ['Uw overschrijving is verwerkt']],
            'the whole sender address' => ['noreply@bunq.com', ['Uw overschrijving is verwerkt']],
            'a domain' => ['tandarts.example', ['Afspraak bij de tandarts']],
            'a word in the body' => ['coffee', ['Café opening on Friday']],
            'every term is required' => ['afspraak dinsdag', ['Afspraak bij de tandarts']],
            'one missing term means no match' => ['afspraak woensdag', []],
            'terms in any order' => ['dinsdag afspraak', ['Afspraak bij de tandarts']],
            'without the accent' => ['cafe', ['Café opening on Friday']],
            'with an accent the text does not have' => ['éte', ['Re: Été plans']],
            'with the accent' => ['café', ['Café opening on Friday']],
            'a word shared by two messages' => ['plans', ['Lunch plans', 'Re: Été plans']],
            'a number' => ['25', ['Uw overschrijving is verwerkt']],
            'a word nobody used' => ['zeppelin', []],
        ];
    }

    /** @param list<string> $expected */
    #[DataProvider('cases')]
    public function test_search_finds_the_same_mail_on_every_driver(string $query, array $expected): void
    {
        $this->assertSame($expected, $this->search($query));
    }

    public function test_a_query_with_no_words_in_it_still_searches_without_an_error(): void
    {
        $this->assertSame([], $this->search('"*:&|!()'));
    }

    public function test_tsquery_syntax_in_the_query_is_searched_for_as_words(): void
    {
        $this->assertSame(['Afspraak bij de tandarts'], $this->search("!afspraak& tandarts:*'"));
    }
}
