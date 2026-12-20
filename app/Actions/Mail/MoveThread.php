<?php

namespace App\Actions\Mail;

use App\Models\Email;

/**
 * Moves every message of a conversation into another folder of its account,
 * locally at once and on the server through the mirror drain.
 */
class MoveThread
{
    public function __construct(
        protected QueueMirrorAction $queueMirror,
    ) {}

    /** Returns how many messages moved. */
    public function handle(Email $email, string $folder): int
    {
        $messages = Email::where('mail_account_id', $email->mail_account_id)
            ->where('thread_id', $email->thread_id)
            ->get();

        foreach ($messages as $message) {
            // The old uid was only ever valid within the source folder — IMAP
            // UIDs aren't unique across folders, so keeping it here risks
            // colliding with an unrelated message already filed under the
            // destination folder. Null it locally (the job carries the old
            // value separately so it can still find the real message) until
            // the real move reports back the uid the message
            // actually got in its destination.
            //
            // Queued before the row moves: QueueMirrorAction records
            // `remote_folder_path ?: folder`, so queueing after the update
            // stamps the destination as the action's source folder whenever
            // remote_folder_path is null, and the drain then looks for the
            // uid in the folder the message has not reached yet.
            $sourceUid = $message->uid;
            $this->queueMirror->handle($message, 'move:'.$folder, $sourceUid);
            $message->update(['folder' => $folder, 'uid' => null]);
        }

        return $messages->count();
    }
}
