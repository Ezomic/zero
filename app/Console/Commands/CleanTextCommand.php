<?php

namespace App\Console\Commands;

use App\Support\StorableText;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Rewrites stored text that PostgreSQL would refuse: invalid UTF-8 and NUL
 * bytes (ZERO-149).
 *
 * On PostgreSQL the connection already cleans every value on its way in (see
 * App\Database\PostgresConnection). Rows written to SQLite before the move
 * were never cleaned, and bin/db-copy stops at the first one it cannot
 * decode. Run this against the SQLite database while the app is down, before
 * the copy. It only changes values that are not valid already, so a second
 * run finds nothing to do. --dry-run counts without writing.
 */
class CleanTextCommand extends Command
{
    protected $signature = 'mail:clean-text
        {--connection= : Database connection to clean (default: the default connection)}
        {--dry-run : Count what would change without writing}';

    protected $description = 'Replace invalid UTF-8 and drop NUL bytes in stored text, so the data copies into PostgreSQL';

    /** Text types only: a BLOB (FTS5's shadow tables hold some) is meant to be bytes. */
    private const TEXT_TYPES = ['varchar', 'text', 'char', 'character varying', 'character', 'json', 'clob', 'string', 'longtext', 'mediumtext'];

    public function handle(): int
    {
        $connection = DB::connection($this->option('connection') ?: null);
        $schema = Schema::connection($connection->getName());
        $dryRun = (bool) $this->option('dry-run');
        $total = 0;

        foreach ($schema->getTableListing(schemaQualified: false) as $table) {
            // FTS5 keeps its index in ordinary-looking tables beside the
            // virtual one; they are SQLite's to manage, and db-copy skips them.
            if (str_contains($table, '_fts') || str_starts_with($table, 'sqlite_')) {
                continue;
            }

            $columns = collect($schema->getColumns($table));

            if (! $columns->contains('name', 'id')) {
                continue;
            }

            $text = [];

            foreach ($columns as $column) {
                if (in_array(strtolower($column['type_name']), self::TEXT_TYPES, true)) {
                    $text[] = $column['name'];
                }
            }

            if ($text === []) {
                continue;
            }

            $rows = 0;

            $connection->table($table)->select(['id', ...$text])->orderBy('id')->chunkById(200, function ($chunk) use ($connection, $table, $text, $dryRun, &$rows): void {
                foreach ($chunk as $row) {
                    $changes = [];

                    foreach ($text as $column) {
                        $value = $row->{$column};

                        if (is_string($value) && ! StorableText::isClean($value)) {
                            $changes[$column] = StorableText::clean($value);
                        }
                    }

                    if ($changes === []) {
                        continue;
                    }

                    $rows++;

                    if (! $dryRun) {
                        $connection->table($table)->where('id', $row->id)->update($changes);
                    }
                }
            });

            if ($rows > 0) {
                $this->line(sprintf('%s: %d %s', $table, $rows, $dryRun ? 'rows would change' : 'rows cleaned'));
            }

            $total += $rows;
        }

        $this->info($total === 0 ? 'Nothing to clean.' : sprintf('%d rows %s.', $total, $dryRun ? 'would change' : 'cleaned'));

        return self::SUCCESS;
    }
}
