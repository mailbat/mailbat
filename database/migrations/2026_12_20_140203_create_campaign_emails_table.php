<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('campaign_emails', function (Blueprint $table) {
            $table->id();
            $table->foreignId('campaign_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('position');
            $table->string('subject');
            $table->json('alternative_subjects')->nullable();
            $table->unsignedTinyInteger('subject_test_percentage')->nullable();
            $table->unsignedSmallInteger('subject_test_hours')->nullable();
            $table->string('subject_test_metric')->nullable();
            $table->unsignedTinyInteger('winning_subject_variant')->nullable();
            $table->timestamp('subject_winner_chosen_at')->nullable();
            $table->text('body');
            $table->string('format')->default('markdown');
            $table->json('blocks')->nullable();
            $table->foreignId('email_layout_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('delay_value')->default(0);
            $table->string('delay_unit')->default('days');
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamps();

            $table->index(['campaign_id', 'position']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('campaign_emails');
    }
};
