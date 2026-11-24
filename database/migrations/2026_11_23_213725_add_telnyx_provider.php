<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->renameColumn('twilio_number', 'phone_number');
        });

        Schema::table('organizations', function (Blueprint $table) {
            $table->string('telephony_provider')->default('twilio')->after('shabbos_mode');
            $table->text('telnyx_api_key')->nullable()->after('twilio_twiml_app_sid');
            $table->text('telnyx_public_key')->nullable()->after('telnyx_api_key');
            $table->string('telnyx_number_id')->nullable()->after('telnyx_public_key');
            $table->string('telnyx_texml_app_id')->nullable()->after('telnyx_number_id');
            $table->string('telnyx_outbound_profile_id')->nullable()->after('telnyx_texml_app_id');
            $table->string('telnyx_messaging_profile_id')->nullable()->after('telnyx_outbound_profile_id');
            $table->string('telnyx_credential_connection_id')->nullable()->after('telnyx_messaging_profile_id');
        });

        Schema::table('messages', function (Blueprint $table) {
            $table->renameColumn('twilio_sid', 'provider_sid');
        });

        Schema::table('organization_user', function (Blueprint $table) {
            $table->string('telnyx_credential_id')->nullable();
            $table->string('telnyx_sip_username')->nullable();
        });

        Schema::table('voicemails', function (Blueprint $table) {
            $table->string('audio_path')->nullable()->after('recording_url');
        });
    }

    public function down(): void
    {
        Schema::table('voicemails', function (Blueprint $table) {
            $table->dropColumn('audio_path');
        });

        Schema::table('organization_user', function (Blueprint $table) {
            $table->dropColumn(['telnyx_credential_id', 'telnyx_sip_username']);
        });

        Schema::table('messages', function (Blueprint $table) {
            $table->renameColumn('provider_sid', 'twilio_sid');
        });

        Schema::table('organizations', function (Blueprint $table) {
            $table->dropColumn([
                'telephony_provider', 'telnyx_api_key', 'telnyx_public_key', 'telnyx_number_id', 'telnyx_texml_app_id',
                'telnyx_outbound_profile_id', 'telnyx_messaging_profile_id', 'telnyx_credential_connection_id',
            ]);
        });

        Schema::table('organizations', function (Blueprint $table) {
            $table->renameColumn('phone_number', 'twilio_number');
        });
    }
};
