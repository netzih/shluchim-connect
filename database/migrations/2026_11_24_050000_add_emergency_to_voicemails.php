<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('voicemails', function (Blueprint $table) {
            $table->boolean('emergency')->default(false)->after('extension_id'); // left after an emergency call nobody accepted
        });

        // Messages already left after an unanswered emergency call move to the new mailbox too.
        DB::table('voicemails')
            ->whereIn('call_id', DB::table('calls')->where('outcome', 'emergency')->select('id'))
            ->update(['emergency' => true]);
    }

    public function down(): void
    {
        Schema::table('voicemails', function (Blueprint $table) {
            $table->dropColumn('emergency');
        });
    }
};
