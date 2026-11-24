<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->boolean('menu_reads_options')->default(true)->after('greeting');
            $table->string('greeting_audio')->nullable();
            $table->string('after_hours_audio')->nullable();
            $table->string('shabbos_audio')->nullable();
            $table->string('voicemail_audio')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->dropColumn(['menu_reads_options', 'greeting_audio', 'after_hours_audio', 'shabbos_audio', 'voicemail_audio']);
        });
    }
};
