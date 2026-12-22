<?php

namespace App\Actions\Mail;

use App\Jobs\DrainMirrorActionsJob;
use App\Models\Email;
use App\Models\MailAccount;
use App\Models\PendingMirrorAction;
use App\Models\User;
use App\Support\MailScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Archives, deletes or marks every conversation in a list, not only the rows
 * the page has loaded. "Select all" in a folder of 12,000 messages means all
 * of them.
 *
 * As with a selection of rows, a conversation is acted on as a whole, also
 * where its messages sit in other folders. Written in sets rather than per
 * message, so the largest folder still fits in one request.
 */
class ActOnWholeList
{
    protected const CHUNK = 500;

    public function __construct(
        protected BuildScopedEmailQuery $scopedQuery,
        protected UnarchiveMessages $unarchiveMessages,
    ) {}

    /**
     * $upTo is the newest message the page knew of. A conversation with
     * anything newer is left alone: the user has not seen it, and deleting it
     * unseen is the worst this could do.
     *
     * @param  list<int>  $except  a message id from each conversation to leave alone
     * @return int how many conversations were selected
     */
    public function handle(User $user, MailScope $scope, string $action, int $upTo, array $except = []): int
    {
        $accountIds = $user->mailAccounts()->get(['id'])->map(fn (MailAccount $account): int => $account->id)->all();

        $threads = $this->scopedQuery->handle($user, $scope)
            ->reorder()
            ->select('thread_id')
            ->whereNotNull('thread_id')
            ->whereNotIn('thread_id', fn (QueryBuilder $query) => $query->select('thread_id')
                ->from('emails')
                ->whereIn('mail_account_id', $accountIds)
                ->whereIn('id', $except)
                ->whereNotNull('thread_id'))
            ->groupBy('thread_id')
            ->havingRaw('MAX(id) <= ?', [$upTo]);

        $selected = DB::query()->fromSub($threads, 'threads')->count();

        // Listed before anything changes: marking mail read takes it out of
        // the Unread list this may be working through.
        $ids = Email::query()
            ->whereIn('mail_account_id', $accountIds)
            ->whereIn('thread_id', $threads)
            ->where('is_deleted', false)
            ->where('id', '<=', $upTo)
            ->when($action === 'archive', fn (Builder $query) => $query->where('is_archived', false))
            ->when($action === 'unarchive', fn (Builder $query) => $query->where('is_archived', true))
            ->when($action === 'read', fn (Builder $query) => $query->where('is_read', false))
            ->when($action === 'unread', fn (Builder $query) => $query->where('is_read', true))
            ->pluck('id');

        foreach ($ids->chunk(self::CHUNK) as $chunk) {
            match ($action) {
                'archive' => Email::whereKey($chunk->all())->update(['is_archived' => true]),
                'unarchive' => $this->unarchiveMessages->handle(Email::whereKey($chunk->all())->get()),
                'read' => $this->change($chunk, ['is_read' => true], 'mark_read'),
                'unread' => $this->change($chunk, ['is_read' => false], 'mark_unread'),
                'delete' => $this->change($chunk, ['is_deleted' => true], 'delete'),
                default => throw new \InvalidArgumentException("Unknown action {$action}."),
            };
        }

        if (in_array($action, ['read', 'unread', 'delete'], true)) {
            MailAccount::query()
                ->whereIn('id', $accountIds)
                ->whereIn('id', PendingMirrorAction::query()->pending()->select('mail_account_id'))
                ->get()
                ->each(fn (MailAccount $account) => DrainMirrorActionsJob::dispatch($account));
        }

        return $selected;
    }

    /**
     * Changes the messages here and records the same change for the mail
     * server, together or not at all.
     *
     * @param  Collection<int, mixed>  $ids
     * @param  array<string, bool>  $values
     */
    protected function change(Collection $ids, array $values, string $mirrorAction): void
    {
        DB::transaction(function () use ($ids, $values, $mirrorAction): void {
            $now = now();

            // The same row QueueMirrorAction::record() writes for one message.
            $rows = Email::query()
                ->whereKey($ids->all())
                ->whereNotNull('uid')
                ->where('uid', '!=', '')
                ->get(['id', 'mail_account_id', 'folder', 'remote_folder_path', 'uid'])
                ->map(fn (Email $email): array => [
                    'mail_account_id' => $email->mail_account_id,
                    'email_id' => $email->id,
                    'action' => $mirrorAction,
                    'remote_folder_path' => $email->remote_folder_path ?: $email->folder,
                    'uid' => $email->uid,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])
                ->all();

            Email::whereKey($ids->all())->update($values);
            PendingMirrorAction::insert($rows);
        });
    }
}
