<?php

namespace App\Models;

use App\Support\MailLabel;
use App\Support\MailScope;
use App\Support\UnsubscribeOptions;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * @property ?MailLabel $label
 * @property ?MailLabel $ai_label
 * @property ?string $label_source
 */
class Email extends Model
{
    use HasFactory;

    protected static function booted(): void
    {
        // A ULID is a durable, folder-independent identity for the message,
        // used by other apps to deep-link back to it. The sync service reuses
        // an existing row's ULID when the same message reappears in another
        // folder, so only generate one when none was supplied.
        static::creating(function (Email $email): void {
            $email->ulid ??= (string) Str::ulid();
        });
    }

    protected $fillable = [
        'mail_account_id',
        'ulid',
        'message_id',
        'thread_id',
        'in_reply_to',
        'references_header',
        'list_unsubscribe',
        'list_unsubscribe_post',
        'folder',
        'remote_folder_path',
        'uid',
        'subject',
        'from_address',
        'from_name',
        'to_addresses',
        'cc_addresses',
        'body_html',
        'body_text',
        'is_read',
        'is_starred',
        'snoozed_until',
        'is_archived',
        'archived_by_rule_id',
        'is_deleted',
        'has_attachments',
        'sent_at',
        'label',
        'label_source',
        'ai_label',
        'labelled_at',
    ];

    protected $casts = [
        // Unescaped, because search indexes the stored text: "Ren\u00e9e" is
        // not a word anyone looks for.
        'to_addresses' => 'json:unicode',
        'cc_addresses' => 'json:unicode',
        'is_read' => 'boolean',
        'is_starred' => 'boolean',
        'is_archived' => 'boolean',
        'is_deleted' => 'boolean',
        'has_attachments' => 'boolean',
        'sent_at' => 'datetime',
        'snoozed_until' => 'datetime',
        'label' => MailLabel::class,
        'ai_label' => MailLabel::class,
        'labelled_at' => 'datetime',
    ];

    /**
     * Hides conversations put off until later, and is the one definition of
     * what "still snoozed" means.
     *
     * The comparison is against the stored time rather than against the
     * column being null, so a conversation whose moment has passed is back in
     * the inbox even if the sweep that clears the column has not run yet. A
     * missed run delays the tidying up, never the mail (ZERO-114).
     *
     * @param  Builder<Email>  $query
     */
    #[Scope]
    protected function notSnoozed(Builder $query): void
    {
        $query->where(function (Builder $group): void {
            $group->whereNull('snoozed_until')->orWhere('snoozed_until', '<=', now());
        });
    }

    /**
     * @param  Builder<Email>  $query
     */
    #[Scope]
    protected function snoozed(Builder $query): void
    {
        $query->whereNotNull('snoozed_until')->where('snoozed_until', '>', now());
    }

    /**
     * Whether the owner has written in the conversation since this message
     * arrived. For a label they set themselves, since they set it: marking an
     * answered message "needs reply" means it needs another one.
     */
    protected static function repliedSince(): QueryBuilder
    {
        return DB::table('emails as replies')
            ->selectRaw('1')
            ->whereColumn('replies.mail_account_id', 'emails.mail_account_id')
            ->whereColumn('replies.thread_id', 'emails.thread_id')
            ->whereColumn('replies.sent_at', '>', 'emails.sent_at')
            ->where('replies.folder', '!=', 'DRAFTS')
            ->where(function (QueryBuilder $own): void {
                $own->where('replies.folder', 'SENT')
                    ->orWhereRaw('lower(replies.from_address) = (select lower(email_address) from mail_accounts where mail_accounts.id = emails.mail_account_id)');
            })
            ->where(function (QueryBuilder $source): void {
                $source->where('emails.label_source', MailLabel::SOURCE_AI)
                    ->orWhereColumn('replies.sent_at', '>', 'emails.labelled_at');
            });
    }

    /**
     * Messages carrying a label. "Needs reply" ends when the reply is sent,
     * without anyone taking the label off.
     *
     * @param  Builder<Email>  $query
     */
    #[Scope]
    protected function labelled(Builder $query, MailLabel $label): void
    {
        $query->where('label', $label->value);

        if ($label === MailLabel::NeedsReply) {
            $query->whereNotExists(self::repliedSince());
        }
    }

    /**
     * Loads what visibleLabel() needs for a list, instead of a query per row.
     *
     * @param  Builder<Email>  $query
     */
    #[Scope]
    protected function withReplied(Builder $query): void
    {
        $query->select('emails.*')->selectSub(self::repliedSince()->limit(1), 'replied');
    }

    /** The label to show: none on a "needs reply" that has had its reply. */
    public function visibleLabel(): ?MailLabel
    {
        if ($this->label !== MailLabel::NeedsReply) {
            return $this->label;
        }

        $replied = array_key_exists('replied', $this->attributes)
            ? $this->attributes['replied'] !== null
            : ! self::query()->whereKey($this->id)->labelled(MailLabel::NeedsReply)->exists();

        return $replied ? null : $this->label;
    }

    /** @return BelongsTo<MailAccount, $this> */
    public function mailAccount(): BelongsTo
    {
        return $this->belongsTo(MailAccount::class);
    }

    /**
     * The owning account, for the sync paths that cannot proceed without one.
     * emails.mail_account_id is NOT NULL behind a cascading foreign key, so a
     * null here means the row was orphaned outside Eloquent.
     */
    public function requireMailAccount(): MailAccount
    {
        $account = $this->mailAccount;

        if ($account === null) {
            throw new RuntimeException("Email {$this->id} has no mail account.");
        }

        return $account;
    }

    /** @return HasMany<EmailAttachment, $this> */
    public function attachments(): HasMany
    {
        return $this->hasMany(EmailAttachment::class);
    }

    /**
     * What this message offers for getting off its mailing list, if anything
     * (ZERO-115). Parsed on read: the header is stored verbatim so a change
     * of mind about how to interpret it does not need a resync.
     */
    public function unsubscribeOptions(): ?UnsubscribeOptions
    {
        return UnsubscribeOptions::parse($this->list_unsubscribe, $this->list_unsubscribe_post);
    }

    /** @return HasMany<CalendarEvent, $this> */
    public function calendarEvents(): HasMany
    {
        return $this->hasMany(CalendarEvent::class)->oldest('starts_at');
    }

    /**
     * All messages in the same conversation (same account + thread_id), oldest first.
     *
     * @return Builder<self>
     */
    public function threadMessages(): Builder
    {
        return self::query()
            ->where('mail_account_id', $this->mail_account_id)
            ->where('thread_id', $this->thread_id)
            ->where('is_deleted', false)
            ->with('attachments', 'mailAccount', 'calendarEvents')
            ->oldest('sent_at');
    }

    /**
     * True for messages the account owner sent: in these folders the "from" is
     * always the owner, so lists and headers should surface the recipient.
     */
    public function isOutgoing(): bool
    {
        return in_array(strtoupper((string) $this->folder), ['SENT', 'DRAFTS'], true);
    }

    /**
     * True when the account owner wrote this message. Folder alone isn't
     * enough inside a thread: your own reply can be synced under a label or a
     * custom folder and is still yours, and a thread that can't tell your
     * messages from the other party's reads as one undifferentiated wall.
     */
    public function isFromOwner(): bool
    {
        if ($this->isOutgoing()) {
            return true;
        }

        $ownAddress = $this->mailAccount?->email_address;

        return $ownAddress !== null
            && strcasecmp((string) $this->from_address, $ownAddress) === 0;
    }

    /** Mail that came in from someone else, and is not in Trash or spam. */
    public function canBeLabelled(): bool
    {
        return ! $this->is_deleted
            && MailScope::countsTowardUnread((string) $this->folder)
            && ! $this->isFromOwner();
    }

    /**
     * Compact recipient label for a list row: the first recipient's name (or
     * email), plus "+N" when there are more.
     */
    public function recipientSummary(): string
    {
        $recipients = $this->parsedAddresses($this->to_addresses);

        if ($recipients === []) {
            return '(no recipient)';
        }

        $first = $recipients[0]['name'] !== '' ? $recipients[0]['name'] : $recipients[0]['email'];
        $extra = count($recipients) - 1;

        return $extra > 0 ? $first.' +'.$extra : $first;
    }

    /**
     * Full "Name <email>" recipient strings for a header line.
     *
     * @return list<string>
     */
    public function recipientList(): array
    {
        return $this->formatAddresses($this->to_addresses);
    }

    /**
     * Full "Name <email>" cc strings for a header line.
     *
     * @return list<string>
     */
    public function ccList(): array
    {
        return $this->formatAddresses($this->cc_addresses);
    }

    /**
     * @param  mixed  $addresses  array of "Name <email>" / "<email>" strings
     * @return list<string>
     */
    private function formatAddresses($addresses): array
    {
        return array_map(
            fn (array $a): string => $a['name'] !== '' ? $a['name'].' <'.$a['email'].'>' : $a['email'],
            $this->parsedAddresses($addresses)
        );
    }

    /**
     * @param  mixed  $addresses  array of "Name <email>" / "<email>" strings
     * @return list<array{name: string, email: string}>
     */
    private function parsedAddresses($addresses): array
    {
        $result = [];

        foreach (is_array($addresses) ? $addresses : [] as $raw) {
            $raw = trim(is_scalar($raw) ? (string) $raw : '');

            if (preg_match('/^(.*)<(.+)>$/', $raw, $m) === 1) {
                $name = trim($m[1]);
                $email = trim($m[2]);
            } else {
                $name = '';
                $email = $raw;
            }

            if ($email === '') {
                continue;
            }

            $result[] = ['name' => $name, 'email' => $email];
        }

        return $result;
    }

    /**
     * Best-guess destination folder for this message, based on where other
     * mail from the same sender (or failing that, the same sender domain)
     * has already ended up — reflects the mailbox's existing organization
     * (whether from prior manual moves in this app or filters already
     * applied server-side) rather than a hardcoded rule set.
     */
    public function suggestedFolder(): ?string
    {
        if (! $this->from_address) {
            return null;
        }

        $excluded = ['INBOX', 'SENT', 'DRAFTS', 'TRASH'];

        $bySender = static::query()
            ->where('mail_account_id', $this->mail_account_id)
            ->where('from_address', $this->from_address)
            ->where('is_deleted', false)
            ->whereNotIn('folder', $excluded)
            ->select('folder', DB::raw('count(*) as cnt'))
            ->groupBy('folder')
            ->orderByDesc('cnt')
            ->value('folder');

        if (is_string($bySender) && $bySender !== '') {
            return $bySender;
        }

        $domain = Str::after($this->from_address, '@');

        if ($domain === $this->from_address || $domain === '') {
            return null;
        }

        $byDomain = static::query()
            ->where('mail_account_id', $this->mail_account_id)
            ->whereLike('from_address', '%@'.$domain, caseSensitive: false)
            ->where('is_deleted', false)
            ->whereNotIn('folder', $excluded)
            ->select('folder', DB::raw('count(*) as cnt'))
            ->groupBy('folder')
            ->orderByDesc('cnt')
            ->value('folder');

        return is_string($byDomain) ? $byDomain : null;
    }
}
