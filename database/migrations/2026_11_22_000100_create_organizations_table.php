<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organizations', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('name');
            $table->string('slug')->unique();

            // Location: drives office hours and Shabbos/Yom Tov times.
            $table->string('timezone')->default('America/Los_Angeles');
            $table->decimal('latitude', 9, 6)->nullable();
            $table->decimal('longitude', 9, 6)->nullable();
            $table->boolean('in_israel')->default(false);
            $table->unsignedSmallInteger('candle_lighting_minutes')->default(18);
            $table->unsignedSmallInteger('havdalah_minutes')->nullable(); // null = tzais at 8.5 degrees
            $table->boolean('shabbos_mode')->default(true);

            // Twilio (each org brings its own account).
            $table->string('twilio_account_sid')->nullable();
            $table->text('twilio_auth_token')->nullable(); // encrypted cast
            $table->string('twilio_number')->nullable();
            $table->string('twilio_number_sid')->nullable();
            $table->boolean('voice_active')->default(false);

            // Phone menu behavior.
            $table->json('office_hours')->nullable();
            $table->string('caller_id_mode')->default('caller'); // caller | org
            $table->unsignedSmallInteger('ring_timeout')->default(20);
            $table->unsignedSmallInteger('voicemail_max_seconds')->default(180);
            $table->string('tts_voice')->nullable();
            $table->text('greeting')->nullable();
            $table->text('after_hours_message')->nullable();
            $table->text('shabbos_message')->nullable();
            $table->text('voicemail_prompt')->nullable();
            $table->text('whisper_message')->nullable();

            $table->timestamps();
        });

        Schema::create('organization_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('role')->default('staff'); // owner | admin | staff
            $table->timestamps();
            $table->unique(['organization_id', 'user_id']);
        });

        Schema::create('extensions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('digit');
            $table->string('name');
            $table->string('phone'); // E.164 forwarding destination, never shown to callers
            $table->boolean('enabled')->default(true);
            $table->timestamps();
            $table->unique(['organization_id', 'digit']);
        });

        Schema::create('calls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->string('call_sid')->unique();
            $table->string('from')->nullable();
            $table->string('to')->nullable();
            $table->foreignId('extension_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status')->nullable();
            $table->string('outcome')->nullable(); // answered | voicemail | after_hours | shabbos | no_input
            $table->boolean('accepted')->default(false);
            $table->unsignedInteger('duration')->nullable();
            $table->timestamps();
            $table->index(['organization_id', 'created_at']);
        });

        Schema::create('voicemails', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('call_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('extension_id')->nullable()->constrained()->nullOnDelete();
            $table->string('recording_sid')->unique();
            $table->string('recording_url');
            $table->unsignedInteger('duration')->nullable();
            $table->string('from')->nullable();
            $table->timestamp('heard_at')->nullable();
            $table->timestamps();
            $table->index(['organization_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('voicemails');
        Schema::dropIfExists('calls');
        Schema::dropIfExists('extensions');
        Schema::dropIfExists('organization_user');
        Schema::dropIfExists('organizations');
    }
};
