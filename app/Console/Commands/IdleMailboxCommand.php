<?php

namespace App\Console\Commands;

use App\Jobs\SyncMailAccountJob;
use App\Models\MailAccount;
use App\Services\Mail\InboxListener;
use Illuminate\Console\Command;

class IdleMailboxCommand extends Command
{
    protected $signature = 'mail:idle {account : MailAccount ID to watch}';

    protected $description = 'Hold an IMAP IDLE connection and dispatch a sync job when new mail arrives';

    public function handle(InboxListener $listener): int
    {
        if (! config('features.imap_idle')) {
            $this->warn('IMAP IDLE is disabled (FEATURE_IMAP_IDLE=false). Exiting.');

            return self::SUCCESS;
        }

        $account = MailAccount::find($this->argument('account'));

        if (! $account) {
            $this->info("Account {$this->argument('account')} no longer exists — exiting.");

            return self::SUCCESS;
        }

        if (! $account->is_active) {
            $this->info("Account {$account->email_address} is inactive — exiting.");

            return self::SUCCESS;
        }

        if ($account->provider === MailAccount::PROVIDER_OUTLOOK) {
            $this->warn("Account {$account->email_address} is Outlook — reads via Microsoft Graph, which has no IMAP IDLE equivalent. Exiting.");

            return self::SUCCESS;
        }

        $this->info("Starting IMAP IDLE for {$account->email_address}…");

        // Runs until the account is gone or the connection fails. On a failure
        // launchd (local) or systemd (production) starts us again.
        $listener->listen($account, fn () => $this->onChange($account));

        $this->info("Account {$account->email_address} was deleted or deactivated — exiting.");

        return self::SUCCESS;
    }

    // The sync handles deduplication, so queuing one on any change is safe.
    private function onChange(MailAccount $account): void
    {
        $this->line('['.now()->toTimeString().'] Activity on '.$account->email_address.' — queuing sync');
        SyncMailAccountJob::dispatch($account);
    }
}
