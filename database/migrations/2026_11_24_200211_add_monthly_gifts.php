<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Monthly donors may come straight to the donate page, without a text conversation.
        Schema::table('saved_cards', function (Blueprint $table) {
            $table->foreignId('conversation_id')->nullable()->change();
        });

        Schema::create('recurring_gifts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('conversation_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('saved_card_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('amount_cents');
            $table->unsignedTinyInteger('day_of_month'); // 1–28, so every month has it
            $table->date('next_charge_on');
            $table->string('status')->default('active'); // active | paused | cancelled
            $table->unsignedTinyInteger('failed_attempts')->default(0);
            $table->string('donor_name')->nullable();
            $table->string('donor_email')->nullable();
            $table->string('dedication')->nullable();
            $table->string('manage_token', 40)->unique(); // the donor's link to update the card or cancel
            $table->timestamp('last_charged_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'next_charge_on']);
        });

        Schema::table('donations', function (Blueprint $table) {
            $table->foreignId('recurring_gift_id')->nullable()->after('call_id')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('donations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('recurring_gift_id');
        });

        Schema::dropIfExists('recurring_gifts');

        Schema::table('saved_cards', function (Blueprint $table) {
            $table->foreignId('conversation_id')->nullable(false)->change();
        });
    }
};
