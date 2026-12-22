<?php

namespace App\Console\Commands;

use App\Jobs\LabelEmail;
use App\Models\Email;
use App\Models\MutedThread;
use App\Services\Labels\LabelModel;
use App\Support\MailScope;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * Queues mail that was already here for a label, newest first.
 *
 * Only for accounts with smart labels on, and never on a schedule: it sends
 * old mail to Claude, which is worth a question each time. Rules do not act
 * on it. Safe to repeat, since a labelled message is skipped.
 */
class LabelMailCommand extends Command
{
    /** Dollars for an average message with Claude Haiku 5.5. An estimate. */
    protected const COST_PER_MESSAGE = 0.00045;

    protected $signature = 'mail:label
        {--account= : Restrict to one MailAccount id}
        {--limit=100 : Most messages to label}
        {--force : Do not ask first}';

    protected $description = 'Label existing mail with Claude, in accounts with smart labels on';

    public function handle(LabelModel $model): int
    {
        if (! $model->configured()) {
            $this->error('No Anthropic API key is set.');

            return self::FAILURE;
        }

        $ids = $this->pending(max(1, (int) $this->option('limit')));

        if ($ids->isEmpty()) {
            $this->info('Nothing to label. Are smart labels on for the account?');

            return self::SUCCESS;
        }

        $question = sprintf('Send %d message(s) to Claude for a label, for about $%.2f?', $ids->count(), max(0.01, $ids->count() * self::COST_PER_MESSAGE));

        if (! $this->option('force') && ! $this->confirm($question)) {
            $this->info('Nothing sent.');

            return self::SUCCESS;
        }

        foreach ($ids->chunk(200) as $chunk) {
            foreach (Email::whereKey($chunk->all())->latest('id')->get() as $email) {
                dispatch((new LabelEmail($email))->forExistingMail());
            }
        }

        $this->info("Queued {$ids->count()} message(s).");

        return self::SUCCESS;
    }

    /** @return Collection<int, int<0, max>> */
    protected function pending(int $limit): Collection
    {
        return Email::query()
            ->select(['id', 'mail_account_id', 'folder', 'from_address', 'is_deleted'])
            ->whereNull('labelled_at')
            ->where('is_deleted', false)
            ->whereNotIn('folder', MailScope::NOT_UNREAD_FOLDERS)
            ->when($this->option('account'), fn ($query) => $query->where('mail_account_id', (int) $this->option('account')))
            ->whereHas('mailAccount', fn ($query) => $query->where('is_active', true)->where('smart_labels', true))
            ->whereNotExists(MutedThread::query()
                ->whereColumn('muted_threads.mail_account_id', 'emails.mail_account_id')
                ->whereColumn('muted_threads.thread_id', 'emails.thread_id')
                ->toBase())
            ->with('mailAccount')
            ->lazyByIdDesc(500)
            ->filter(fn (Email $email): bool => $email->canBeLabelled())
            ->take($limit)
            ->map(fn (Email $email): int => $email->id)
            ->collect()
            ->values();
    }
}
