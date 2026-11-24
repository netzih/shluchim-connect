<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->boolean('missed_call_text_enabled')->default(false)->after('sms_outbound_enabled');
            $table->text('missed_call_text')->nullable()->after('missed_call_text_enabled');
        });

        Schema::table('messages', function (Blueprint $table) {
            $table->string('automation')->nullable()->after('sent_by_user_id'); // e.g. missed_call; null for texts people typed
        });

        Schema::table('calls', function (Blueprint $table) {
            $table->timestamp('texted_back_at')->nullable()->after('outcome');
        });
    }

    public function down(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->dropColumn(['missed_call_text_enabled', 'missed_call_text']);
        });

        Schema::table('messages', function (Blueprint $table) {
            $table->dropColumn('automation');
        });

        Schema::table('calls', function (Blueprint $table) {
            $table->dropColumn('texted_back_at');
        });
    }
};
