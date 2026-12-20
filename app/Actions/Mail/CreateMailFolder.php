<?php

namespace App\Actions\Mail;

use App\Models\MailAccount;
use App\Models\MailFolder;
use App\Services\Mail\ImapSyncService;
use App\Services\Mail\OAuthTokenRefresher;
use App\Support\Payload;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Webklex\PHPIMAP\Folder;

/**
 * Creates a top-level folder on the mail server and records it locally, so a
 * rule can file into it and mail can be moved there before the next sync runs.
 *
 * The local row mirrors what the sync would make of the new folder: a custom
 * folder's local name is its full remote path on IMAP and its display name on
 * Graph. Asking for a folder that is already there returns it rather than
 * failing, so creating "Flare" twice is harmless.
 */
class CreateMailFolder
{
    public const MAX_NAME = 100;

    protected const GRAPH_URL = 'https://graph.microsoft.com/v1.0';

    public function __construct(
        protected ImapSyncService $imap,
        protected OAuthTokenRefresher $tokens,
    ) {}

    public function handle(MailAccount $account, string $name): MailFolder
    {
        $name = $this->validName($name);

        $existing = $this->existing($account, $name);

        if ($existing) {
            return $existing;
        }

        return $account->provider === MailAccount::PROVIDER_OUTLOOK
            ? $this->createOnGraph($account, $name)
            : $this->createOnImap($account, $name);
    }

    protected function validName(string $name): string
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');

        $problem = match (true) {
            $name === '' => 'Give the folder a name.',
            mb_strlen($name) > self::MAX_NAME => 'That name is too long.',
            preg_match('/[\x00-\x1F\x7F\/\\\\*%]/u', $name) === 1 => 'A folder name cannot contain / \\ * or %.',
            in_array(strtoupper($name), ['INBOX', 'SENT', 'DRAFTS', 'TRASH'], true) => 'That folder already exists on every account.',
            default => null,
        };

        if ($problem !== null) {
            throw ValidationException::withMessages(['name' => $problem]);
        }

        return $name;
    }

    /** Matched case-insensitively on the leaf: most servers would refuse "flare" next to "Flare" anyway. */
    protected function existing(MailAccount $account, string $name): ?MailFolder
    {
        return MailFolder::query()
            ->where('mail_account_id', $account->id)
            ->get()
            ->first(function (MailFolder $folder) use ($name): bool {
                $leaf = preg_split('/[\/.]/', $folder->local_name) ?: [$folder->local_name];

                return mb_strtolower((string) end($leaf)) === mb_strtolower($name)
                    && substr_count($folder->local_name, '/') === 0;
            });
    }

    protected function createOnImap(MailAccount $account, string $name): MailFolder
    {
        $client = $this->imap->connect($account);

        try {
            $path = $this->imapPrefix($client->getFolders(false)).$name;
            $created = $client->createFolder($path, expunge: false);
        } finally {
            $client->disconnect();
        }

        // Keyed the way ImapSyncService::foldersToSync() keys it, so the next
        // sync updates this row instead of adding a second one.
        $remotePath = $created->full_name !== '' ? $created->full_name : $path;

        return MailFolder::updateOrCreate(
            ['mail_account_id' => $account->id, 'remote_path' => $remotePath],
            ['local_name' => $remotePath],
        );
    }

    /**
     * Servers whose personal namespace lives under INBOX (Courier, some
     * Dovecot setups: "INBOX.Archive") refuse a folder at the top level, so a
     * new one goes where the existing ones are.
     *
     * @param  iterable<Folder>  $folders
     */
    protected function imapPrefix(iterable $folders): string
    {
        $custom = 0;
        $underInbox = 0;
        $delimiter = '/';

        foreach ($folders as $folder) {
            $path = $folder->full_name;

            if (strcasecmp($path, 'INBOX') === 0) {
                $delimiter = $folder->delimiter !== '' ? $folder->delimiter : '/';

                continue;
            }

            $custom++;
            $folderDelimiter = $folder->delimiter !== '' ? $folder->delimiter : '/';

            if (stripos($path, 'INBOX'.$folderDelimiter) === 0) {
                $underInbox++;
                $delimiter = $folderDelimiter;
            }
        }

        return $custom > 0 && $underInbox === $custom ? 'INBOX'.$delimiter : '';
    }

    protected function createOnGraph(MailAccount $account, string $name): MailFolder
    {
        $response = Http::withToken($this->tokens->freshAccessToken($account))
            ->post(self::GRAPH_URL.'/me/mailFolders', ['displayName' => $name]);

        if ($response->failed()) {
            throw new RuntimeException('Graph folder creation failed: '.$response->body());
        }

        $id = Payload::str($response->json(), 'id');

        if ($id === '') {
            throw new RuntimeException('Graph folder creation returned no id.');
        }

        return MailFolder::updateOrCreate(
            ['mail_account_id' => $account->id, 'remote_path' => $id],
            ['local_name' => Payload::str($response->json(), 'displayName') ?: $name],
        );
    }
}
