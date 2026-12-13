<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('donations', function (Blueprint $table) {
            // The donor's receipt page in the CRM (e.g. a CiviCRM receipt link), sent in the thank-you text.
            $table->string('receipt_url', 500)->nullable()->after('crm_activity_id');
        });
    }

    public function down(): void
    {
        Schema::table('donations', function (Blueprint $table) {
            $table->dropColumn('receipt_url');
        });
    }
};
