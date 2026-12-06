<?php

namespace App\Console\Commands;

use App\Actions\Mail\RepairSentAt;
use App\Models\MailAccount;
use Illuminate\Console\Command;

/**
 * One-off repair for ZERO-142: sent_at used to hold the sender's wall clock
 * rather than UTC. Safe to run again; it only writes rows that still differ.
 *
 * Outlook accounts are skipped: Graph's receivedDateTime has always been UTC
 * ("Z"), so those rows were stored correctly.
 */
class RepairSentAtCommand extends Command
{
    protected $signature = 'mail:repair-sent-at
        {--account= : Restrict to one MailAccount id}
        {--dry-run : Count what would change without writing}';

    protected $description = 'Re-read each stored message\'s Date header and store sent_at in UTC';

    public function handle(RepairSentAt $repair): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $accounts = MailAccount::query()
            ->when(
                $this->option('account'),
                fn ($query) => $query->whereKey((int) $this->option('account')),
                fn ($query) => $query->where('is_active', true),
            )
            ->orderBy('id')
            ->get();

        if ($accounts->isEmpty()) {
            $this->warn('No matching account.');

            return self::FAILURE;
        }

        $failed = false;

        foreach ($accounts as $account) {
            $label = "Account {$account->id} ({$account->email_address})";

            if ($account->provider === MailAccount::PROVIDER_OUTLOOK) {
                $this->line("{$label}: skipped, Graph dates were always stored in UTC.");

                continue;
            }

            try {
                $counts = $repair->handle($account, $dryRun);
            } catch (\Throwable $e) {
                $failed = true;
                $this->error("{$label}: could not connect: {$e->getMessage()}");

                continue;
            }

            $this->line(sprintf(
                '%s: checked %d, %s %d, unchanged %d, not found %d, no uid %d, unparseable date %d.',
                $label,
                $counts['checked'],
                $dryRun ? 'would fix' : 'fixed',
                $counts['fixed'],
                $counts['unchanged'],
                $counts['not_found'],
                $counts['no_uid'],
                $counts['unparseable'],
            ));
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
