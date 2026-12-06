<?php

namespace App\Actions\Mail;

use App\Models\Email;
use App\Models\MailAccount;
use App\Services\Mail\ImapSyncService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Webklex\PHPIMAP\Client;

/**
 * Rewrites sent_at for an IMAP account's stored mail from the server's own
 * Date header, normalised to UTC.
 *
 * Until ZERO-142 the sync stored the sender's local wall clock as if it were
 * UTC, so mail from any non-UTC offset sorted hours off. Only rows whose value
 * differs are written, so a second run changes nothing. The update goes
 * straight through the query builder: no model events, no broadcast, no rules,
 * and the header fetch never sets \Seen.
 */
class RepairSentAt
{
    public const BATCH_SIZE = 200;

    public function __construct(
        protected ImapSyncService $sync,
    ) {}

    /**
     * @return array{checked: int, fixed: int, unchanged: int, not_found: int, no_uid: int, unparseable: int}
     */
    public function handle(MailAccount $account, bool $dryRun = false): array
    {
        $counts = ['checked' => 0, 'fixed' => 0, 'unchanged' => 0, 'not_found' => 0, 'no_uid' => 0, 'unparseable' => 0];
        $unreadableFolders = [];

        $client = $this->sync->connect($account);

        Email::query()
            ->where('mail_account_id', $account->id)
            ->chunkById(self::BATCH_SIZE, function (EloquentCollection $emails) use ($client, $dryRun, &$counts, &$unreadableFolders): void {
                foreach ($emails->groupBy(fn (Email $email): string => $email->remote_folder_path ?: $email->folder) as $path => $group) {
                    $this->repairGroup($client, (string) $path, $group, $dryRun, $counts, $unreadableFolders);
                }
            });

        return $counts;
    }

    /**
     * @param  Collection<int, Email>  $emails
     * @param  array{checked: int, fixed: int, unchanged: int, not_found: int, no_uid: int, unparseable: int}  $counts
     * @param  array<string, true>  $unreadableFolders
     */
    protected function repairGroup(Client $client, string $path, Collection $emails, bool $dryRun, array &$counts, array &$unreadableFolders): void
    {
        $withUid = $emails->filter(fn (Email $email): bool => is_numeric($email->uid));
        $counts['no_uid'] += $emails->count() - $withUid->count();

        if ($withUid->isEmpty()) {
            return;
        }

        $counts['checked'] += $withUid->count();

        if (isset($unreadableFolders[$path])) {
            $counts['not_found'] += $withUid->count();

            return;
        }

        try {
            $dates = $this->sync->headerDates($client, $path, $withUid->map(fn (Email $email): int => (int) $email->uid)->values()->all());
        } catch (\Throwable $e) {
            Log::warning("mail:repair-sent-at could not read {$path}: ".$e->getMessage());
            $unreadableFolders[$path] = true;
            $counts['not_found'] += $withUid->count();

            return;
        }

        foreach ($withUid as $email) {
            $uid = (int) $email->uid;

            if (! array_key_exists($uid, $dates)) {
                $counts['not_found']++;

                continue;
            }

            $date = $dates[$uid];

            if (! $date instanceof CarbonImmutable) {
                $counts['unparseable']++;

                continue;
            }

            if ($email->sent_at?->format('Y-m-d H:i:s') === $date->format('Y-m-d H:i:s')) {
                $counts['unchanged']++;

                continue;
            }

            if (! $dryRun) {
                Email::query()->whereKey($email->id)->update(['sent_at' => $date]);
            }

            $counts['fixed']++;
        }
    }
}
