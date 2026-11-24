<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->string('crm_client_id')->nullable()->after('crm_url'); // Salesforce consumer key; the secret goes in crm_api_key
            $table->string('crm_do_not_text_field')->nullable()->after('crm_source_contact_id'); // Salesforce checkbox field API name
        });
    }

    public function down(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->dropColumn(['crm_client_id', 'crm_do_not_text_field']);
        });
    }
};
