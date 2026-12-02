<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('special_days', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('kind'); // closed or greeting
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->string('holiday')->nullable(); // repeats every year instead of fixed dates
            $table->text('message')->nullable();
            $table->string('audio')->nullable();
            $table->boolean('enabled')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('special_days');
    }
};
