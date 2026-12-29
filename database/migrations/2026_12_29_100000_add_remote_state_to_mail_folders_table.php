<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mail_folders', function (Blueprint $table) {
            // What Gmail last said about the folder when it was fully synced;
            // see ImapSyncService::foldersDue().
            $table->string('remote_state')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('mail_folders', function (Blueprint $table) {
            $table->dropColumn('remote_state');
        });
    }
};
