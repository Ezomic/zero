<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $user_id
 * @property string $email_address
 * @property string|null $display_name
 * @property string $provider
 * @property string $sync_status
 * @property bool $is_active
 * @property bool $smart_labels
 */
class MailAccount extends Model
{
    use HasFactory;

    public const PROVIDER_GMAIL = 'gmail';

    public const PROVIDER_OUTLOOK = 'outlook';

    public const PROVIDER_IMAP = 'imap';

    /** Palette used to auto-assign a distinguishing color per account. */
    public const COLOR_PALETTE = [
        '#3B82F6', '#10B981', '#F59E0B', '#EF4444',
        '#8B5CF6', '#EC4899', '#14B8A6', '#F97316',
    ];

    protected $fillable = [
        'user_id',
        'email_address',
        'display_name',
        'signature',
        'color',
        'provider',
        'imap_host',
        'imap_port',
        'imap_encryption',
        'imap_username',
        'imap_password',
        'smtp_host',
        'smtp_port',
        'smtp_encryption',
        'smtp_username',
        'smtp_password',
        'oauth_access_token',
        'oauth_refresh_token',
        'oauth_expires_at',
        'last_synced_at',
        'sync_status',
        'sync_status_since',
        'sync_error',
        'is_active',
        'smart_labels',
    ];

    // Sensitive fields are encrypted at rest automatically via Laravel's
    // 'encrypted' cast, which uses your app's APP_KEY.
    protected $casts = [
        'imap_password' => 'encrypted',
        'smtp_password' => 'encrypted',
        'oauth_access_token' => 'encrypted',
        'oauth_refresh_token' => 'encrypted',
        'oauth_expires_at' => 'datetime',
        'last_synced_at' => 'datetime',
        'sync_status_since' => 'datetime',
        'is_active' => 'boolean',
        'smart_labels' => 'boolean',
    ];

    protected $hidden = [
        'imap_password',
        'smtp_password',
        'oauth_access_token',
        'oauth_refresh_token',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function emails(): HasMany
    {
        return $this->hasMany(Email::class);
    }

    public function folders(): HasMany
    {
        return $this->hasMany(MailFolder::class);
    }

    public function usesOAuth(): bool
    {
        return in_array($this->provider, [self::PROVIDER_GMAIL, self::PROVIDER_OUTLOOK], true);
    }

    public function tokenIsExpired(): bool
    {
        return $this->oauth_expires_at !== null && $this->oauth_expires_at->isPast();
    }

    /**
     * Clears the marks left by an auth failure.
     *
     * SyncMailAccountJob::failed() deactivates an account and stores the
     * error, and the accounts page renders both. Every route back to a
     * working account has to undo all of it, or the account works again while
     * still showing as broken with a stale message underneath (ZERO-105).
     * Reconnecting over OAuth used to reset only is_active.
     */
    public function markHealthy(): void
    {
        $this->forceFill([
            'is_active' => true,
            'sync_status' => 'idle',
            'sync_status_since' => now(),
            'sync_error' => null,
        ])->save();
    }

    protected static function booted(): void
    {
        static::creating(function (self $account) {
            if (! $account->color) {
                $account->color = self::COLOR_PALETTE[array_rand(self::COLOR_PALETTE)];
            }
        });

        // The database cascades both of these, but in one statement PostgreSQL
        // can null an outgoing message's account and then check its token key
        // against a token the same cascade has already removed, and refuse the
        // delete. Removing the tokens first (which nulls the messages' token
        // key) leaves the account delete only one thing to do (ZERO-149).
        static::deleting(function (self $account) {
            OutboundToken::query()->where('mail_account_id', $account->id)->delete();
        });
    }

    public function unreadCount(): int
    {
        return $this->emails()
            ->where('folder', 'INBOX')
            ->where('is_read', false)
            ->where('is_archived', false)
            ->where('is_deleted', false)
            ->count();
    }
}
