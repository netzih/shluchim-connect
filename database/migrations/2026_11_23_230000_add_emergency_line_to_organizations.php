<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            // After hours, callers can press a key to ring an emergency number instead of leaving a message.
            $table->boolean('emergency_enabled')->default(false);
            $table->unsignedTinyInteger('emergency_digit')->default(9);
            $table->string('emergency_phone')->nullable();
            $table->text('emergency_prompt')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->dropColumn(['emergency_enabled', 'emergency_digit', 'emergency_phone', 'emergency_prompt']);
        });
    }
};
