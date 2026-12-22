<?php

namespace App\Services\Mail;

use App\Actions\Mail\ApplyRuleOutcome;
use App\Events\NewEmailArrived;
use App\Jobs\LabelEmail;
use App\Models\Contact;
use App\Models\Email;
use App\Models\EmailAttachment;
use App\Models\MailAccount;
use App\Models\MailFolder;
use App\Models\MailRule;
use App\Models\MutedThread;
use App\Support\MailRules\MessageFacts;
use App\Support\MailRules\RuleOutcome;
use App\Support\Payload;
use App\Support\SearchableBody;
use App\Support\SnoozedThreads;
use App\Support\StoredAttachmentName;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Reads Outlook/Hotmail mail via the Microsoft Graph Mail API instead of IMAP
 * — see ZERO-20. Microsoft retired new consent grants for the legacy
 * IMAP.AccessAsUser.All scope, so Outlook accounts can no longer read over
 * raw IMAP; sending already went through Graph's /me/sendMail.
 *
 * ## Sync strategy
 *
 * Graph's delta query (`/me/mailFolders/{id}/messages/delta`) replaces IMAP's
 * UID tracking. Each call returns one page of new/changed messages plus
 * either `@odata.nextLink` (more pages queued) or `@odata.deltaLink` (fully
 * caught up — this becomes the bookmark for the next incremental check).
 * Whichever URL comes back is stored as-is in `mail_folders.delta_link` and
 * replayed verbatim next sync — no stored link at all means "start from
 * scratch". Every folder gets one page per sync() call, so new mail never
 * waits for history. The rest of HISTORY_SECONDS then goes to folders with
 * more pages queued. Each page is checkpointed, so a large mailbox's first
 * backfill simply continues in the next scheduler run.
 *
 * The page size goes in a Prefer header. `$top` looks like the same thing,
 * but on a delta query it caps the whole result: `$top=50` returned 50
 * messages in pages of 10 and then a deltaLink, as if a folder of 19,000 were
 * done, and the rest never came.
 *
 * `delta_link` values are distinguishable without a separate flag: a
 * deltaLink always contains `deltatoken=`, a nextLink always contains
 * `skiptoken=`. New-mail broadcasting is only enabled once a folder has
 * reached a real deltaLink at least once (i.e. finished its historical
 * backfill) — otherwise a multi-run backfill would flood the UI with years
 * of old mail, the same concern IMAP's `last_uid > 0` guard addresses.
 */
class GraphMailSyncService
{
    protected const BASE_URL = 'https://graph.microsoft.com/v1.0';

    /** Well-known Graph folder names mapped to this app's canonical local names. */
    protected const WELL_KNOWN_FOLDERS = [
        'inbox' => 'INBOX',
        'sentitems' => 'SENT',
        'drafts' => 'DRAFTS',
        'deleteditems' => 'TRASH',
    ];

    /** Well-known folders that are never synced, nor anything inside them. */
    protected const EXCLUDED_WELL_KNOWN_FOLDERS = [
        'junkemail', 'outbox', 'conversationhistory', 'clutter',
    ];

    /** Messages fetched per delta page, and so stored per checkpoint. */
    protected const PAGE_SIZE = 200;

    /** How long one run may spend on older pages. Under the five minutes
     *  between runs, and short enough not to hold a shared worker for long. */
    protected const int HISTORY_SECONDS = 120;

    protected const MESSAGE_SELECT = 'subject,from,toRecipients,ccRecipients,receivedDateTime,isRead,flag,conversationId,internetMessageId,hasAttachments';

    public function __construct(
        protected OAuthTokenRefresher $tokenRefresher,
    ) {}

    public function sync(MailAccount $account): void
    {
        $account->update(['sync_status' => 'syncing', 'sync_status_since' => now(), 'sync_error' => null]);

        // Scopes the contact memo to this run, so the queue worker does not
        // carry one entry per address it has ever seen (ZERO-107).
        Contact::forgetHandledThisRun();
        MutedThread::forgetMemo();
        MailRule::forgetMemo();
        SnoozedThreads::forgetMemo();

        try {
            $accessToken = $this->tokenRefresher->freshAccessToken($account);

            $folders = $this->foldersToSync($accessToken);

            $unfinished = [];

            foreach ($folders as $graphFolderId => $localName) {
                $folderRecord = $this->recordFolder($account, (string) $graphFolderId, $localName);

                $this->syncFolderPage($account, $accessToken, $graphFolderId, $localName, $folderRecord);
                $unfinished[] = [(string) $graphFolderId, $localName, $folderRecord];
            }

            $this->continueHistory($account, $accessToken, $unfinished);

            $account->update([
                'sync_status' => 'idle',
                'sync_status_since' => now(),
                'last_synced_at' => now(),
            ]);
        } catch (\Throwable $e) {
            $account->update([
                'sync_status' => 'error',
                'sync_status_since' => now(),
                'sync_error' => $e->getMessage(),
            ]);
            throw $e;
        } finally {
            ApplyRuleOutcome::dispatchQueued($account);
        }
    }

    public function fetchBody(Email $email): void
    {
        $account = $email->requireMailAccount();
        $accessToken = $this->tokenRefresher->freshAccessToken($account);

        // internetMessageHeaders rides along on a request already being made.
        // It is deliberately *not* in MESSAGE_SELECT: delta returns a page of
        // messages at a time, and the header block is large enough that
        // adding it there would inflate every page for one field, whereas
        // this runs only for messages actually opened or backfilled
        // (ZERO-115).
        $response = Http::withToken($accessToken)
            ->get(self::BASE_URL."/me/messages/{$email->uid}", ['$select' => 'body,hasAttachments,internetMessageHeaders']);

        if ($response->failed()) {
            throw new RuntimeException('Graph fetchBody failed: '.$response->body());
        }

        $data = $response->json();
        $body = Payload::arr($data, 'body');
        $isHtml = Payload::str($body, 'contentType') === 'html';
        $content = Payload::nullableStr($body, 'content');
        $hasAttachments = Payload::bool($data, 'hasAttachments');

        $html = $isHtml ? $content : null;

        $email->update([
            'body_html' => $html,
            // An HTML body stored a null body_text, and the FTS triggers only
            // ever read body_text, so those messages were absent from search
            // entirely (ZERO-102).
            'body_text' => SearchableBody::forStorage($isHtml ? null : $content, $html),
            'has_attachments' => $hasAttachments,
            'list_unsubscribe' => $this->graphHeader($data, 'list-unsubscribe'),
            'list_unsubscribe_post' => $this->graphHeader($data, 'list-unsubscribe-post'),
        ]);

        if ($hasAttachments && $email->attachments()->count() === 0) {
            $this->storeAttachments($account, $email, $accessToken);
        }
    }

    /**
     * Reads one header out of Graph's internetMessageHeaders list.
     *
     * Graph returns an array of {name, value} pairs and does not promise a
     * case for the names, so the match is case-insensitive (ZERO-115).
     */
    protected function graphHeader(mixed $data, string $name): ?string
    {
        $headers = Payload::arr($data, 'internetMessageHeaders');

        foreach ($headers as $header) {
            if (! is_array($header) || strtolower(Payload::str($header, 'name')) !== $name) {
                continue;
            }

            $value = trim(Payload::str($header, 'value'));

            if ($value !== '') {
                return $value;
            }
        }

        return null;
    }

    public function applyAction(Email $email, string $action, ?string $sourceUid = null): void
    {
        $account = $email->requireMailAccount();
        $accessToken = $this->tokenRefresher->freshAccessToken($account);
        $messageId = $sourceUid ?? $email->uid;

        if ($messageId === null) {
            throw new RuntimeException("Email {$email->id} has no remote uid to act on.");
        }

        if (str_starts_with($action, 'move:')) {
            $this->applyMove($email, $account, $accessToken, $messageId, substr($action, 5));

            return;
        }

        $response = match ($action) {
            'mark_read' => Http::withToken($accessToken)->patch(self::BASE_URL."/me/messages/{$messageId}", ['isRead' => true]),
            'mark_unread' => Http::withToken($accessToken)->patch(self::BASE_URL."/me/messages/{$messageId}", ['isRead' => false]),
            // Graph models a star as the followup flag rather than a boolean.
            'star' => Http::withToken($accessToken)->patch(self::BASE_URL."/me/messages/{$messageId}", ['flag' => ['flagStatus' => 'flagged']]),
            'unstar' => Http::withToken($accessToken)->patch(self::BASE_URL."/me/messages/{$messageId}", ['flag' => ['flagStatus' => 'notFlagged']]),
            'delete' => Http::withToken($accessToken)->delete(self::BASE_URL."/me/messages/{$messageId}"),
            default => null,
        };

        if ($response?->failed()) {
            throw new RuntimeException("Graph applyAction({$action}) failed: ".$response->body());
        }
    }

    protected function applyMove(Email $email, MailAccount $account, string $accessToken, string $messageId, string $targetLocalName): void
    {
        $targetFolderId = MailFolder::where('mail_account_id', $account->id)
            ->where('local_name', $targetLocalName)
            ->value('remote_path');

        if (! $targetFolderId) {
            throw new RuntimeException("Unknown target folder: {$targetLocalName}");
        }

        $response = Http::withToken($accessToken)
            ->post(self::BASE_URL."/me/messages/{$messageId}/move", ['destinationId' => $targetFolderId]);

        if ($response->failed()) {
            throw new RuntimeException('Graph move failed: '.$response->body());
        }

        $moved = $response->json();

        $email->update([
            'uid' => Payload::str($moved, 'id'),
            'remote_folder_path' => $targetFolderId,
        ]);
    }

    /**
     * @return array<string, string> Graph folder id => local name
     */
    protected function foldersToSync(string $accessToken): array
    {
        $result = [];
        $excludedIds = [];

        foreach (self::WELL_KNOWN_FOLDERS as $wellKnownName => $localName) {
            $folder = $this->getWellKnownFolder($accessToken, $wellKnownName);

            if ($folder) {
                $result[$folder['id']] = $localName;
            }
        }

        foreach (self::EXCLUDED_WELL_KNOWN_FOLDERS as $wellKnownName) {
            $folder = $this->getWellKnownFolder($accessToken, $wellKnownName);

            if ($folder) {
                $excludedIds[] = $folder['id'];
            }
        }

        $this->addFolders($accessToken, self::BASE_URL.'/me/mailFolders?$top=250', '', $excludedIds, $result);

        return $result;
    }

    /**
     * Adds the folders one listing returns, and the ones inside them. A
     * nested folder is named by its path ("INBOX/Projects/Zero"), so two
     * folders with the same name in different places stay apart.
     *
     * Folders inside the trash are deleted folders, and are left out.
     *
     * @param  list<string>  $excludedIds
     * @param  array<string, string>  $result
     */
    protected function addFolders(string $accessToken, string $url, string $parent, array $excludedIds, array &$result): void
    {
        do {
            $response = Http::withToken($accessToken)->get($url);

            if ($response->failed()) {
                throw new RuntimeException('Graph folder listing failed: '.$response->body());
            }

            foreach (Payload::arr($response->json(), 'value') as $folder) {
                $id = Payload::str($folder, 'id');

                if ($id === '' || in_array($id, $excludedIds, true)) {
                    continue;
                }

                // Outlook allows a slash in a name, which here would read as
                // another level.
                $result[$id] ??= $parent.str_replace('/', MailFolder::SLASH_IN_NAME, Payload::str($folder, 'displayName'));

                if (Payload::int($folder, 'childFolderCount') > 0 && $result[$id] !== 'TRASH') {
                    $this->addFolders($accessToken, self::BASE_URL."/me/mailFolders/{$id}/childFolders?\$top=250", $result[$id].'/', $excludedIds, $result);
                }
            }

            $url = Payload::nullableStr($response->json(), '@odata.nextLink');
        } while ($url !== null);
    }

    /**
     * Messages carry their folder's name, so a folder renamed or moved in
     * Outlook has to take them along: delta does not report them again.
     */
    protected function recordFolder(MailAccount $account, string $graphFolderId, string $localName): MailFolder
    {
        $folder = MailFolder::firstOrNew(['mail_account_id' => $account->id, 'remote_path' => $graphFolderId]);
        $previousName = $folder->exists ? $folder->local_name : $localName;

        DB::transaction(function () use ($account, $folder, $graphFolderId, $localName, $previousName): void {
            $folder->fill(['local_name' => $localName])->save();

            if ($previousName !== $localName) {
                Email::where('mail_account_id', $account->id)
                    ->where('folder', $previousName)
                    ->where('remote_folder_path', $graphFolderId)
                    ->update(['folder' => $localName]);
            }
        });

        return $folder;
    }

    /** @return array{id: string, displayName: string}|null */
    protected function getWellKnownFolder(string $accessToken, string $wellKnownName): ?array
    {
        $response = Http::withToken($accessToken)->get(self::BASE_URL."/me/mailFolders/{$wellKnownName}");

        // Not every mailbox has every one of these. Being throttled or down
        // says nothing about that, though, and going on would list the inbox
        // or the trash as an ordinary folder.
        if ($response->serverError() || $response->status() === 429) {
            throw new RuntimeException("Graph folder lookup failed for {$wellKnownName}: ".$response->body());
        }

        if (! $response->successful()) {
            return null;
        }

        $folder = $response->json();

        return ['id' => Payload::str($folder, 'id'), 'displayName' => Payload::str($folder, 'displayName')];
    }

    /**
     * Takes turns between the folders that have more pages, so a small folder
     * is not left waiting behind an inbox of years.
     *
     * @param  list<array{string, string, MailFolder}>  $folders
     */
    protected function continueHistory(MailAccount $account, string $accessToken, array $folders): void
    {
        $deadline = now()->addSeconds(static::HISTORY_SECONDS);

        while ($folders = array_values(array_filter($folders, fn (array $folder): bool => $this->hasMorePages($folder[2])))) {
            foreach ($folders as [$graphFolderId, $localName, $folderRecord]) {
                if (now()->greaterThanOrEqualTo($deadline)) {
                    return;
                }

                $this->syncFolderPage($account, $accessToken, $graphFolderId, $localName, $folderRecord);
            }
        }
    }

    protected function hasMorePages(MailFolder $folder): bool
    {
        return $folder->delta_link !== null && str_contains($folder->delta_link, 'skiptoken=');
    }

    protected function syncFolderPage(MailAccount $account, string $accessToken, string $graphFolderId, string $localName, MailFolder $folderRecord): void
    {
        $wasCaughtUp = $folderRecord->delta_link !== null && str_contains($folderRecord->delta_link, 'deltatoken=');

        // A stored delta_link already carries its own $deltatoken/$skiptoken
        // query string — passing an empty query array to Http::get() would
        // strip it (Guzzle treats an explicit 'query' option, even empty, as
        // authoritative over whatever the URL already contains), so replay
        // it as a bare URL instead of appending one.
        $request = Http::withToken($accessToken)->withHeaders(['Prefer' => 'odata.maxpagesize='.self::PAGE_SIZE]);

        $response = $folderRecord->delta_link
            ? $request->get($folderRecord->delta_link)
            : $request->get(
                self::BASE_URL."/me/mailFolders/{$graphFolderId}/messages/delta",
                ['$select' => self::MESSAGE_SELECT]
            );

        if ($response->status() === 410) {
            // Delta token expired — drop it and let the next run start over.
            $folderRecord->update(['delta_link' => null]);

            return;
        }

        if ($response->failed()) {
            throw new RuntimeException("Graph delta sync failed for folder {$graphFolderId}: ".$response->body());
        }

        $data = $response->json();

        foreach (Payload::arr($data, 'value') as $message) {
            if (! is_array($message)) {
                continue;
            }

            $keyed = [];

            foreach ($message as $key => $value) {
                $keyed[(string) $key] = $value;
            }

            // Delta reports removals explicitly, and skipping them is why a
            // message deleted in Outlook or on a phone stayed here forever
            // (ZERO-103). This is the Graph counterpart of the UID-list
            // reconciliation ZERO-90 added for IMAP, and cheaper: the
            // information is already in the response.
            if (isset($keyed['@removed'])) {
                $this->markRemoved($account, $localName, $keyed);

                continue;
            }

            // Mail that was in the mailbox before Zero was is history, and
            // rules are for new mail: they would otherwise move years of it
            // around on the server.
            $receivedAt = Payload::nullableStr($keyed, 'receivedDateTime');
            $isNew = $wasCaughtUp || ($receivedAt !== null && $account->created_at !== null && Carbon::parse($receivedAt)->greaterThanOrEqualTo($account->created_at));

            $this->storeMessage($account, $localName, $graphFolderId, $keyed, broadcastNew: $wasCaughtUp, applyRules: $isNew);
        }

        $nextLink = Payload::nullableStr($data, '@odata.nextLink') ?? Payload::nullableStr($data, '@odata.deltaLink');

        if ($nextLink) {
            $folderRecord->update(['delta_link' => $nextLink]);
        }
    }

    /**
     * Marks the local copy of a message delta says is gone from this folder.
     *
     * Both removal reasons are treated the same. 'deleted' is self-evident;
     * 'changed' means it left this folder's result set some other way, which
     * for our purposes is the same thing, since a message moved elsewhere
     * arrives as an addition in the destination folder's own delta and rows
     * here are per (account, folder, uid) anyway.
     *
     * A message with an action of ours still queued is left alone, matching
     * the IMAP reconciliation: until the drain runs, what the server reports
     * and what the user asked for are legitimately out of step.
     *
     * @param  array<string, mixed>  $message
     */
    protected function markRemoved(MailAccount $account, string $folderName, array $message): void
    {
        $uid = Payload::str($message, 'id');

        if ($uid === '') {
            return;
        }

        Email::query()
            ->where('mail_account_id', $account->id)
            ->where('folder', $folderName)
            ->where('uid', $uid)
            ->where('is_deleted', false)
            ->whereNotExists(function (QueryBuilder $query) use ($account): void {
                $query->select(DB::raw('1'))
                    ->from('pending_mirror_actions')
                    ->where('pending_mirror_actions.mail_account_id', $account->id)
                    ->whereColumn('pending_mirror_actions.email_id', 'emails.id');
            })
            ->update(['is_deleted' => true]);
    }

    /**
     * Graph models a star as a followup flag rather than a boolean, and
     * reports 'notFlagged' or 'complete' for anything that is not one.
     *
     * @param  array<string, mixed>  $message
     */
    protected function isFlagged(array $message): bool
    {
        return Payload::str($message, 'flag', 'flagStatus') === 'flagged';
    }

    /**
     * @param  array<string, mixed>  $message
     */
    protected function storeMessage(MailAccount $account, string $folderName, string $graphFolderId, array $message, bool $broadcastNew, bool $applyRules = true): void
    {
        $uid = Payload::str($message, 'id');

        $existing = Email::where('mail_account_id', $account->id)
            ->where('folder', $folderName)
            ->where('uid', $uid)
            ->first();

        if ($existing) {
            $isRead = Payload::bool($message, 'isRead');
            $isStarred = $this->isFlagged($message);

            if ($existing->is_read !== $isRead || $existing->is_starred !== $isStarred) {
                $existing->update(['is_read' => $isRead, 'is_starred' => $isStarred]);
            }

            return;
        }

        $messageId = Payload::nullableStr($message, 'internetMessageId');

        $ulid = $messageId
            ? Email::where('mail_account_id', $account->id)
                ->where('message_id', $messageId)
                ->value('ulid')
            : null;

        $threadId = Payload::nullableStr($message, 'conversationId') ?? $messageId ?: "standalone:{$account->id}:{$folderName}:{$uid}";

        $fromAddress = Payload::str($message, 'from', 'emailAddress', 'address');
        $fromName = Payload::nullableStr($message, 'from', 'emailAddress', 'name');
        $toAddresses = $this->graphAddressesToArray(Payload::arr($message, 'toRecipients'));
        $ccAddresses = $this->graphAddressesToArray(Payload::arr($message, 'ccRecipients'));

        $subject = Payload::nullableStr($message, 'subject') ?? '(no subject)';
        $receivedAt = Payload::nullableStr($message, 'receivedDateTime');
        $sentAt = $receivedAt !== null ? Carbon::parse($receivedAt)->utc() : null;
        $isRead = Payload::bool($message, 'isRead');
        $isStarred = $this->isFlagged($message);

        // See ZERO-119: a muted conversation's replies land archived and
        // silent, decided before the create and before the broadcast.
        $muted = MutedThread::isMuted((int) $account->id, $threadId);

        $ruled = $folderName === 'INBOX' && ! $muted && $applyRules
            ? MailRule::outcomeFor($account, new MessageFacts($fromAddress, $fromName, array_merge($toAddresses, $ccAddresses), $subject))
            : new RuleOutcome;

        // See the IMAP path: two runs can race to store the same message, and
        // the loser stops at the winner's row rather than on the index.
        $email = Email::query()->createOrFirst([
            'mail_account_id' => $account->id,
            'folder' => $folderName,
            'uid' => $uid,
        ], [
            'ulid' => $ulid,
            'message_id' => $messageId,
            'thread_id' => $threadId,
            'remote_folder_path' => $graphFolderId,
            'subject' => $subject,
            'from_address' => $fromAddress,
            'from_name' => $fromName,
            'to_addresses' => $toAddresses,
            'cc_addresses' => $ccAddresses,
            'body_html' => null,
            'body_text' => null,
            'is_read' => $isRead || $ruled->markRead,
            'is_starred' => $isStarred || $ruled->star,
            'is_archived' => $muted || $ruled->archivedByRuleId !== null,
            'archived_by_rule_id' => $ruled->archivedByRuleId,
            'has_attachments' => $message['hasAttachments'] ?? false,
            'sent_at' => $sentAt,
        ]);

        if (! $email->wasRecentlyCreated) {
            return;
        }

        // Same reasoning as the IMAP path: a reply is what the snooze was
        // usually waiting for (ZERO-114).
        if ($folderName === 'INBOX' && SnoozedThreads::isSnoozed((int) $account->id, $threadId)) {
            Email::query()
                ->where('mail_account_id', $account->id)
                ->where('thread_id', $threadId)
                ->update(['snoozed_until' => null]);

            SnoozedThreads::forget((int) $account->id, (string) $threadId);
        }

        if (! $ruled->isEmpty()) {
            app(ApplyRuleOutcome::class)->handle($email, $ruled, wasStarred: $isStarred, wasRead: $isRead);
        }

        if ($folderName === 'INBOX' && ! $isRead && ! $ruled->markRead && $broadcastNew && ! $muted && $ruled->archivedByRuleId === null && $email->folder === $folderName) {
            broadcast(new NewEmailArrived(
                userId: $account->user_id,
                emailId: $email->id,
                folder: $folderName,
                fromAddress: $fromAddress,
                fromName: $fromName,
                subject: $subject,
                sentAt: ($sentAt ?? now())->toISOString() ?? '',
            ));
        }

        // Only mail that has just arrived: a first sync would send years of it.
        if ($broadcastNew && $account->smart_labels) {
            LabelEmail::dispatch($email);
        }

        $this->recordContacts($account, $fromAddress, $fromName, $toAddresses, $ccAddresses);
    }

    /**
     * @param  array<int, array{emailAddress: array{address?: string, name?: string}}>  $recipients
     * @return array<int, string>
     */
    /**
     * @param  array<mixed>  $recipients
     * @return array<int, string>
     */
    protected function graphAddressesToArray(array $recipients): array
    {
        return collect($recipients)
            ->map(function (mixed $r): ?string {
                $address = Payload::nullableStr($r, 'emailAddress', 'address');
                $name = Payload::nullableStr($r, 'emailAddress', 'name');

                return $address !== null ? trim(($name !== null ? $name.' ' : '')."<{$address}>") : null;
            })
            ->filter()
            ->values()
            ->all();
    }

    /**
     * @param  array<int, string>  $to
     * @param  array<int, string>  $cc
     */
    protected function recordContacts(MailAccount $account, ?string $fromAddress, ?string $fromName, array $to, array $cc): void
    {
        if ($fromAddress && strcasecmp($fromAddress, $account->email_address) !== 0) {
            Contact::remember($account->user_id, $fromAddress, $fromName);
        }

        foreach ([...$to, ...$cc] as $formatted) {
            if (preg_match('/<([^>]+)>/', $formatted, $m)) {
                $email = $m[1];
                $name = trim(str_replace("<{$email}>", '', $formatted)) ?: null;
            } else {
                $email = trim($formatted);
                $name = null;
            }

            if ($email && strcasecmp($email, $account->email_address) !== 0) {
                Contact::remember($account->user_id, $email, $name);
            }
        }
    }

    protected function storeAttachments(MailAccount $account, Email $email, string $accessToken): void
    {
        $response = Http::withToken($accessToken)->get(self::BASE_URL."/me/messages/{$email->uid}/attachments");

        if ($response->failed()) {
            return;
        }

        foreach (Payload::arr($response->json(), 'value') as $attachment) {
            if (Payload::str($attachment, '@odata.type') !== '#microsoft.graph.fileAttachment') {
                continue;
            }

            $name = Payload::str($attachment, 'name');

            // See ZERO-106: the sender picks this name, and one unstorable
            // attachment must not cost the message its others.
            try {
                $path = "email-attachments/{$account->id}/{$email->id}/".StoredAttachmentName::for($name);
                Storage::disk('local')->put($path, base64_decode(Payload::str($attachment, 'contentBytes')));

                EmailAttachment::create([
                    'email_id' => $email->id,
                    'filename' => $name,
                    'mime_type' => Payload::nullableStr($attachment, 'contentType') ?? 'application/octet-stream',
                    'size_bytes' => Payload::int($attachment, 'size'),
                    'storage_path' => $path,
                ]);
            } catch (\Throwable $e) {
                Log::warning("Could not store attachment on email {$email->id}: ".$e->getMessage());
            }
        }
    }
}
