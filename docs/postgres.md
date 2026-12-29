# Moving zero from SQLite to PostgreSQL (ZERO-149)

zero runs on SQLite (local dev, tests) and on PostgreSQL (production on prod-apps). This
is the runbook for moving the production data. The general procedure, hosts and the
copy script are in `Ezomic/infra` `docs/migration.md` and `bin/db-copy`. This page adds
what is specific to zero.

## What differs on PostgreSQL

- **Search** uses the generated column `emails.search_vector`, which has a GIN index and
  the `zero_search` text search configuration (`simple` plus `unaccent`). On SQLite it
  uses `emails_fts`. Both answer the same query the same way
  (`tests/Feature/Inbox/SearchPortabilityTest.php`). The column is computed as rows are
  written (subject, sender name and address, body, and the recipients of sent mail), so the copy needs **no rebuild**. The migration creates the `unaccent`
  extension, so the app's role must own its database, which the infra playbook sets up.
- **Queue, cache and sessions** stay in the main database. They go through
  `pgsql_system`, a second connection to the same database, so a job dispatched inside
  a mail transaction is still written at once. On SQLite they live in
  `database/system.sqlite`.
- **Text**: PostgreSQL refuses invalid UTF-8 and NUL bytes, which SQLite stores.
  `App\Database\PostgresConnection` cleans every bound string. Rows already in SQLite
  are cleaned with `php artisan mail:clean-text` before the copy.
- **Lengths**: string columns that hold mail data are `text` on PostgreSQL, because
  SQLite never enforced 255.

## Steps

Each step that touches a server waits for the owner's go. Paths are those on the old host.

1. **Deploy this code to the old host first**, still on SQLite. The new migrations do
   nothing on SQLite, but they must be in its `migrations` table, because the copy
   brings that table over.
2. **Provision and first deploy on prod-apps** (infra steps 2 and 3). The first deploy
   runs the migrations on the empty PostgreSQL database. That includes the search
   column and the `unaccent` extension.
3. **Freeze** (infra step 4):
   - Run `php artisan down`.
   - Let the queue drain. `jobs` can hold mail actions that have not reached the
     server yet, so check that `select count(*) from jobs` on `system.sqlite` is 0.
   - Stop the workers, the idle watchers and the scheduler.
4. **Clean the text** on the SQLite copy, as the app user:
   ```bash
   php artisan mail:clean-text --dry-run   # counts only
   php artisan mail:clean-text             # safe to run again; the second run finds nothing
   ```
5. **Copy both SQLite files in one import.** `import` empties every table first, so two
   separate imports would leave only the second file. Concatenate the two exports
   instead:
   ```bash
   { ssh root@135.181.251.55 'sudo -u zero python3 - export --sqlite /home/zero/shared/database/database.sqlite' < bin/db-copy
     ssh root@135.181.251.55 'sudo -u zero python3 - export --sqlite /home/zero/shared/database/system.sqlite' < bin/db-copy
   } | ssh root@2.31.111.91 'runuser -u postgres -- db-copy import --database zero'
   ```
   `emails_fts` and its shadow tables are skipped. Every id sequence is reset, and the counts are
   compared per table. Running the command again gives the same result.
   - To leave sessions and cache behind, copy only `database.sqlite`. Everyone then has
     to sign in again.
6. **Rsync** `shared/storage/app`. It holds attachments and outgoing files.
7. **Go live** (infra step 6): set `moved: true`, run the playbook, then
   `php artisan up`.
8. **Smoke test**:
   - Sign in.
   - Open the inbox, then search for a word from a message body and for part of a
     sender address.
   - Star a message and check that the `flags` queue drains it.
   - Run `php artisan mail:sync`, and watch the idle worker log for a new message.
   - Send a message and wait for its hold to pass.

## Way back

Until DNS moves, the old host is untouched: run `php artisan up` there and start its
units again. After the move, data written on PostgreSQL would have to be copied back
by hand, so decide within the smoke test.

## Testing on PostgreSQL locally

```bash
docker run -d --rm --name zero-pg-test -e POSTGRES_PASSWORD=test -e POSTGRES_DB=zero_test -p 55442:5432 postgres:18
vendor/bin/phpunit -c phpunit.pgsql.xml
docker stop zero-pg-test
```

CI runs the same suite against a `postgres:18` service container (the `test-pgsql` job).
