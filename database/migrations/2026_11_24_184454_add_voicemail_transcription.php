<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->boolean('transcribe_voicemails')->default(false)->after('voicemail_max_seconds'); // billed by the phone provider per minute
        });

        Schema::table('voicemails', function (Blueprint $table) {
            $table->text('transcript')->nullable()->after('duration');
        });
    }

    public function down(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->dropColumn('transcribe_voicemails');
        });

        Schema::table('voicemails', function (Blueprint $table) {
            $table->dropColumn('transcript');
        });
    }
};
