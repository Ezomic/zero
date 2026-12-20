<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The PostgreSQL twin of emails_fts (2026_07_02_000004), which only exists on
 * SQLite (ZERO-149).
 *
 * A generated tsvector column with a GIN index over it. PostgreSQL computes
 * the column on every insert and update, so there are no triggers to lose the
 * way emails_fts lost its own (ZERO-98), and a row copied in by bin/db-copy is
 * indexed as it lands: no rebuild after the copy.
 *
 * It mirrors what FTS5's default unicode61 tokenizer does with the same three
 * columns:
 * - zero_search is `simple` (no stemming and no stop words, since mail here
 *   is Dutch and English) with unaccent in front, so "cafe" finds "Café".
 *   A named configuration keeps to_tsvector immutable, which a generated
 *   column needs; unaccent() on its own is not.
 * - Punctuation becomes a space before parsing. PostgreSQL's parser would
 *   otherwise keep "noreply@bunq.com" as one email token, where FTS5 sees
 *   three words and finds it by "bunq".
 * - The body is cut at 150,000 characters. A tsvector holds at most 1 MB of
 *   words, and a row whose vector would not fit could not be stored at all.
 *   The cut keeps the worst case under that; FTS5 had no such limit.
 *
 * unaccent is a trusted extension, so the app's role can create it as long
 * as it owns the database, which is how the infra playbook sets it up.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('CREATE EXTENSION IF NOT EXISTS unaccent');
        // migrate:fresh drops tables, not text search configurations, so one
        // can be left over from an earlier run. Nothing depends on it before
        // the column below exists.
        DB::statement('DROP TEXT SEARCH CONFIGURATION IF EXISTS zero_search');
        DB::statement('CREATE TEXT SEARCH CONFIGURATION zero_search (COPY = pg_catalog.simple)');
        DB::statement('ALTER TEXT SEARCH CONFIGURATION zero_search ALTER MAPPING FOR word, hword, hword_part, numword, numhword, hword_numpart WITH unaccent, simple');
        DB::statement(<<<'SQL'
            ALTER TABLE emails ADD COLUMN search_vector tsvector GENERATED ALWAYS AS (
                to_tsvector('zero_search'::regconfig, regexp_replace(
                    coalesce(subject, '') || ' ' || coalesce(from_address, '') || ' ' || left(coalesce(body_text, ''), 150000),
                    '[[:punct:]]+', ' ', 'g'
                ))
            ) STORED
            SQL);
        DB::statement('CREATE INDEX emails_search_vector_index ON emails USING gin (search_vector)');
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('DROP INDEX IF EXISTS emails_search_vector_index');
        DB::statement('ALTER TABLE emails DROP COLUMN IF EXISTS search_vector');
        DB::statement('DROP TEXT SEARCH CONFIGURATION IF EXISTS zero_search');
    }
};
