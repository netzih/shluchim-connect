<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->string('twilio_api_key_sid')->nullable()->after('twilio_auth_token');
            $table->text('twilio_api_key_secret')->nullable()->after('twilio_api_key_sid');
            $table->string('twilio_twiml_app_sid')->nullable()->after('twilio_api_key_secret');
        });
    }

    public function down(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->dropColumn(['twilio_api_key_sid', 'twilio_api_key_secret', 'twilio_twiml_app_sid']);
        });
    }
};
