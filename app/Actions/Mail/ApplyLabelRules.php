<?php

namespace App\Actions\Mail;

use App\Models\Email;
use App\Models\MailRule;
use App\Support\MailRules\MessageFacts;
use Illuminate\Support\Facades\DB;

/**
 * Runs the rules that look at a label, once Claude has set it.
 *
 * The other rules ran when the message was stored and are not run again. They
 * do still decide where the list stops, so a rule marked "stop" holds back
 * the label rules below it.
 *
 * Only mail still sitting in the inbox is touched. If it was moved, archived
 * or deleted in the meantime, by an earlier rule or by hand, that stands.
 */
class ApplyLabelRules
{
    public function __construct(
        protected ApplyRuleOutcome $applyOutcome,
    ) {}

    public function handle(Email $email): void
    {
        $account = $email->requireMailAccount();

        DB::transaction(function () use ($email, $account): void {
            $current = Email::query()
                ->whereKey($email->id)
                ->whereNotNull('label')
                ->whereNotNull('uid')
                ->where('folder', 'INBOX')
                ->where('is_archived', false)
                ->where('is_deleted', false)
                ->lockForUpdate()
                ->first();

            if (! $current) {
                return;
            }

            $outcome = MailRule::labelOutcomeFor($account, MessageFacts::of($current));

            if (! $outcome->isEmpty()) {
                $this->applyOutcome->toStored($current, $outcome);
            }
        });

        ApplyRuleOutcome::dispatchQueued($account);
    }
}
