<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stage M (mail): when the conversation of a kept Gmail message was last fetched (ConversationFetch), so each linked
 * email's conversation is looked at at most once a day; and which Google account it came from (small letters), so a
 * different account connected since is never sent the old one's message ids (the "Expend/Needs you" label, Open in
 * Gmail). Nullable with no default: the release before never writes them, and an email kept before an account change is
 * given the old account then (Listeners\ResetGmailCursors) (docs/intelligence-cycle.md 3.1).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gmail_messages', function (Blueprint $table) {
            $table->timestamp('thread_checked_at')->nullable();
            $table->string('account', 191)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('gmail_messages', function (Blueprint $table) {
            $table->dropColumn(['thread_checked_at', 'account']);
        });
    }
};
