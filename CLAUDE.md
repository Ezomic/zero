# zero — Project context for Claude

## What this is

A self-hosted multi-account mail client for personal use. Supports Gmail (OAuth2),
Outlook/Hotmail (OAuth2), and any custom IMAP/SMTP account. Unified inbox with
thread grouping, full-text search, real-time notifications, and IMAP IDLE for
instant new-mail delivery.

## Stack

- **PHP 8.4, Laravel 13** — Blade + Alpine.js, no Inertia, no Vue, no Livewire
- **SQLite** — mail data in `database/database.sqlite`, queue/cache/sessions in
  `database/system.sqlite` (see gotcha 7). Local dev and the default test run.
- **PostgreSQL** — production (ZERO-149). Same code; the differences are listed in
  `docs/postgres.md`, which is also the runbook for the data copy.
- **Tailwind CSS v4** — utility classes in Blade views
- **webklex/laravel-imap** — IMAP reading and IDLE
- **Laravel Reverb** — WebSocket server for real-time browser updates
- **Laravel Echo + pusher-js** — browser WebSocket client
- **Laravel Socialite** — OAuth2 for Gmail and Outlook
- **Symfony Mailer** — SMTP sending for custom accounts

## Running locally

App runs under **Herd** at `zero.test`. No `php artisan serve` needed.

```bash
php artisan migrate
php artisan storage:link     # once after fresh install
php artisan test             # 31 tests, all should pass
```

All background processes run as **launchd agents** — no manual terminal needed.

```bash
~/bin/workers status         # check all agents at a glance
~/bin/workers restart zero    # restart after a deploy
~/bin/workers logs zero       # tail all zero logs
workers rotate               # rotate log files now
```

### Active launchd agents

| Agent label | What it runs |
|---|---|
| `nl.thijssensoftware.zero.scheduler` | `php artisan schedule:work` — dispatches `mail:sync` every 5 min |
| `nl.thijssensoftware.zero.queue` | `php artisan queue:work --max-time=3600` — processes sync/send/flag jobs |
| `nl.thijssensoftware.zero.reverb` | `php artisan reverb:start` — WebSocket server on port 8080 |
| `nl.thijssensoftware.zero.idle.6` | `php artisan mail:idle 6` — IMAP IDLE for info@thijssensoftware.nl |

Plist files live in `~/Library/LaunchAgents/`. Logs in `~/Library/Logs/` as
`zero-{agent}.log`, capped at 5 MB / 5 files by `~/Library/Logs/newsyslog-workers.conf`.

## Routes

### Auth
| Route | Notes |
|---|---|
| `GET|POST /login` | Standard Breeze login |
| `GET /auth/google/redirect` | Start Gmail OAuth flow |
| `GET /auth/google/callback` | Gmail OAuth callback — creates/updates MailAccount |
| `GET /auth/microsoft/redirect` | Start Outlook OAuth flow |
| `GET /auth/microsoft/callback` | Outlook OAuth callback — creates/updates MailAccount |

### Inbox (all behind `auth`)
| Route | Name | Notes |
|---|---|---|
| `GET /` | `inbox.index` | Unified inbox, thread-collapsed, paginated 25/page |
| `GET /emails/{email}` | `inbox.show` | Full thread view; lazily fetches bodies on open |
| `POST /emails/{email}/archive` | `inbox.archive` | Archives whole thread |
| `POST /emails/{email}/mark-unread` | `inbox.markUnread` | Marks thread unread |
| `POST /emails/{email}/move` | `inbox.move` | Moves thread to another folder |
| `DELETE /emails/{email}` | `inbox.destroy` | Soft-deletes thread, queues IMAP expunge |
| `POST /emails/bulk` | `inbox.bulk` | Bulk archive/delete/read/unread |
| `GET /api/unread-count` | `inbox.unreadCount` | Polled by sidebar badge |
| `GET /api/new-emails` | `inbox.newEmails` | Polled by live inbox for new rows |
| `GET /triage` | `triage.index` | Triage view (skip/move/delete one at a time) |
| `GET /compose` | `compose.create` | Compose new message |
| `POST /compose` | `compose.store` | Holds the message (Undo Send), then the queue sends it and writes to the IMAP Sent folder |
| `GET /compose?restore={id}` | `compose.create` | Reopen a taken-back or failed message with its attachments |
| `GET /outgoing` | `outgoing.index` | JSON status of the user's held, sending, just-sent and failed messages (the status strip polls it) |
| `POST /outgoing/{id}/undo` | `outgoing.undo` | Take a held message back; 409 once the hold has passed |
| `DELETE /outgoing/{id}` | `outgoing.dismiss` | Discard a failed or taken-back message and its attachments |
| `GET /drafts` | `drafts.index` | Draft list |
| `POST /drafts` | `drafts.autosave` | Auto-save draft from compose |
| `GET /contacts/search` | `contacts.search` | Autocomplete for To/CC fields |

### API (bearer token, no session, no CSRF)
| Route | Name | Notes |
|---|---|---|
| `POST /api/outbound` | `outbound.store` | JSON `{to, subject, text}`, `Authorization: Bearer zob_...`. 202 once queued as an `OutgoingMessage`; 401 for any bad token (identical body), 422 invalid, 429 over the limit. See Outbound API below. |

### Accounts
| Route | Name | Notes |
|---|---|---|
| `GET /accounts` | `accounts.index` | Lists all accounts with sync status |
| `GET /accounts/create` | `accounts.create` | Custom IMAP/SMTP form |
| `POST /accounts` | `accounts.store` | Add custom account |
| `GET /accounts/{account}/edit` | `accounts.edit` | Edit account settings |
| `PUT /accounts/{account}` | `accounts.update` | Save account changes |
| `DELETE /accounts/{account}` | `accounts.destroy` | Remove account |
| `POST /accounts/{account}/sync` | `accounts.sync` | Manual sync trigger |
| `POST /accounts/{account}/reenable` | `accounts.reenable` | Re-enable after auth failure |

## Architecture

### Models

| Model | Key fields | Notes |
|---|---|---|
| `MailAccount` | `provider`, `sync_status`, `sync_status_since`, `last_synced_at`, `sync_error`, `is_active` | `provider`: `gmail` / `outlook` / `imap`. Passwords/tokens encrypted at rest via `encrypted` cast. `usesOAuth()` returns true for Gmail/Outlook. |
| `Email` | `mail_account_id`, `thread_id`, `folder`, `uid`, `is_read`, `is_archived`, `is_deleted` | Unique on `(mail_account_id, folder, uid)`. Bodies are null until first open (`fetchBody()`). `threadMessages()` returns all messages in the conversation. `suggestedFolder()` guesses a move destination based on sender history. |
| `MailFolder` | `remote_path`, `local_name`, `last_uid`, `uid_validity` | One row per folder per account. `last_uid` drives incremental sync — only messages with UIDs above this are fetched. `uid_validity` detects folder recreations (triggers full resync). |
| `Contact` | `user_id`, `email`, `name` | Auto-populated from every From/To/CC seen during sync. Powers compose autocomplete. |
| `Draft` | `mail_account_id`, `data` (JSON) | Autosaved from the compose view. |
| `PendingMirrorAction` | `mail_account_id`, `email_id`, `action`, `remote_folder_path`, `uid`, `attempts`, `failed_at` | One local action still waiting to reach the mail server. Rows are deleted on confirmation, so anything left is outstanding — this is what the accounts page counts and what `DrainMirrorActionsJob` batches. |
| `OutgoingMessage` | `status`, `send_at`, `attachments` (JSON), `error` | A sent message in its hold: `held` -> `sending` -> `sent` / `failed`, or `held` -> `cancelled`. See Undo Send below. |
| `OutboundToken` | `name`, `token_hash`, `mail_account_id`, `revoked_at` | A credential for another app to send through `POST /api/outbound`. Only the sha256 of the token is stored. Bound to one account; the account's owner owns what it sends. |
| `EmailAttachment` | `email_id`, `storage_path` | Written on first body fetch if the message has attachments. |

### Services

**`ImapSyncService`** (`app/Services/Mail/ImapSyncService.php`)

The core sync engine. Called by `SyncMailAccountJob`.

- `sync(MailAccount)` — main entry point. Connects via IMAP, discovers folders,
  runs `syncFolder()` for each.
- `syncFolder()` — incremental by default (fetches only UIDs > `last_uid`).
  Falls back to full fetch when `last_uid = 0` (first sync) or `uid_validity`
  changes (folder was recreated). For each new message: inserts into `emails`,
  broadcasts `NewEmailArrived` event, fires macOS notification via `osascript`.
- `reconcileRemoteState()` — runs on every incremental sync, before the fetch.
  The fetch itself only ever sees UIDs above the cursor, so nothing it returns
  says anything about messages already stored: without this, a message read on
  another device stayed unread here forever and one deleted elsewhere never
  left the list (ZERO-90). Two commands, both flat in cost regardless of folder
  size: the UID list is already in hand (anything local and missing from it was
  expunged or moved away server-side), and one `UID SEARCH UNSEEN` gives the
  server's read state for everything still present.
  Two deliberate refusals: an empty UID list reconciles nothing, since a failed
  fetch and a genuinely emptied folder look identical and only one of them is
  safe to act on; and a message with a row in `pending_mirror_actions` is
  skipped, because until the drain runs the server still reports our own
  unpushed change as not having happened.
- `fetchBody(Email)` — fetches HTML/text body and attachments on demand.
  Called the first time a message is opened.
- `applyPendingActions(MailAccount, Collection)` — mirrors queued local actions
  back to IMAP in one session. Actions: `mark_read`, `mark_unread`, `delete`,
  `move:<localName>`.

Folder discovery (`foldersToSync()`):
- `INBOX` always synced.
- Sent/Drafts/Trash matched by substring against remote folder name (multilingual).
- Gmail aggregate views (`[Gmail]/All Mail`, `Important`, `Starred`, etc.)
  excluded by name and by structural heuristic (any unmatched folder that
  accounts for >50% of all messages and has >500 messages is treated as a
  duplicate view).

**`MailSenderService`** (`app/Services/Mail/MailSenderService.php`)

Sends mail using the right transport per account type:
- Gmail → Gmail REST API (`/gmail/v1/users/me/messages/send`). Server saves to
  Sent automatically.
- Outlook → Microsoft Graph API (`/me/sendMail` with `saveToSentItems: true`).
  Server saves to Sent automatically.
- Custom IMAP → Symfony Mailer over SMTP, then IMAP-APPENDs the raw message
  to the server's Sent folder (best-effort, silently swallowed on failure).

**`OAuthTokenRefresher`** (`app/Services/Mail/OAuthTokenRefresher.php`)

Exchanges the stored refresh token for a fresh access token when the current
one is expired. Called by `ImapSyncService` and `MailSenderService` before
any API/IMAP operation on OAuth accounts.

### Jobs

**`SyncMailAccountJob`**
- `$timeout = 1800` — 30 min per attempt. Large enough for the initial bulk
  fetch of a large Gmail mailbox; incremental runs complete in seconds.
- `$tries = 3`, `backoff = [60, 300]` — retries after 1 min then 5 min.
- `failed()` — on auth errors (`AUTHENTICATE`, `application-specific password`,
  etc.) sets `is_active = false` to stop the scheduler dispatching it again.
  Non-auth failures (timeout, network) leave `is_active = true` so the account
  self-recovers.

**`DrainMirrorActionsJob`**
- One job per account, on the `flags` queue, `ShouldBeUnique` +
  `WithoutOverlapping` so a burst of triage clicks collapses into one drain.
- Reads every `pending_mirror_actions` row for the account and hands IMAP ones
  to `ImapSyncService::applyPendingActions()`, which applies them in one
  session: one folder select per folder, one UID STORE per contiguous run, one
  UID MOVE plus one expunge for all deletes. Outlook still applies one at a
  time (Graph has no UID-set equivalent) but uses the same table.
- Failures are recorded per row (`attempts`, `last_error`) and retried by a
  later drain, so one bad UID never sinks the batch. After
  `PendingMirrorAction::MAX_ATTEMPTS` the row is stamped `failed_at` and left
  for inspection.

### Commands

**`mail:sync [--account=ID]`** (`SyncMailboxesCommand`)

Dispatches `SyncMailAccountJob` for every active (`is_active = true`) account.
Skips inactive ones (deactivated by auth failure — needs credentials fixed).
Accounts in `error` status due to transient failures still get dispatched and
self-recover. Run by the scheduler every 5 minutes.

**`mail:idle {account}`** (`IdleMailboxCommand`)

Opens a persistent IMAP IDLE connection on the account's INBOX. When the server
pushes a notification (new message, flag change, expunge), dispatches
`SyncMailAccountJob`. launchd (local) or systemd (production) restarts this
command if the connection drops (servers terminate idle connections after
~30 min). Only active accounts get a watcher.

**`mail:idle:provision {account}`** (`ProvisionIdleWatcherCommand`)

Sets up the watcher process for an account. On macOS it writes the launchd
plist and loads it. On production it prints the `idle-{id}` worker entry to add
to zero's entry in `Ezomic/infra` `ansible/group_vars/all/apps.yml` and the
`ansible-playbook site.yml --tags apps` command that renders and starts
`zero-idle-{id}.service`; it never edits the box.
Refuses Outlook accounts (Graph has no IDLE equivalent) and inactive ones;
locally, re-running for an account that already has a plist is a no-op.
`mail:idle:deprovision {account}` is the counterpart.

**`mail:repair-sent-at [--account=ID] [--dry-run]`** (`RepairSentAtCommand`)

One-off repair for ZERO-142. Re-reads the Date header (RFC822.HEADER, never
sets \Seen) of every stored message on active IMAP/Gmail accounts in batches
of 200 and rewrites `sent_at` in UTC where it differs. Idempotent; missing
folders, expunged UIDs and rows without a uid are counted and skipped.
Outlook accounts are skipped: Graph's `receivedDateTime` was always UTC.

### Time zones (ZERO-142)

Everything is stored in UTC (`app.timezone`). Every user-facing time goes
through `AppTimezone::local()` and every typed-in time is parsed in
`AppTimezone::display()` (`APP_DISPLAY_TIMEZONE`, default `Europe/Amsterdam`).
SQLite keeps only the wall clock and neither Eloquent nor the query builder
converts on write, so any Carbon with a non-UTC offset must be `->utc()`'d
before it is persisted.

### Undo Send (ZERO-117)

`ComposeController::store()` no longer sends. `HoldOutgoingMessage` writes an
`outgoing_messages` row and queues `SendOutgoingMessageJob` with a delay of
`OUTGOING_HOLD_SECONDS` (default 10, capped at 120; 0 means no hold and no
undo). The status strip in the layout shows the countdown, Undo, the sent
confirmation and any failure on every page.

- **The row decides, not the job.** Queued jobs cannot be reliably deleted, so
  undo only flips the row (`held` -> `cancelled`, one conditional UPDATE) and
  the job claims it (`held` -> `sending`, another conditional UPDATE) before
  sending. Exactly one of them wins, a retried or duplicated job claims
  nothing, and nothing retries once the claim is won: a retry after a send the
  server already accepted would deliver twice.
- **Attachments** live on the private `outgoing` disk (`storage/app/outgoing/{id}/`,
  no URL serves it) under generated names; the display name is sanitised and
  kept in the row. They are deleted on send, on dismiss, when the reopened
  composer takes them over, and by the sweep: taken-back and failed messages
  keep theirs for `outgoing.restore_ttl_hours` (24) so the composer can be
  reopened, and directories no row needs are removed.
- **Failures surface**: any exception is stored on the row and shown as a
  persistent "Not sent" card with Reopen and Dismiss. A worker killed mid-send
  leaves `sending`, which the sweep turns into a failure that says delivery is
  unconfirmed, rather than sending again.
- **`outgoing:sweep`** runs every minute: re-queues a held message whose job
  went missing, fails stuck ones, purges expired rows and orphan files.
- The `sync` queue driver cannot hold a message; it needs a real worker.
- Needs a queue worker on the default queue. Sends wait behind whatever the
  workers are doing, so a long sync can delay one.

### Outbound API (ZERO-131)

Other apps (first: filebox password reset) send mail through zero so mail
credentials live only here. `routes/api.php` is registered in `bootstrap/app.php`,
so the route has no session and no CSRF, and `RedirectIfNotSecure` (web group
only) does not apply: TLS is the proxy's job.

- **Tokens** are made on the box with artisan, never in a UI:
  `outbound:token-create {name} --account=ID` prints `zob_...` once,
  `outbound:token-rotate {name}` replaces the secret, `outbound:token-revoke {name}`
  ends it. A token whose account is missing or inactive is refused like any
  other bad token.
- **Sender** is always the token's account (Gmail API, Graph or SMTP by
  provider). The body never chooses it: `from`, `account`, `cc` and any other key
  are ignored. Exactly one recipient, a bare ASCII address with a dotted domain (no
  display name, IP literal or `%`); no line breaks in
  subject or recipient; subject 200 and text 5000 characters; text is escaped
  and line breaks become `<br>` (the composer's own rendering).
- **Limits** live in `AuthenticateOutboundToken`: 30 requests a minute per IP
  (counted before the token is checked, so failed guesses cost the same) and 20
  an hour per token. Over either is 429. Accepted sends log `outbound.accepted`
  (token name, recipient, id, never the body or token); a failed one logs
  `outbound.failed`, since there is no status strip to show it.
- **It is an `OutgoingMessage`** with `via_api` true (and `outbound_token_id`,
  which is nulled if the account and token are deleted, hence the separate
  flag), `send_at` now and no job delay, so the existing job, claim and sweep
  carry it and there is no Undo hold. `User::outgoingMessages()` excludes
  `via_api` rows, so they never reach the status strip, undo, dismiss or
  reopen, and delivery skips `Contact::remember`.
- **Revocation holds for queued mail too**: delivery refuses a `via_api` message
  whose token is revoked or whose account is inactive by then. If queueing
  fails the row is deleted, so a 500 never leaves mail the sweep would send
  later. A failed API message has its text blanked, since nothing reopens it.
  Like all sends there is no retry once the claim is won (a retry could deliver
  twice); a failure is recorded on the row and logged.
- No idempotency key: two identical requests send two mails.

### Calendar invitations

The whole calendar feature is gated on `CALENDAR_API_TOKEN` (see
`config/services.php`). With it unset, the "Create event" button and the
invitation block both disappear and nothing is logged, so an environment
missing the key looks like an app that never had the feature. Both keys are in
`.env.example`.

A message carrying a `text/calendar` part or a `.ics` attachment gets an
invitation block in the reading pane, with a one-click "Add to calendar" that
posts the parsed times to the same Chronos route as the manual modal (so it is
recorded the same way — see `calendar_events`).

`InvitationParser` wraps **sabre/vobject** rather than reading the file by
hand: RFC 5545 has line folding, escaping, a dozen date forms and embedded
VTIMEZONE blocks, and an invitation is untrusted input from an arbitrary
sender. Everything read off a sabre node is narrowed with `instanceof`, since
its property access is magic and returns `mixed`.

Deliberate behaviour worth knowing:
- Anything unparseable returns `null` and the pane falls back to the manual
  modal. It never throws mid-render.
- A recurring invite uses the master event, not an override that happens to
  come first in the document.
- `METHOD:CANCEL` is shown but offers nothing to add.
- Outlook's Windows zone names (`W. Europe Standard Time`) are not zones PHP
  knows. The parsed instant is still correct; only the displayed label falls
  back to the display timezone. No mapping table.
- Detection matches on mime *or* extension, since plenty of senders attach a
  bare `invite.ics` as `application/octet-stream`.

### Mail rules

`MailRule` (`mail_rules`, page at `/mail-rules`) files, archives, stars or marks
read new INBOX mail as it is stored, in both sync paths (ZERO-118, generalising
the archive-only rules of ZERO-127).

- A rule looks at the sender, the recipients (To and Cc) or the subject, and
  matches by plain case-insensitive text: `contains`, `is` (whole address or
  subject) or `domain` (exact sender domain). Never a regex, so a pattern cannot
  be slow and a stray bracket cannot break a rule. Patterns are capped at 255
  characters; folding is Unicode-aware and indifferent to composed or
  decomposed accents.
- Rules run in `position` order (ties by id) and every matching rule applies.
  `file` can only happen once, so the first rule naming a folder wins. A rule
  with `stop_on_match` ends the run.
- Rules apply on first arrival in INBOX only. A row that already exists returns
  from `storeMessage()` before rules are consulted, so a message the user
  unarchived or moved by hand is never touched again. Muted threads skip rules.
- Archive is local, as manual archive is. Star, mark read and file go through
  `PendingMirrorAction` exactly like the manual ones, recorded by
  `ApplyRuleOutcome` with one drain dispatched per run (not per message).
- No action deletes. `file` cannot target INBOX, SENT, DRAFTS or TRASH, and the
  folder must exist on the rule's account (a file rule needs one account). A
  rule whose folder disappears is skipped, not failed.
- The rule set is loaded once per run (`MailRule::forgetMemo()` at the start of
  `sync()`), as with the contact memo. One failing rule is logged and skipped.
- "Apply to existing mail" (`ApplyRuleToExistingMail`) works in bounded
  stretches of 1000 candidate INBOX messages, newest first, with a preview count
  before the apply and a cursor (`before`) to continue. Only mail the rule would
  still change is a candidate, so running it twice does nothing the second time.

### Events

**`NewEmailArrived`** (`app/Events/NewEmailArrived.php`)

Broadcast on `ShouldBroadcast` to the private channel `user.{userId}` via
Reverb. Carries: `from_address`, `from_name`, `subject`, `folder`, `sent_at`.
Fired only for new unread INBOX messages during an incremental sync
(`last_uid > 0` — not on first bulk fetch, which would flood the UI).

### Real-time (Reverb + Echo)

Reverb WebSocket server runs on port 8080. Configured in `.env` under
`REVERB_*` / `VITE_REVERB_*`. Channel auth registered in `routes/channels.php`:
`user.{id}` is a private channel gated to the authenticated user.

Browser-side (`resources/js/app.js`): Echo listens on `.new-email` and:
1. Increments the sidebar unread badge immediately.
2. Shows a bottom-right toast with sender and subject (auto-dismisses after 8s).

The sidebar badge also polls `/api/unread-count` every 30s (active tab) or
5 min (background tab) as a fallback.

### Search

`BuildScopedEmailQuery::applySearch()` indexes `subject`, `from_address` and
`body_text`. Every term is required and may be the start of a word, in any
case and with or without accents.

- SQLite: FTS5 (`emails_fts` virtual table) maintained by
  `AFTER INSERT/UPDATE/DELETE` triggers on `emails`. Terms are quoted and
  AND-joined with prefix matching (`"term"*`).
- PostgreSQL: the generated column `emails.search_vector` (GIN index,
  `zero_search` configuration = `simple` + `unaccent`, punctuation stripped so
  an address is three words like in FTS5, body cut at 150,000 characters).
  `toTsQuery()` builds the same question as a tsquery. No triggers, and nothing
  to rebuild after a data copy.
- Both fall back to a case-insensitive `whereLike` when the index cannot take
  the query. `tests/Feature/Inbox/SearchPortabilityTest.php` pins the two
  drivers to the same answers.

### Thread grouping

The inbox collapses rows to the latest message per `thread_id` using:

```sql
SELECT MAX(id) FROM emails GROUP BY thread_id
```

`thread_id` is derived from `References` headers during sync: the oldest
message-id in the references chain becomes the thread ID for all replies,
so Gmail-style threads group correctly even across multiple sync runs.
Standalone messages (no References/In-Reply-To) get a unique
`standalone:{account_id}:{folder}:{uid}` thread ID.

### Sync status lifecycle

```
idle → syncing → idle       (happy path)
idle → syncing → error      (transient failure — retries, self-recovers)
idle → syncing → error      (auth failure — is_active = false, needs re-enable)
```

`sync_status_since` is stamped on every transition. Visible on the accounts
page as "since X ago".

## Key gotchas

1. **Auth failures deactivate the account** — `SyncMailAccountJob::failed()`
   checks the exception message for auth-related strings and sets
   `is_active = false`. The scheduler then skips the account. Use the
   "Re-enable" button on `/accounts` after fixing credentials.

2. **Incremental sync depends on `last_uid`** — if `last_uid` is manually
   reset to 0 (e.g. via Tinker), the next sync fetches all messages from
   scratch. This is intentional for force-resync but will be slow on large
   mailboxes.

3. **`NewEmailArrived` is only broadcast on incremental runs** — the guard
   `$folderRecord->last_uid > 0` prevents flooding the UI on first sync.

4. **IMAP IDLE restarts are intentional** — servers drop IDLE connections
   after ~30 minutes. launchd's `KeepAlive: true` restarts the process
   immediately, re-entering IDLE. This is the correct pattern.

5. **Sent folder write-back is best-effort** — `appendToSentFolder()` in
   `MailSenderService` swallows exceptions. A successful SMTP send should
   never fail because of a post-send IMAP operation. The next incremental
   sync will eventually see the Sent message via IMAP anyway.

6. **Queue worker recycles hourly** — `--max-time=3600` causes the worker to
   exit cleanly after 1 hour; launchd restarts it. This picks up code changes
   after deploys without needing a manual restart.

7. **Two SQLite files, on purpose** — `jobs`, `job_batches`, `failed_jobs`,
   `cache`, `cache_locks` and `sessions` live in `database/system.sqlite` via
   the `sqlite_system` connection; everything else is in
   `database/database.sqlite`. They were one file until ZERO-80: a queue worker
   polls `jobs` with `lockForUpdate` several times a second, and that traffic
   contended with sync writes until one side hit the busy timeout and died.
   The sync then couldn't release its own `WithoutOverlapping` lock, because
   that release is a cache write against the same locked file, so the account
   sat unsynced for the full 31-minute `expireAfter` window. Anything
   high-frequency and non-mail belongs on `sqlite_system`; don't put mail
   tables there, cross-database joins don't work. On PostgreSQL these tables
   stay in the one database and are reached through `pgsql_system`, a second
   connection, so a job dispatched inside a mail transaction is still written
   at once.

8. **Write SQL that works on both drivers** — production is PostgreSQL, dev and
   the default test run are SQLite. Use `whereLike(..., caseSensitive: false)`
   for anything a person types (PostgreSQL's `LIKE` is case-sensitive), guard
   driver-specific DDL with `DB::getDriverName()`, and remember a string
   column is `varchar(255)` on PostgreSQL. Check-then-insert needs a unique
   index plus `createOrFirst`/`insertOrIgnore`; SQLite's single writer no
   longer hides the race. Run the suite on both (see Testing).

## Testing

```bash
vendor/bin/phpunit -c phpunit.pgsql.xml # the same suite on PostgreSQL (needs a server, see the file)
php artisan test                        # all 31 tests
php artisan test tests/Feature/Mail     # mail-specific feature tests
php artisan test tests/Unit             # unit tests (FTS, folder mapping, etc.)
```

Tests use `RefreshDatabase` with the real SQLite file. No database mocking.
Breeze boilerplate tests (`Auth/`, `ProfileTest`) were removed — this app
doesn't have the routes they referenced.
