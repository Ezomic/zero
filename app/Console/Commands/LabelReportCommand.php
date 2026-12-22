<?php

namespace App\Console\Commands;

use App\Models\Email;
use App\Support\MailLabel;
use Illuminate\Console\Command;

/**
 * How often Claude's label was right, going by the user's corrections.
 *
 * A message nobody corrected counts as right, so this only means something
 * once someone has looked through the same messages.
 */
class LabelReportCommand extends Command
{
    protected $signature = 'mail:label-report
        {--account= : Restrict to one MailAccount id}
        {--limit=100 : How many of the newest labelled messages to count}';

    protected $description = 'Compare the labels Claude gave with the corrections made by hand';

    public function handle(): int
    {
        $emails = Email::query()
            ->select(['id', 'mail_account_id', 'ulid', 'label', 'ai_label', 'label_source'])
            ->whereNotNull('labelled_at')
            ->when($this->option('account'), fn ($query) => $query->where('mail_account_id', (int) $this->option('account')))
            ->lazyByIdDesc(500)
            // One message can be stored once per folder.
            ->unique(fn (Email $email): string => $email->mail_account_id.':'.$email->ulid)
            ->take(max(1, (int) $this->option('limit')))
            ->collect();

        if ($emails->isEmpty()) {
            $this->info('No labelled mail yet.');

            return self::SUCCESS;
        }

        $wrong = $emails->filter(fn (Email $email): bool => $email->label_source === MailLabel::SOURCE_USER && $email->label !== $email->ai_label);

        $rows = [];
        foreach ([...MailLabel::cases(), null] as $label) {
            $rows[] = [
                $label?->title() ?? 'No label',
                $emails->filter(fn (Email $email): bool => $email->ai_label === $label)->count(),
                $wrong->filter(fn (Email $email): bool => $email->ai_label === $label)->count(),
                $wrong->filter(fn (Email $email): bool => $email->label === $label)->count(),
            ];
        }

        $this->table(['Label', 'Given by Claude', 'Corrected', 'Missed'], $rows);

        $right = $emails->count() - $wrong->count();
        $this->info(sprintf('%d of %d right (%.1f%%).', $right, $emails->count(), 100 * $right / $emails->count()));

        return self::SUCCESS;
    }
}
