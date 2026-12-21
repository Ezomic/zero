<?php

namespace App\Actions\Mail;

use App\Models\Email;
use App\Models\MailFolder;
use Illuminate\Support\Collection;

/**
 * Brings archived messages back to where they are listed.
 *
 * Archiving is local, so for most mail un-archiving is only the flag. Gmail
 * mail imported from All Mail (archived there without a label) is the
 * exception: its folder is All Mail's own path, which no view lists, so with
 * the flag alone it would vanish. Those are filed into the inbox instead,
 * locally at once and in Gmail through the mirror drain, which is what
 * "move to inbox" means there too.
 */
class UnarchiveMessages
{
    public function __construct(
        protected QueueMirrorAction $queueMirror,
    ) {}

    /** @param  Collection<int, Email>  $messages */
    public function handle(Collection $messages): void
    {
        $listed = MailFolder::whereIn('mail_account_id', $messages->pluck('mail_account_id')->unique())
            ->get(['mail_account_id', 'local_name'])
            ->map(fn (MailFolder $folder): string => $folder->mail_account_id.'|'.$folder->local_name)
            ->flip();

        foreach ($messages as $message) {
            $unlisted = $message->folder === $message->remote_folder_path
                && ! in_array($message->folder, ['INBOX', 'SENT', 'DRAFTS', 'TRASH'], true)
                && ! $listed->has($message->mail_account_id.'|'.$message->folder);

            if (! $unlisted) {
                $message->update(['is_archived' => false]);

                continue;
            }

            // Queued before the row moves, as in MoveThread: the action records
            // the source folder from the row as it is now.
            $this->queueMirror->handle($message, 'move:INBOX', $message->uid);
            $message->update(['folder' => 'INBOX', 'uid' => null, 'is_archived' => false]);
        }
    }
}
