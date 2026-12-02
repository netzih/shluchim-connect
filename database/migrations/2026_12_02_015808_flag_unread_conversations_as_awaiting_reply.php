<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Conversations that were unread before "Needs reply" existed start out waiting for a reply.
     */
    public function up(): void
    {
        DB::table('conversations')
            ->where('status', 'open')
            ->where('unread_count', '>', 0)
            ->whereNull('awaiting_reply_since')
            ->update(['awaiting_reply_since' => DB::raw('last_activity_at')]);
    }

    public function down(): void
    {
        //
    }
};
