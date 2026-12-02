<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            // Set when an admin turned announcements on and confirmed an approved campaign covers them.
            $table->timestamp('announcements_enabled_at')->nullable();
            $table->foreignId('announcements_enabled_by')->nullable()->constrained('users')->nullOnDelete();
        });

        Schema::table('conversations', function (Blueprint $table) {
            // When this person texted JOIN to get announcements.
            $table->timestamp('subscribed_at')->nullable()->after('opted_out_at');
        });

        Schema::create('announcements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->text('body');
            $table->unsignedInteger('recipients_count');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('announcements');

        Schema::table('conversations', function (Blueprint $table) {
            $table->dropColumn('subscribed_at');
        });

        Schema::table('organizations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('announcements_enabled_by');
            $table->dropColumn('announcements_enabled_at');
        });
    }
};
