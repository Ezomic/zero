<?php

namespace App\Support;

use App\Models\SavedSearch;
use Illuminate\Http\Request;

/**
 * What the inbox is currently showing: which account, which folder, whether
 * it is the archived or starred cut, and what was searched for.
 *
 * Saving a search means saving one of these, and reopening it means handing
 * the same one back to the same query builder, so a saved view cannot show
 * something the live inbox would not (ZERO-120).
 */
final class MailScope
{
    /** Folders holding the user's own mail, which never arrives unread. */
    public const NOT_UNREAD_FOLDERS = ['SENT', 'DRAFTS', 'TRASH'];

    /**
     * Spam syncs as an ordinary custom folder under whatever name the provider
     * gives it, so it is recognised by its last path segment, case-insensitively.
     */
    public const SPAM_FOLDER_NAMES = ['spam', 'junk', 'junk e-mail', 'junk email', 'bulk mail', 'ongewenste e-mail'];

    /** Values of the `in` parameter: search all mail, or only this list. */
    public const IN_ALL = 'all';

    public const IN_HERE = 'here';

    public static function countsTowardUnread(string $folder): bool
    {
        if (in_array($folder, self::NOT_UNREAD_FOLDERS, true)) {
            return false;
        }

        $leaf = strtolower(trim((string) strrchr('/'.$folder, '/'), '/'));

        return ! in_array($leaf, self::SPAM_FOLDER_NAMES, true);
    }

    public function __construct(
        public readonly ?int $accountId = null,
        public readonly string $folder = 'INBOX',
        public readonly bool $archived = false,
        public readonly bool $starred = false,
        public readonly ?string $query = null,
        public readonly bool $unread = false,
        public readonly ?MailLabel $label = null,
        /**
         * Search every folder and archived mail instead of the list the user
         * is in. The other fields then only say where the search was started,
         * so the page can offer to narrow it to that list.
         */
        public readonly bool $everywhere = false,
    ) {}

    /** A search covers all mail unless it asks for the current list. */
    public static function searchesEverywhere(Request $request): bool
    {
        return $request->filled('q') && $request->string('in')->toString() !== self::IN_HERE;
    }

    /**
     * @param  array<int, string>  $availableFolders
     */
    public static function fromRequest(Request $request, array $availableFolders): self
    {
        $folder = $request->string('folder')->toString();

        return new self(
            accountId: $request->filled('account') ? $request->integer('account') : null,
            // An unknown folder falls back rather than filtering on a name
            // nothing carries, which is what lets a saved view survive the
            // folder it named being removed.
            folder: in_array($folder, $availableFolders, true) ? $folder : 'INBOX',
            archived: $request->boolean('archived'),
            starred: $request->boolean('starred'),
            query: $request->string('q')->toString() ?: null,
            unread: $request->boolean('unread'),
            label: self::labelFrom($request),
            everywhere: self::searchesEverywhere($request),
        );
    }

    public static function fromSavedSearch(SavedSearch $search): self
    {
        return new self(
            accountId: $search->mail_account_id,
            folder: $search->folder ?: 'INBOX',
            archived: $search->archived,
            starred: $search->starred,
            query: $search->query,
            label: $search->label,
            // Saved without a list means saved from a search of all mail.
            everywhere: $search->folder === null && ! $search->archived && ! $search->starred && $search->label === null,
        );
    }

    /** An unknown label is ignored, like an unknown folder. */
    public static function labelFrom(Request $request): ?MailLabel
    {
        return MailLabel::tryFrom($request->string('label')->toString());
    }

    /**
     * Whether the inbox is currently showing exactly this scope.
     *
     * Paging and the opened conversation are ignored: page two of a saved
     * view is still that saved view, and so is the same list with a thread
     * open beside it.
     */
    public function matchesRequest(Request $request): bool
    {
        $everywhere = self::searchesEverywhere($request);

        // Where a search of all mail was started does not change its results.
        $current = collect($request->query())
            ->except(['page', 'open', ...($everywhere ? ['folder', 'archived', 'starred', 'unread', 'label'] : [])])
            ->when($everywhere, fn ($query) => $query->put('in', self::IN_ALL))
            ->map(fn ($value) => (string) (is_scalar($value) ? $value : ''))
            ->sortKeys()
            ->all();

        $mine = collect($this->toQueryParams())
            ->map(fn ($value) => (string) $value)
            ->sortKeys()
            ->all();

        return $current === $mine;
    }

    /**
     * The querystring that reproduces this scope on the inbox route. Only what
     * differs from the default is included, so a plain saved search stays a
     * readable URL.
     *
     * @return array<string, int|string>
     */
    public function toQueryParams(): array
    {
        return array_filter([
            'q' => $this->query,
            'account' => $this->accountId,
            'folder' => $this->folder === 'INBOX' ? null : $this->folder,
            'archived' => $this->archived ? 1 : null,
            'starred' => $this->starred ? 1 : null,
            'unread' => $this->unread ? 1 : null,
            'label' => $this->label?->value,
            'in' => match (true) {
                $this->query === null => null,
                $this->everywhere => self::IN_ALL,
                default => self::IN_HERE,
            },
        ], fn ($value) => $value !== null);
    }
}
