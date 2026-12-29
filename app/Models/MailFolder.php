<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * @property int $mail_account_id
 * @property string $local_name
 * @property ?string $delta_link
 * @property ?string $remote_state
 */
class MailFolder extends Model
{
    /** Canonical folders that always get a friendly, fixed label. */
    protected const CANONICAL = ['INBOX', 'SENT', 'DRAFTS', 'TRASH'];

    /** Stands in for a slash inside a folder's own name, since a real one separates levels. */
    public const SLASH_IN_NAME = "\u{2215}";

    protected $fillable = [
        'mail_account_id',
        'local_name',
        'remote_path',
        'last_uid',
        'uid_validity',
        'delta_link',
        'remote_state',
    ];

    public function mailAccount(): BelongsTo
    {
        return $this->belongsTo(MailAccount::class);
    }

    /**
     * Whether older mail is still coming in, so what is stored is only part
     * of the folder. Known for Outlook, whose sync keeps a link to the next
     * page until it has them all.
     */
    public function isImporting(MailAccount $account): bool
    {
        return $account->provider === MailAccount::PROVIDER_OUTLOOK
            && ! str_contains((string) $this->delta_link, 'deltatoken=');
    }

    /**
     * Custom folders are stored by full path (to disambiguate labels that
     * share a leaf name at different nesting levels) — show just the last
     * segment so tabs/dropdowns stay readable.
     */
    public static function displayName(string $localName): string
    {
        if (in_array($localName, self::CANONICAL, true)) {
            return ucfirst(strtolower($localName));
        }

        return Str::afterLast($localName, '/');
    }

    /**
     * The path as the sidebar lists it. Inbox, Sent, Drafts and Trash are not
     * in that list, so a folder inside one of them starts at the top level.
     */
    public static function listedPath(string $localName): string
    {
        $parent = Str::before($localName, '/');

        return $parent !== $localName && in_array($parent, self::CANONICAL, true)
            ? Str::after($localName, '/')
            : $localName;
    }
}
