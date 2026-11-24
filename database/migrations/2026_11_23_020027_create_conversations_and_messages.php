<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->boolean('sms_active')->default(false)->after('voice_active');
            $table->boolean('sms_outbound_enabled')->default(false)->after('sms_active');
            $table->string('crm_driver')->nullable(); // civicrm | salesforce
            $table->string('crm_url')->nullable();
            $table->text('crm_api_key')->nullable(); // encrypted cast
            $table->string('crm_source_contact_id')->nullable();
        });

        Schema::create('conversations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->string('phone'); // the outside party, E.164
            $table->string('contact_name')->nullable();
            $table->string('crm_contact_id')->nullable();
            $table->string('crm_match_status')->nullable(); // matched | unmatched | ambiguous
            $table->timestamp('crm_matched_at')->nullable();
            $table->string('status')->default('open'); // open | archived
            $table->unsignedInteger('unread_count')->default(0);
            $table->timestamp('last_activity_at')->nullable();
            $table->string('last_preview')->nullable();
            $table->timestamp('opted_out_at')->nullable();
            $table->timestamps();
            $table->unique(['organization_id', 'phone']);
            $table->index(['organization_id', 'status', 'last_activity_at']);
        });

        Schema::create('messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->string('direction'); // inbound | outbound
            $table->text('body')->nullable();
            $table->json('media')->nullable();
            $table->string('twilio_sid')->nullable()->unique();
            $table->string('status')->nullable();
            $table->string('error_code')->nullable();
            $table->foreignId('sent_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('crm_activity_id')->nullable();
            $table->timestamp('crm_synced_at')->nullable();
            $table->timestamps();
            $table->index(['conversation_id', 'created_at']);
        });

        foreach (['calls', 'voicemails'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->foreignId('conversation_id')->nullable()->constrained()->nullOnDelete();
            });
        }

        Schema::table('voicemails', function (Blueprint $table) {
            $table->string('crm_activity_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('voicemails', function (Blueprint $table) {
            $table->dropColumn('crm_activity_id');
        });

        foreach (['calls', 'voicemails'] as $tableName) {
            Schema::table($tableName, function (Blueprint $table) {
                $table->dropConstrainedForeignId('conversation_id');
            });
        }

        Schema::dropIfExists('messages');
        Schema::dropIfExists('conversations');

        Schema::table('organizations', function (Blueprint $table) {
            $table->dropColumn(['sms_active', 'sms_outbound_enabled', 'crm_driver', 'crm_url', 'crm_api_key', 'crm_source_contact_id']);
        });
    }
};
