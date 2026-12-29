<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Search also finds the sender's name, and the people the user wrote to.
 *
 * Recipients are indexed on sent mail and drafts only. On received mail the
 * recipient is nearly always the user, so a search for their own name or
 * domain would match everything that ever came in.
 *
 * PostgreSQL: the generated column is made again with the new expression (see
 * 2026_12_20_100100 for how it works), which rewrites the table. The address
 * lists are cut at 5,000 characters each, which with the cut on the body keeps
 * a row under the 1 MB a tsvector may hold.
 *
 * SQLite: emails_fts keeps its own copy of the text instead of reading it back
 * from `emails`, because what it indexes is no longer simply a column there.
 */
return new class extends Migration
{
    private const SENT = "('SENT', 'DRAFTS')";

    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            $sent = self::SENT;

            $this->replaceVector(<<<SQL
                coalesce(subject, '') || ' ' || coalesce(from_address, '') || ' ' || coalesce(from_name, '') || ' '
                || CASE WHEN folder IN {$sent}
                    THEN left(coalesce(to_addresses, ''), 5000) || ' ' || left(coalesce(cc_addresses, ''), 5000)
                    ELSE '' END
                || ' ' || left(coalesce(body_text, ''), 150000)
                SQL);
        }

        if (DB::getDriverName() === 'sqlite') {
            $this->dropFts();

            DB::statement('CREATE VIRTUAL TABLE emails_fts USING fts5(subject, from_address, from_name, recipients, body_text)');

            $columns = 'rowid, subject, from_address, from_name, recipients, body_text';
            $values = fn (string $row): string => "{$row}.id, {$row}.subject, {$row}.from_address, {$row}.from_name, "
                ."CASE WHEN {$row}.folder IN ".self::SENT." THEN coalesce({$row}.to_addresses, '') || ' ' || coalesce({$row}.cc_addresses, '') ELSE '' END, "
                ."{$row}.body_text";

            DB::statement("INSERT INTO emails_fts({$columns}) SELECT {$values('emails')} FROM emails");

            DB::statement("CREATE TRIGGER emails_fts_ai AFTER INSERT ON emails BEGIN
                INSERT INTO emails_fts({$columns}) VALUES ({$values('new')});
            END");
            DB::statement('CREATE TRIGGER emails_fts_ad AFTER DELETE ON emails BEGIN
                DELETE FROM emails_fts WHERE rowid = old.id;
            END');
            DB::statement("CREATE TRIGGER emails_fts_au AFTER UPDATE ON emails BEGIN
                DELETE FROM emails_fts WHERE rowid = old.id;
                INSERT INTO emails_fts({$columns}) VALUES ({$values('new')});
            END");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            $this->replaceVector("coalesce(subject, '') || ' ' || coalesce(from_address, '') || ' ' || left(coalesce(body_text, ''), 150000)");
        }

        if (DB::getDriverName() === 'sqlite') {
            $this->dropFts();

            DB::statement("CREATE VIRTUAL TABLE emails_fts USING fts5(subject, from_address, body_text, content='emails', content_rowid='id')");
            DB::statement("INSERT INTO emails_fts(emails_fts) VALUES('rebuild')");

            $insert = 'INSERT INTO emails_fts(rowid, subject, from_address, body_text) VALUES (new.id, new.subject, new.from_address, new.body_text);';
            $delete = "INSERT INTO emails_fts(emails_fts, rowid, subject, from_address, body_text) VALUES ('delete', old.id, old.subject, old.from_address, old.body_text);";

            DB::statement("CREATE TRIGGER emails_fts_ai AFTER INSERT ON emails BEGIN {$insert} END");
            DB::statement("CREATE TRIGGER emails_fts_ad AFTER DELETE ON emails BEGIN {$delete} END");
            DB::statement("CREATE TRIGGER emails_fts_au AFTER UPDATE ON emails BEGIN {$delete} {$insert} END");
        }
    }

    private function replaceVector(string $text): void
    {
        // Dropping the column takes its index with it.
        DB::statement('ALTER TABLE emails DROP COLUMN IF EXISTS search_vector');
        DB::statement(<<<SQL
            ALTER TABLE emails ADD COLUMN search_vector tsvector GENERATED ALWAYS AS (
                to_tsvector('zero_search'::regconfig, regexp_replace({$text}, '[[:punct:]]+', ' ', 'g'))
            ) STORED
            SQL);
        DB::statement('CREATE INDEX emails_search_vector_index ON emails USING gin (search_vector)');
    }

    private function dropFts(): void
    {
        foreach (['emails_fts_ai', 'emails_fts_ad', 'emails_fts_au'] as $trigger) {
            DB::statement("DROP TRIGGER IF EXISTS {$trigger}");
        }

        DB::statement('DROP TABLE IF EXISTS emails_fts');
    }
};
