<?php

namespace App\Jobs;

use App\Actions\Mail\ApplyLabelRules;
use App\Models\Email;
use App\Models\MailAccount;
use App\Models\MutedThread;
use App\Services\Labels\LabelModel;
use App\Services\Labels\LabelPrompt;
use App\Services\Mail\GraphMailSyncService;
use App\Services\Mail\ImapSyncService;
use App\Support\MailLabel;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Has Claude label one message, apart from the sync so mail never waits for
 * it. Everything is checked again here: by the time this runs the account may
 * be switched off, or the user may have labelled the message themselves.
 */
class LabelEmail implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const QUEUE = 'labels';

    public const BACKLOG_QUEUE = 'labels-backlog';

    /** After this many tries a message is labelled on its headers alone. */
    protected const BODY_ATTEMPTS = 4;

    public int $tries = 8;

    public int $timeout = 180;

    public bool $deleteWhenMissingModels = true;

    /** Off for mail that was already here, which rules only touch when asked. */
    public bool $applyRules = true;

    public function __construct(
        public Email $email,
    ) {
        $this->onQueue(self::QUEUE);
    }

    /** Behind any new mail, and without the rules. */
    public function forExistingMail(): self
    {
        $this->applyRules = false;

        return $this->onQueue(self::BACKLOG_QUEUE);
    }

    /** @return array<int, int> */
    public function backoff(): array
    {
        return [30, 60, 300, 900];
    }

    public function handle(LabelModel $model, ImapSyncService $imap, GraphMailSyncService $graph, ApplyLabelRules $rules): void
    {
        $email = $this->email;
        $account = $email->mailAccount;

        if (! $account || ! $account->smart_labels || ! $model->configured() || ! $this->wanted($email)) {
            return;
        }

        if ($this->copiedFromSibling($email)) {
            return;
        }

        if (! $this->loadBody($email, $account, $imap, $graph)) {
            return;
        }

        $label = $model->label(LabelPrompt::for($email));

        $stored = $this->store($email, ['label' => $label, 'ai_label' => $label, 'label_source' => MailLabel::SOURCE_AI, 'labelled_at' => now()]);

        if ($stored && $label !== null && $this->applyRules) {
            $rules->handle($email);
        }
    }

    protected function wanted(Email $email): bool
    {
        return $email->labelled_at === null
            && $email->canBeLabelled()
            && ! MutedThread::where('mail_account_id', $email->mail_account_id)->where('thread_id', $email->thread_id)->exists();
    }

    /**
     * A message moved outside Zero, or carrying two Gmail labels, is stored as
     * a second row with the same ULID. It is the same message, so it keeps
     * the same label, the user's correction included.
     */
    protected function copiedFromSibling(Email $email): bool
    {
        $sibling = Email::where('mail_account_id', $email->mail_account_id)
            ->where('ulid', $email->ulid)
            ->whereKeyNot($email->id)
            ->whereNotNull('labelled_at')
            ->latest('labelled_at')
            ->first();

        if (! $sibling) {
            return false;
        }

        $this->store($email, $sibling->only(['label', 'ai_label', 'label_source', 'labelled_at']));

        return true;
    }

    /**
     * Sync stores headers only. False means the body is not there yet and the
     * job has been put back: a message a rule has just filed has no uid until
     * the move reaches the server.
     */
    protected function loadBody(Email $email, MailAccount $account, ImapSyncService $imap, GraphMailSyncService $graph): bool
    {
        if ($email->body_text !== null || $email->body_html !== null) {
            return true;
        }

        $lastTry = $this->attempts() >= self::BODY_ATTEMPTS;

        if ($email->uid !== null && $email->uid !== '') {
            try {
                ($account->provider === MailAccount::PROVIDER_OUTLOOK ? $graph : $imap)->fetchBody($email);
                $email->refresh();

                return true;
            } catch (\Throwable $e) {
                Log::debug("No body to label email {$email->id} with yet: ".$e->getMessage());
            }
        }

        if ($lastTry) {
            return true;
        }

        $this->release(60 * max(1, $this->attempts()));

        return false;
    }

    /**
     * Only onto a message still without a label: the user may have set one
     * while Claude was reading.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function store(Email $email, array $attributes): bool
    {
        if ($attributes['label'] instanceof MailLabel) {
            $attributes['label'] = $attributes['label']->value;
        }

        if ($attributes['ai_label'] instanceof MailLabel) {
            $attributes['ai_label'] = $attributes['ai_label']->value;
        }

        return Email::whereKey($email->id)->whereNull('labelled_at')->update($attributes) === 1;
    }
}
