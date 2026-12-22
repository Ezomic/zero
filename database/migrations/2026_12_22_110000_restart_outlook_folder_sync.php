<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Every Outlook folder stopped at its newest 50 messages, with a link stored
 * as though it were finished (see GraphMailSyncService). Dropping the links
 * lists the folders again from the start; messages already here are skipped.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('mail_folders')
            ->whereIn('mail_account_id', DB::table('mail_accounts')->where('provider', 'outlook')->select('id'))
            ->update(['delta_link' => null]);
    }

    public function down(): void
    {
        // The links are gone; the next sync makes new ones.
    }
};
