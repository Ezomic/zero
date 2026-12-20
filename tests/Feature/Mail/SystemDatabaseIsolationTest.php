<?php

namespace Tests\Feature\Mail;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The queue, cache and session tables must stay off the mail database. Sharing
 * a file meant a busy sync and the queue worker contended for the same write
 * lock, and the cache write that frees the sync's overlap lock failed exactly
 * when it was needed most (ZERO-80).
 */
class SystemDatabaseIsolationTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, string> */
    private const MOVED_TABLES = ['jobs', 'job_batches', 'failed_jobs', 'cache', 'cache_locks', 'sessions'];

    private function systemConnection(): string
    {
        return DB::getDriverName() === 'pgsql' ? 'pgsql_system' : 'sqlite_system';
    }

    public function test_queue_cache_and_sessions_are_configured_off_the_default_connection(): void
    {
        $this->assertSame($this->systemConnection(), config('queue.connections.database.connection'));
        $this->assertSame($this->systemConnection(), config('cache.stores.database.connection'));
        $this->assertSame($this->systemConnection(), config('cache.stores.database.lock_connection'));
        $this->assertSame($this->systemConnection(), config('session.connection'));
        $this->assertSame($this->systemConnection(), config('queue.failed.database'));
        $this->assertSame($this->systemConnection(), config('queue.batching.database'));
    }

    /**
     * On PostgreSQL the system connection is a second connection to the same
     * database, so the tables stay where the first migrations put them and
     * both connections see them (ZERO-149).
     */
    public function test_on_postgres_the_system_connection_shares_the_mail_database(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('PostgreSQL only.');
        }

        $this->assertSame(config('database.connections.pgsql.database'), config('database.connections.pgsql_system.database'));

        foreach (self::MOVED_TABLES as $table) {
            $this->assertTrue(Schema::connection('pgsql_system')->hasTable($table), "{$table} should exist for the system connection");
        }
    }

    public function test_moved_tables_are_gone_from_the_mail_database(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Only SQLite keeps these tables in a separate file.');
        }

        foreach (self::MOVED_TABLES as $table) {
            $this->assertFalse(
                Schema::hasTable($table),
                "{$table} should no longer exist on the mail database",
            );
        }
    }
}
