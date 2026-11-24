<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organization_user', function (Blueprint $table) {
            $table->string('email_voicemails')->default('off')->after('role'); // off | emergency | all
        });

        Schema::table('voicemails', function (Blueprint $table) {
            $table->timestamp('emailed_at')->nullable()->after('heard_at');
        });
    }

    public function down(): void
    {
        Schema::table('organization_user', function (Blueprint $table) {
            $table->dropColumn('email_voicemails');
        });

        Schema::table('voicemails', function (Blueprint $table) {
            $table->dropColumn('emailed_at');
        });
    }
};
