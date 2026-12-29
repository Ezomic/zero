<?php

namespace App\Services\Mail;

use App\Models\MailAccount;
use Closure;
use Illuminate\Support\Arr;
use RuntimeException;
use Webklex\PHPIMAP\Connection\Protocols\ImapProtocol;

/**
 * Listens on an account's INBOX with IMAP IDLE and reports every change.
 *
 * Replaces the library's own Folder::idle(). After five quiet minutes that one
 * sends a NOOP, which is not allowed during IDLE and can end it, so it stays
 * connected without hearing anything. It also signs in again with the password
 * it started with, and an OAuth token is only good for an hour.
 *
 * Here every session is short and starts with a fresh sign-in. Mail that
 * arrives between two sessions is noticed by comparing the inbox's counts.
 */
class InboxListener
{
    /** Servers may drop IDLE after 29 minutes, and routers on the way sooner. */
    protected const int SESSION_SECONDS = 540;

    /** How long one read waits, and so how soon a removed account is noticed. */
    protected const int READ_SECONDS = 30;

    public function __construct(
        protected ImapClientFactory $clientFactory,
    ) {}

    /**
     * Returns once the account is deleted or deactivated. A connection that
     * cannot be made throws.
     *
     * @param  Closure(): void  $onChange
     */
    public function listen(MailAccount $account, Closure $onChange): void
    {
        $seen = null;

        while ($current = $this->watched($account)) {
            $seen = $this->session($current, $seen, $onChange);
        }
    }

    /**
     * @param  Closure(): void  $onChange
     * @return string the inbox's counts when this session started
     */
    protected function session(MailAccount $account, ?string $seen, Closure $onChange): string
    {
        $client = $this->clientFactory->make($account);
        $client->connect();
        $connection = $client->getConnection();

        if (! $connection instanceof ImapProtocol) {
            throw new RuntimeException('IDLE needs the IMAP protocol.');
        }

        $inbox = $connection->examineFolder('INBOX')->validatedData();
        $counts = json_encode(is_array($inbox) ? Arr::only($inbox, ['exists', 'uidnext']) : [], JSON_THROW_ON_ERROR);

        if ($seen !== null && $seen !== $counts) {
            $onChange();
        }

        $connection->idle();

        if ($this->read($account, $connection->getStream(), $onChange)) {
            $connection->done();
            $client->disconnect();
        }

        return $counts;
    }

    /**
     * @param  Closure(): void  $onChange
     * @return bool whether the connection is still usable
     */
    protected function read(MailAccount $account, mixed $stream, Closure $onChange): bool
    {
        if (! is_resource($stream)) {
            throw new RuntimeException('The IMAP connection has no stream to listen on.');
        }

        stream_set_timeout($stream, static::READ_SECONDS);
        $end = now()->addSeconds(static::SESSION_SECONDS);

        while (now()->lessThan($end)) {
            $line = fgets($stream);

            if ($line === false) {
                if (feof($stream)) {
                    return false;
                }

                if ($this->watched($account) === null) {
                    return true;
                }

                continue;
            }

            if (str_starts_with($line, '* BYE')) {
                return false;
            }

            // New mail, a message removed, or one read or starred elsewhere.
            if (preg_match('/^\* \d+ (EXISTS|EXPUNGE|FETCH)\b/', $line) === 1) {
                $onChange();
            }
        }

        return true;
    }

    protected function watched(MailAccount $account): ?MailAccount
    {
        return MailAccount::query()->where('is_active', true)->find($account->id);
    }
}
