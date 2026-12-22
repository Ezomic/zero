<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Smart labels: what a message is (needs reply, FYI, receipt, newsletter), as
 * read by Claude or set by the user. Off per account until switched on.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mail_accounts', function (Blueprint $table) {
            $table->boolean('smart_labels')->default(false);
        });

        Schema::table('emails', function (Blueprint $table) {
            // The label in force.
            $table->string('label', 20)->nullable();
            // 'ai' or 'user'. A user's choice is never overwritten.
            $table->string('label_source', 10)->nullable();
            // What Claude said, kept when the user corrects it, so how often
            // it is right can be measured.
            $table->string('ai_label', 20)->nullable();
            // Set once a message has been looked at, also when the answer was
            // "unsure", so it is never sent twice.
            $table->timestamp('labelled_at')->nullable();

            $table->index(['mail_account_id', 'label']);
        });
    }

    public function down(): void
    {
        Schema::table('emails', function (Blueprint $table) {
            $table->dropIndex(['mail_account_id', 'label']);
            $table->dropColumn(['label', 'label_source', 'ai_label', 'labelled_at']);
        });

        Schema::table('mail_accounts', function (Blueprint $table) {
            $table->dropColumn('smart_labels');
        });
    }
};
