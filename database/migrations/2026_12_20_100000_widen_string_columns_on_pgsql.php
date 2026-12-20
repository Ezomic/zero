<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * SQLite ignores the length of a string() column, so the production data has
 * never been held to 255 characters. PostgreSQL enforces varchar(255), and a
 * subject, a folder path or a References-derived thread id longer than that
 * would stop the sync (and the data copy) with an error. These columns hold
 * text that comes from other people's mail servers, so on PostgreSQL they
 * become unbounded text (ZERO-149). In PostgreSQL text and varchar are stored
 * the same way, so this costs nothing.
 *
 * Raw ALTER ... TYPE rather than ->change(): change() rewrites nullability
 * and defaults from the blueprint, which would mean restating each of them.
 *
 * SQLite is left alone. Its column types are advisory, and altering a column
 * there rebuilds the table, which is what dropped the FTS triggers once
 * already (ZERO-98).
 */
return new class extends Migration
{
    /** @var array<string, list<string>> */
    private const COLUMNS = [
        'emails' => [
            'message_id', 'thread_id', 'in_reply_to', 'folder', 'remote_folder_path', 'uid',
            'subject', 'from_address', 'from_name', 'list_unsubscribe_post',
        ],
        'drafts' => ['subject', 'in_reply_to'],
        'contacts' => ['email', 'name'],
        'mail_accounts' => ['email_address', 'display_name', 'imap_host', 'imap_username', 'smtp_host', 'smtp_username', 'sync_status'],
        'mail_folders' => ['local_name', 'remote_path'],
        'email_attachments' => ['filename', 'mime_type', 'storage_path'],
        'calendar_events' => ['remote_id', 'url', 'title', 'timezone'],
        'outgoing_messages' => ['subject', 'in_reply_to'],
        'pending_mirror_actions' => ['remote_folder_path', 'uid'],
        'muted_threads' => ['thread_id'],
        'mail_rules' => ['value', 'folder'],
        'saved_searches' => ['query', 'folder'],
        'passkeys' => ['name', 'credential_id'],
    ];

    public function up(): void
    {
        $this->alter('text');
    }

    public function down(): void
    {
        $this->alter('varchar(255)');
    }

    private function alter(string $type): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        foreach (self::COLUMNS as $table => $columns) {
            $changes = implode(', ', array_map(
                fn (string $column): string => "ALTER COLUMN \"{$column}\" TYPE {$type}",
                $columns,
            ));

            DB::statement("ALTER TABLE \"{$table}\" {$changes}");
        }
    }
};
