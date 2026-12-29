<?php

namespace App\Actions\Mail;

use App\Models\Email;
use App\Models\User;
use App\Support\MailScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * The one definition of "which of this user's mail matches this scope".
 *
 * It was previously inline in InboxController::listData(), which was fine
 * while the inbox was the only caller. A saved view's unread count is a second
 * caller, and a count computed from its own copy of the filters is a count
 * that drifts away from the list it labels (ZERO-120).
 */
class BuildScopedEmailQuery
{
    /**
     * @return Builder<Email>
     */
    public function handle(User $user, MailScope $scope): Builder
    {
        $base = Email::query()
            ->whereIn('mail_account_id', $user->mailAccounts()->select('id'))
            ->where('is_deleted', false);

        if (! $scope->everywhere) {
            // A conversation put off until later is out of every list except
            // the Snoozed view, which asks for it by name (ZERO-114). A search
            // of all mail does find it: it is looking for it by name too.
            $base->notSnoozed();
        }

        if ($scope->everywhere) {
            // Every folder and archived mail, except what was thrown away or
            // is spam. Those can still be searched from the folder itself.
            $base->where('folder', '!=', 'TRASH');
            $this->withoutSpam($base);
        } elseif ($scope->starred) {
            // Starred cuts across folders the way archived does, so it does
            // not narrow to one (ZERO-113).
            $base->where('is_starred', true);
        } elseif ($scope->label) {
            // Across folders too: rules file most mail out of the inbox, and
            // a question filed under Work still needs its reply.
            $base->labelled($scope->label)
                ->where('is_archived', false)
                ->whereNotIn('folder', MailScope::NOT_UNREAD_FOLDERS);
        } elseif ($scope->unread) {
            // Every folder a rule can file into counts, but not the user's own
            // mail or spam (see MailScope::countsTowardUnread()).
            $base->where('is_read', false)
                ->where('is_archived', false)
                ->whereNotIn('folder', MailScope::NOT_UNREAD_FOLDERS);
            $this->withoutSpam($base);
        } elseif ($scope->archived) {
            $base->where('is_archived', true);
        } else {
            $base->where('folder', $scope->folder)->where('is_archived', false);
        }

        if ($scope->accountId) {
            // Deliberately not checked against the user's accounts first: the
            // whereIn above already contains it, so a saved view naming an
            // account that has since been deleted returns nothing rather than
            // quietly widening to every account.
            $base->where('mail_account_id', $scope->accountId);
        }

        if ($scope->query) {
            $this->applySearch($base, $scope->query);
        }

        return $base;
    }

    /** @param  Builder<Email>  $base */
    protected function withoutSpam(Builder $base): void
    {
        $base->whereNot(function (Builder $query): void {
            foreach (MailScope::SPAM_FOLDER_NAMES as $name) {
                // Case-insensitive on every driver: LIKE on SQLite,
                // ILIKE on PostgreSQL, whose LIKE is case-sensitive.
                $query->orWhereLike('folder', $name, caseSensitive: false)
                    ->orWhereLike('folder', "%/{$name}", caseSensitive: false);
            }
        });
    }

    /**
     * The same question on both drivers: every whitespace-separated term must
     * appear, as a word or the start of one, in the subject, the sender's name
     * or address, the body or, on mail the user sent, the recipients, regardless of case or accents. SQLite answers it from emails_fts,
     * PostgreSQL from the generated emails.search_vector column (ZERO-149).
     * Either falls back to a case-insensitive substring match when the index
     * cannot take the query.
     *
     * @param  Builder<Email>  $base
     */
    public function applySearch(Builder $base, string $q): void
    {
        $driver = $base->getModel()->getConnection()->getDriverName();

        if ($driver === 'pgsql') {
            $tsQuery = $this->toTsQuery($q);

            if ($tsQuery !== '') {
                $base->whereRaw("emails.search_vector @@ to_tsquery('zero_search', ?)", [$tsQuery]);

                return;
            }
        }

        $match = $driver === 'sqlite' ? $this->toFtsQuery($q) : '';

        if ($match !== '' && $this->ftsIsUsable($match)) {
            $base->whereIn('id', function (QueryBuilder $query) use ($match): void {
                $query->select('rowid')
                    ->from('emails_fts')
                    ->whereRaw('emails_fts MATCH ?', [$match]);
            });

            return;
        }

        $base->where(function (Builder $query) use ($q): void {
            $query->whereLike('subject', "%{$q}%", caseSensitive: false)
                ->orWhereLike('from_address', "%{$q}%", caseSensitive: false)
                ->orWhereLike('from_name', "%{$q}%", caseSensitive: false)
                ->orWhere(fn (Builder $sent) => $sent
                    ->whereIn('folder', ['SENT', 'DRAFTS'])
                    ->where(fn (Builder $to) => $to
                        ->whereLike('to_addresses', "%{$q}%", caseSensitive: false)
                        ->orWhereLike('cc_addresses', "%{$q}%", caseSensitive: false)))
                ->orWhereLike('body_text', "%{$q}%", caseSensitive: false);
        });
    }

    /**
     * A missing emails_fts table or a MATCH expression FTS5 rejects used to
     * surface when the id list was resolved, which is what selected the LIKE
     * fallback. As a subquery it would instead blow up the whole page, so ask
     * the question up front. LIMIT 1 keeps it cheap regardless of hit count.
     */
    protected function ftsIsUsable(string $match): bool
    {
        try {
            DB::table('emails_fts')
                ->select('rowid')
                ->whereRaw('emails_fts MATCH ?', [$match])
                ->limit(1)
                ->exists();

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    protected function toFtsQuery(string $q): string
    {
        $terms = preg_split('/\s+/', trim($q), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $terms = array_map(
            fn ($term) => '"'.str_replace('"', '""', $term).'"*',
            $terms
        );

        return implode(' AND ', $terms);
    }

    /**
     * The PostgreSQL twin of toFtsQuery(). FTS5 splits text into words at
     * anything that is not a letter or a digit, and the search_vector column
     * strips punctuation for the same reason (an address is three words:
     * "noreply bunq com"). A term is split the same way here, its words must
     * follow each other, and the last one may be the start of a longer word,
     * which is what FTS5 makes of "noreply@bunq"*. Every term is required.
     *
     * Only letters and digits reach the quotes, so nothing in the input can
     * become tsquery syntax. Lowercasing and unaccenting are left to the
     * zero_search configuration, which does the same to the indexed text.
     */
    protected function toTsQuery(string $q): string
    {
        $terms = preg_split('/\s+/u', trim($q), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $parts = [];

        foreach ($terms as $term) {
            $words = preg_split('/[^\p{L}\p{N}]+/u', $term, -1, PREG_SPLIT_NO_EMPTY) ?: [];

            if ($words === []) {
                continue;
            }

            $quoted = array_map(fn (string $word): string => "'{$word}'", $words);
            $quoted[array_key_last($quoted)] .= ':*';

            $parts[] = count($quoted) > 1 ? '('.implode(' <-> ', $quoted).')' : $quoted[0];
        }

        return implode(' & ', $parts);
    }
}
