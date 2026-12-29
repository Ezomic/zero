<?php

namespace App\Http\Controllers;

use App\Actions\Mail\ActOnWholeList;
use App\Actions\Mail\BuildScopedEmailQuery;
use App\Actions\Mail\MoveThread;
use App\Actions\Mail\QueueMirrorAction;
use App\Actions\Mail\ReadInvitations;
use App\Actions\Mail\UnarchiveMessages;
use App\Concerns\InteractsWithCurrentUser;
use App\Models\Email;
use App\Models\MailAccount;
use App\Models\MailFolder;
use App\Models\MutedThread;
use App\Services\Mail\GraphMailSyncService;
use App\Services\Mail\ImapSyncService;
use App\Support\AppTimezone;
use App\Support\MailLabel;
use App\Support\MailScope;
use App\Support\Payload;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

class InboxController extends Controller
{
    use InteractsWithCurrentUser;

    /** Fallback tabs shown when no specific account is selected — once an
     *  account is chosen, its own discovered folders (mail_folders) are used
     *  instead, since different accounts can have entirely different custom
     *  folders/labels. */
    protected const GENERIC_FOLDERS = ['INBOX', 'SENT', 'DRAFTS', 'TRASH'];

    /** Canonical folders always sort first, ahead of custom folders. */
    protected const CANONICAL_ORDER = ['INBOX', 'SENT', 'DRAFTS', 'TRASH'];

    public function __construct(
        protected QueueMirrorAction $queueMirror,
        protected ReadInvitations $readInvitations,
        protected BuildScopedEmailQuery $scopedQuery,
        protected MoveThread $moveThread,
        protected UnarchiveMessages $unarchiveMessages,
    ) {}

    /**
     * Unified inbox: emails from every account the user owns, newest first,
     * collapsed to one row per conversation thread. Filter by ?account=ID
     * for a single mailbox (revealing that account's own folder tabs),
     * ?folder=<name>, or ?archived=1. ?open=<id> preloads that conversation
     * into the inline reading pane (used when the AJAX panel-switch JS isn't
     * available, or on direct navigation from elsewhere with a target thread).
     */
    public function index(Request $request, ImapSyncService $imapSyncService, GraphMailSyncService $graphMailSyncService): View
    {
        $selectedAccountId = $request->filled('account') ? $request->integer('account') : null;
        $availableFolders = $this->foldersFor($selectedAccountId);
        $folder = in_array($request->get('folder'), $availableFolders, true) ? $request->get('folder') : 'INBOX';
        $showArchived = $request->boolean('archived');
        $showStarred = $request->boolean('starred');
        $showUnread = $request->boolean('unread');

        $viewData = $this->listData($selectedAccountId, $folder, $showArchived, $request->string('q')->toString() ?: null, $availableFolders, $showStarred, $showUnread, MailScope::labelFrom($request), MailScope::searchesEverywhere($request));
        $viewData['openThread'] = null;

        if ($request->filled('open')) {
            $openEmail = Email::find($request->integer('open'));

            if ($openEmail && $openEmail->mailAccount?->user_id === auth()->id()) {
                $viewData['openThread'] = $this->openedThreadData($openEmail, $imapSyncService, $graphMailSyncService);
            }
        }

        return view('inbox.index', $viewData);
    }

    /**
     * Deep-linkable single-conversation view: renders the same 3-pane inbox
     * as index(), but with the list scoped to this email's own folder/
     * account/archived state (so e.g. opening a Sent-folder email shows the
     * Sent tab with it visible) and this conversation preloaded into the
     * reading pane. Opening a conversation marks every message in it read,
     * mirroring Gmail-style thread semantics, and lazily fetches the body of
     * any message that hasn't been fetched yet (bulk sync only pulls headers).
     */
    public function show(Email $email, ImapSyncService $imapSyncService, GraphMailSyncService $graphMailSyncService): View
    {
        abort_unless($email->mailAccount?->user_id === auth()->id(), 403);

        $selectedAccountId = $email->mail_account_id;
        $showArchived = $email->is_archived;
        $folder = $email->folder;
        $availableFolders = $this->foldersFor($selectedAccountId);

        if (! $showArchived && ! in_array($folder, $availableFolders, true)) {
            $availableFolders[] = $folder;
        }

        $viewData = $this->listData($selectedAccountId, $folder, $showArchived, null, $availableFolders);
        $viewData['openThread'] = $this->openedThreadData($email, $imapSyncService, $graphMailSyncService);

        return view('inbox.index', $viewData);
    }

    /**
     * Resolves a durable cross-app mail link (/emails/ref/{ulid}) to the live
     * message and redirects to its canonical view. A message that was moved
     * between folders can exist as several rows sharing one ULID (plus stale
     * orphans from out-of-band moves); latest('id') picks the most recent
     * live row, so the link survives folder moves.
     */
    public function showByRef(string $ulid): RedirectResponse
    {
        $email = Email::where('ulid', $ulid)
            ->where('is_deleted', false)
            ->latest('id')
            ->firstOrFail();

        abort_unless($email->mailAccount?->user_id === auth()->id(), 403);

        return redirect()->route('inbox.show', $email);
    }

    /**
     * AJAX endpoint behind the inline reading pane: returns just the
     * reading-pane HTML fragment for $email, so the inbox list JS can swap
     * threads in place instead of a full page navigation. Shares the exact
     * same read/fetch-body side effects as show().
     */
    public function panel(Email $email, ImapSyncService $imapSyncService, GraphMailSyncService $graphMailSyncService): View
    {
        abort_unless($email->mailAccount?->user_id === auth()->id(), 403);

        return view('inbox._reading_pane', $this->openedThreadData($email, $imapSyncService, $graphMailSyncService));
    }

    /**
     * Builds the paginated thread list + its filter chrome for the given
     * account/folder/archived/search scope. Shared by index() (request-
     * driven filters) and show() (filters derived from the opened email).
     *
     * @param  array<int, string>  $availableFolders
     * @return array<string, mixed>
     */
    protected function listData(?int $selectedAccountId, string $folder, bool $showArchived, ?string $q, array $availableFolders, bool $showStarred = false, bool $showUnread = false, ?MailLabel $label = null, bool $everywhere = false): array
    {
        // The scope lives in one place now, because a saved view's unread
        // count is a second caller and a count built from its own copy of
        // these filters is a count that drifts (ZERO-120).
        $scope = new MailScope(
            accountId: $selectedAccountId,
            folder: $folder,
            archived: $showArchived,
            starred: $showStarred,
            query: $q,
            unread: $showUnread,
            label: $label,
            everywhere: $everywhere,
        );
        $base = $this->scopedQuery->handle($this->currentUser(), $scope);

        // Collapse to the latest message per conversation thread. Kept as a
        // subquery rather than a plucked list for the same reason as the
        // search above: one bound parameter per thread is one too many on a
        // folder holding more threads than SQLite will bind (ZERO-91).
        $latestPerThread = (clone $base)->reorder()
            ->selectRaw('MAX(id) as id')
            ->groupBy('thread_id');

        $emails = Email::query()
            ->withReplied()
            ->whereIn('id', $latestPerThread)
            ->with('mailAccount')
            ->latest('sent_at')
            ->paginate(25)
            // Built from the scope rather than the current URL: the list
            // fetches the next page itself, and /emails/{id} or ?open= would
            // reopen (and mark read) a thread on every fetch (ZERO-147).
            ->withPath(route('inbox.index'))
            ->appends($scope->toQueryParams());

        // Bounded by the page size, so this one stays a plain list.
        $threadCounts = Email::query()
            ->whereIn('thread_id', $emails->pluck('thread_id'))
            ->where('is_deleted', false)
            ->select('thread_id', DB::raw('count(*) as cnt'))
            ->groupBy('thread_id')
            ->pluck('cnt', 'thread_id');

        $accounts = $this->currentUser()->mailAccounts()->orderBy('id')->get();

        return [
            'emails' => $emails,
            'accounts' => $accounts,
            'accountUnread' => $this->unreadInboxByAccount($accounts),
            'folder' => $folder,
            'showArchived' => $showArchived,
            'showStarred' => $showStarred,
            'showUnread' => $showUnread,
            'showLabel' => $label,
            'everywhere' => $everywhere,
            'threadCounts' => $threadCounts,
            'folders' => $availableFolders,
            'selectedAccountId' => $selectedAccountId,
            // The live inbox asks for mail stored after this page was built.
            // It used to start from the first row's id, which on page 2, a
            // search or an older opened mail made every newer inbox thread
            // look new (ZERO-146).
            'newestId' => $this->newestStoredId(),
            'scopeParams' => $scope->toQueryParams(),
            // Prepending only makes sense at the top of the list.
            'pollParams' => $emails->onFirstPage() ? $scope->toQueryParams() : null,
        ];
    }

    protected function newestStoredId(): int
    {
        $max = Email::query()
            ->whereIn('mail_account_id', $this->currentUser()->mailAccounts()->select('id'))
            ->max('id');

        return is_numeric($max) ? (int) $max : 0;
    }

    /**
     * @return array<string, mixed>
     */
    protected function openedThreadData(Email $email, ImapSyncService $imapSyncService, GraphMailSyncService $graphMailSyncService): array
    {
        $messages = $email->threadMessages()->get();
        $syncService = $email->requireMailAccount()->provider === MailAccount::PROVIDER_OUTLOOK ? $graphMailSyncService : $imapSyncService;

        foreach ($messages as $message) {
            if ($message->body_html === null && $message->body_text === null) {
                try {
                    $syncService->fetchBody($message);
                    $message->refresh();
                } catch (\Throwable) {
                    // Leave the body empty — the view falls back gracefully.
                }
            }

            if (! $message->is_read) {
                $message->update(['is_read' => true]);
                $this->queueMirror->handle($message, 'mark_read');
            }
        }

        $availableFolders = $this->foldersFor($email->mail_account_id);
        $suggestedFolder = $email->suggestedFolder();

        if ($suggestedFolder && ! in_array($suggestedFolder, $availableFolders, true)) {
            $suggestedFolder = null;
        }

        return [
            'messages' => $messages,
            'email' => $email,
            'availableFolders' => $availableFolders,
            'suggestedFolder' => $suggestedFolder,
            'threadIsMuted' => MutedThread::where('mail_account_id', $email->mail_account_id)
                ->where('thread_id', $email->thread_id)
                ->exists(),
            'invitations' => $this->readInvitations->handle($messages, AppTimezone::display()),
        ];
    }

    public function archive(Email $email): RedirectResponse
    {
        $this->authorizeOwnership($email);
        $this->threadEmails($email)->update(['is_archived' => true]);

        return back()->with('status', 'Conversation archived.');
    }

    public function unarchive(Email $email): RedirectResponse
    {
        $this->authorizeOwnership($email);
        $this->unarchiveMessages->handle($this->threadEmails($email)->get());

        return back()->with('status', 'Conversation moved back to inbox.');
    }

    /**
     * Stars or unstars, per message rather than per thread.
     *
     * Every other action here cascades across the conversation, because
     * filing or reading one message of a thread means the whole thing. A star
     * is the opposite: it marks the one message worth coming back to, and
     * starring twelve replies because one mattered would make the Starred
     * view useless (ZERO-113).
     */
    public function toggleStar(Email $email): RedirectResponse
    {
        $this->authorizeOwnership($email);

        $starred = ! $email->is_starred;
        $email->update(['is_starred' => $starred]);
        $this->queueMirror->handle($email, $starred ? 'star' : 'unstar');

        return back()->with('status', $starred ? 'Starred.' : 'Star removed.');
    }

    /**
     * Mutes or unmutes the conversation.
     *
     * Muting archives what is already here and records the thread so later
     * replies are filed on arrival rather than reappearing in the inbox
     * (ZERO-119). Nothing is hidden: muted threads stay searchable and stay
     * in the archived view.
     */
    public function toggleMute(Email $email): RedirectResponse
    {
        $this->authorizeOwnership($email);

        $existing = MutedThread::where('mail_account_id', $email->mail_account_id)
            ->where('thread_id', $email->thread_id)
            ->first();

        if ($existing) {
            $existing->delete();
            MutedThread::forgetMemo();

            return back()->with('status', 'Conversation unmuted.');
        }

        // A double click must not trip the unique index (ZERO-149).
        MutedThread::firstOrCreate([
            'mail_account_id' => $email->mail_account_id,
            'thread_id' => $email->thread_id,
        ]);
        MutedThread::forgetMemo();

        $this->threadEmails($email)->update(['is_archived' => true]);

        return redirect()->route('inbox.index')->with('status', 'Conversation muted — later replies will be archived.');
    }

    public function markUnread(Email $email): RedirectResponse
    {
        $this->authorizeOwnership($email);

        foreach ($this->threadEmails($email)->get() as $message) {
            $message->update(['is_read' => false]);
            $this->queueMirror->handle($message, 'mark_unread');
        }

        return redirect()->route('inbox.index')->with('status', 'Marked as unread.');
    }

    public function destroy(Email $email): RedirectResponse
    {
        $this->authorizeOwnership($email);

        foreach ($this->threadEmails($email)->get() as $message) {
            $message->update(['is_deleted' => true]);
            $this->queueMirror->handle($message, 'delete');
        }

        return redirect()->route('inbox.index')->with('status', 'Conversation deleted.');
    }

    /**
     * Moves every message in the conversation to another folder (custom or
     * canonical) on the same account. Removes it from Inbox both locally and
     * — once the async job runs — on the mail server, since a real IMAP
     * move relabels the message rather than just copying it.
     */
    public function move(Request $request, Email $email): RedirectResponse
    {
        $this->authorizeOwnership($email);

        $validated = $request->validate([
            'folder' => ['required', 'string'],
        ]);

        $data = [];

        foreach (is_array($validated) ? $validated : [] as $key => $value) {
            $data[(string) $key] = $value;
        }

        $folder = $request->string('folder')->toString();

        $targetExists = MailFolder::where('mail_account_id', $email->mail_account_id)
            ->where('local_name', $data['folder'])
            ->exists();

        abort_unless($targetExists, 422, 'Unknown target folder.');

        $this->moveThread->handle($email, $folder);

        return redirect()->route('inbox.index')->with('status', 'Moved to '.$folder.'.');
    }

    /**
     * Bulk archive/unarchive/delete/read/unread from the inbox list's
     * checkbox selection. Each selected row represents a whole thread, so
     * the action cascades to every message in it.
     *
     * With `all`, it is every conversation in the list the page shows, which
     * the request describes as the inbox route does.
     */
    public function bulk(Request $request, ActOnWholeList $wholeList): RedirectResponse
    {
        if ($request->boolean('all')) {
            $request->validate([
                'action' => ['required', 'in:archive,unarchive,delete,read,unread'],
                'up_to' => ['required', 'integer', 'min:1'],
                'except' => ['nullable', 'string', 'regex:/^\d+(,\d+)*$/'],
            ]);

            $count = $wholeList->handle(
                $this->currentUser(),
                $this->requestedScope($request),
                $request->string('action')->toString(),
                $request->integer('up_to'),
                array_values(array_filter(array_map('intval', explode(',', $request->string('except')->toString())))),
            );

            return back()->with('status', number_format($count).' '.Str::plural('conversation', $count).' updated.');
        }

        $validated = $request->validate([
            'action' => ['required', 'in:archive,unarchive,delete,read,unread'],
            'ids' => ['required', 'array'],
            'ids.*' => ['integer'],
        ]);

        $data = [];

        foreach (is_array($validated) ? $validated : [] as $key => $value) {
            $data[(string) $key] = $value;
        }

        $accountIds = $this->currentUser()->mailAccounts()->pluck('id');

        $selected = Email::whereIn('id', $data['ids'])
            ->whereIn('mail_account_id', $accountIds)
            ->get();

        $messages = Email::whereIn('mail_account_id', $accountIds)
            ->whereIn('thread_id', $selected->pluck('thread_id'))
            ->get()
            ->unique('id');

        foreach ($messages as $message) {
            switch ($data['action']) {
                case 'archive':
                    $message->update(['is_archived' => true]);
                    break;
                case 'unarchive':
                    $this->unarchiveMessages->handle(collect([$message]));
                    break;
                case 'delete':
                    $message->update(['is_deleted' => true]);
                    $this->queueMirror->handle($message, 'delete');
                    break;
                case 'read':
                    $message->update(['is_read' => true]);
                    $this->queueMirror->handle($message, 'mark_read');
                    break;
                case 'unread':
                    $message->update(['is_read' => false]);
                    $this->queueMirror->handle($message, 'mark_unread');
                    break;
            }
        }

        return back()->with('status', count($selected).' conversation(s) updated.');
    }

    /**
     * Returns HTML fragments for mail stored after ?since=<id> that belongs in
     * the list the page shows, which it describes with the same parameters
     * as the inbox route (account, folder, archived, starred, unread, q).
     */
    public function newEmails(Request $request): JsonResponse
    {
        $since = $request->integer('since', 0);

        // No watermark used to mean "everything", which put every thread in
        // the banner. Hand back a watermark instead.
        if ($since <= 0) {
            return response()->json(['html' => [], 'newest_id' => $this->newestStoredId()]);
        }

        $base = $this->scopedQuery->handle($this->currentUser(), $this->requestedScope($request))->where('id', '>', $since);

        $latestPerThread = (clone $base)->reorder()
            ->selectRaw('MAX(id) as id')
            ->groupBy('thread_id');

        $emails = Email::query()
            ->withReplied()
            ->whereIn('id', $latestPerThread)
            ->with('mailAccount')
            ->latest('sent_at')
            ->get();

        if ($emails->isEmpty()) {
            return response()->json(['html' => [], 'newest_id' => $since, 'labels' => $this->labelBadges($request)]);
        }

        $threadCounts = Email::whereIn('thread_id', $emails->pluck('thread_id'))
            ->where('is_deleted', false)
            ->select('thread_id', DB::raw('count(*) as cnt'))
            ->groupBy('thread_id')
            ->pluck('cnt', 'thread_id');

        $showFolder = $this->requestedScope($request)->everywhere;
        $html = $emails->map(fn ($email) => view('inbox._email_row', ['email' => $email, 'threadCounts' => $threadCounts, 'showFolder' => $showFolder])->render());

        return response()->json([
            'html' => $html,
            'newest_id' => $emails->max('id'),
            'labels' => $this->labelBadges($request),
        ]);
    }

    /**
     * The list a page says it shows. The folder is not checked against the
     * account's folder list: the scoped query only ever reads this user's
     * mail, and show() lists folders that list leaves out.
     *
     * A search covers all mail only when the page says so. A page from before
     * that existed showed one list, and "Select all" on it must not reach
     * further than what it showed.
     */
    protected function requestedScope(Request $request): MailScope
    {
        return new MailScope(
            accountId: $request->filled('account') ? $request->integer('account') : null,
            folder: $request->string('folder')->toString() ?: 'INBOX',
            archived: $request->boolean('archived'),
            starred: $request->boolean('starred'),
            query: $request->string('q')->toString() ?: null,
            unread: $request->boolean('unread'),
            label: MailScope::labelFrom($request),
            everywhere: $request->filled('q') && $request->string('in')->toString() === MailScope::IN_ALL,
        );
    }

    /**
     * Badges for rows the page added while they had no label yet: Claude
     * answers a few seconds after the mail is stored.
     *
     * @return array<int, string>
     */
    protected function labelBadges(Request $request): array
    {
        $ids = array_slice(array_filter(array_map('intval', explode(',', $request->string('unlabelled')->toString()))), 0, 50);

        if ($ids === []) {
            return [];
        }

        $badges = [];

        Email::query()
            ->withReplied()
            ->whereIn('mail_account_id', $this->currentUser()->mailAccounts()->select('id'))
            ->whereKey($ids)
            ->whereNotNull('label')
            ->get()
            ->each(function (Email $email) use (&$badges): void {
                $badges[$email->id] = trim(view('inbox._label', ['email' => $email])->render());
            });

        return $badges;
    }

    /**
     * Polled by the sidebar badge to approximate real-time new-mail
     * notifications without needing a websocket server.
     */
    public function unreadCount(): JsonResponse
    {
        $accountIds = $this->currentUser()->mailAccounts()->pluck('id');

        $total = Email::whereIn('mail_account_id', $accountIds)
            ->where('folder', 'INBOX')
            ->where('is_read', false)
            ->where('is_archived', false)
            ->where('is_deleted', false)
            ->notSnoozed()
            ->count();

        return response()->json(['unread' => $total]);
    }

    /**
     * The folder tabs to show: a specific account's own discovered folders
     * (from mail_folders, canonical ones first, then custom alphabetically),
     * or the generic canonical set when no single account is selected.
     */
    /** @return array<int, string> */
    protected function foldersFor(?int $accountId): array
    {
        if (! $accountId) {
            return self::GENERIC_FOLDERS;
        }

        $names = MailFolder::where('mail_account_id', $accountId)
            ->pluck('local_name')
            ->unique()
            ->values()
            ->all();

        if (empty($names)) {
            return self::GENERIC_FOLDERS;
        }

        usort($names, function ($a, $b) {
            $ai = array_search($a, self::CANONICAL_ORDER, true);
            $bi = array_search($b, self::CANONICAL_ORDER, true);

            return match (true) {
                $ai !== false && $bi !== false => $ai <=> $bi,
                $ai !== false => -1,
                $bi !== false => 1,
                default => strcasecmp(is_string($a) ? $a : '', is_string($b) ? $b : ''),
            };
        });

        return array_map(fn (mixed $n): string => is_string($n) ? $n : '', $names);
    }

    /**
     * Unread inbox mail per account, for the account pills: the same count as
     * the Inbox badge in the top bar, split by account. One grouped query.
     *
     * @param  Collection<int, MailAccount>  $accounts
     * @return array<int, int>
     */
    protected function unreadInboxByAccount(Collection $accounts): array
    {
        $counts = [];

        Email::whereIn('mail_account_id', $accounts->map(fn (MailAccount $account): int => $account->id))
            ->where('folder', 'INBOX')
            ->where('is_read', false)
            ->where('is_archived', false)
            ->where('is_deleted', false)
            ->notSnoozed()
            ->selectRaw('mail_account_id, COUNT(*) as unread')
            ->groupBy('mail_account_id')
            ->get()
            ->each(function (Email $row) use (&$counts): void {
                $counts[$row->mail_account_id] = Payload::int($row->getAttributes(), 'unread');
            });

        return $counts;
    }

    protected function authorizeOwnership(Email $email): void
    {
        abort_unless($email->mailAccount?->user_id === auth()->id(), 403);
    }

    /** @return Builder<Email> */
    protected function threadEmails(Email $email): Builder
    {
        return Email::where('mail_account_id', $email->mail_account_id)
            ->where('thread_id', $email->thread_id);
    }
}
