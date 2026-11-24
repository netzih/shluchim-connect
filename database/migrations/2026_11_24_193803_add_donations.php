<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table) {
            $table->boolean('donations_enabled')->default(false);
            $table->string('payment_processor')->nullable(); // payarc | stripe
            $table->text('payarc_bearer_token')->nullable(); // encrypted
            $table->string('payarc_client_id')->nullable(); // public, sent to the browser for Hosted Fields
            $table->boolean('payarc_sandbox')->default(false);
            $table->text('stripe_secret_key')->nullable(); // encrypted
            $table->string('stripe_publishable_key')->nullable();
            $table->json('donation_amounts')->nullable(); // suggested amounts in dollars
            $table->unsignedTinyInteger('donate_digit')->nullable(); // phone menu key, null = not in the menu
            $table->string('phone_pay_connector')->nullable(); // Twilio Pay Connector name; null = no card entry by phone
            $table->string('receipt_sender')->default('app'); // app | crm
            $table->string('legal_name')->nullable();
            $table->string('ein', 20)->nullable();
        });

        Schema::create('saved_cards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->string('processor');
            $table->string('reference'); // payarc "customer:card", stripe "cus_…:pm_…"
            $table->string('brand')->nullable();
            $table->string('last4', 4)->nullable();
            $table->string('exp_month', 2)->nullable();
            $table->string('exp_year', 4)->nullable();
            $table->string('email')->nullable();
            $table->string('name')->nullable();
            $table->timestamps();
            $table->unique(['conversation_id', 'processor']);
        });

        Schema::create('donations', function (Blueprint $table) {
            $table->id();
            $table->uuid('reference')->unique(); // idempotency key sent to the processor
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('conversation_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('call_id')->nullable()->constrained()->nullOnDelete();
            $table->string('source'); // web | text | phone
            $table->string('processor');
            $table->unsignedInteger('amount_cents');
            $table->string('status')->default('pending'); // pending | succeeded | declined | unknown
            $table->string('charge_id')->nullable();
            $table->string('card_brand')->nullable();
            $table->string('card_last4', 4)->nullable();
            $table->string('donor_name')->nullable();
            $table->string('donor_email')->nullable();
            $table->string('donor_phone')->nullable();
            $table->string('dedication')->nullable();
            $table->string('failure_message')->nullable();
            $table->timestamp('receipt_sent_at')->nullable();
            $table->string('crm_activity_id')->nullable();
            $table->timestamps();
            $table->index(['organization_id', 'status', 'created_at']);
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->unsignedInteger('pending_gift_cents')->nullable(); // "GIVE 36" waiting for the donor to reply 1
            $table->timestamp('pending_gift_at')->nullable();
            $table->string('give_token', 16)->nullable()->unique(); // short donate-page link for this donor
            $table->timestamp('give_token_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropColumn(['pending_gift_cents', 'pending_gift_at', 'give_token', 'give_token_at']);
        });

        Schema::dropIfExists('donations');
        Schema::dropIfExists('saved_cards');

        Schema::table('organizations', function (Blueprint $table) {
            $table->dropColumn([
                'donations_enabled', 'payment_processor', 'payarc_bearer_token', 'payarc_client_id', 'payarc_sandbox',
                'stripe_secret_key', 'stripe_publishable_key', 'donation_amounts', 'donate_digit', 'phone_pay_connector',
                'receipt_sender', 'legal_name', 'ein',
            ]);
        });
    }
};
