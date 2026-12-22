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
        Schema::table('campaign_emails', function (Blueprint $table) {
            $table->json('alternative_subjects')->nullable()->after('subject');
            $table->unsignedTinyInteger('subject_test_percentage')->nullable()->after('alternative_subjects');
            $table->unsignedSmallInteger('subject_test_hours')->nullable()->after('subject_test_percentage');
            $table->string('subject_test_metric')->nullable()->after('subject_test_hours');
            $table->unsignedTinyInteger('winning_subject_variant')->nullable()->after('subject_test_metric');
            $table->timestamp('subject_winner_chosen_at')->nullable()->after('winning_subject_variant');
        });

        Schema::table('campaign_deliveries', function (Blueprint $table) {
            $table->unsignedTinyInteger('subject_variant')->nullable()->after('subject');
        });

        Schema::table('campaign_recipients', function (Blueprint $table) {
            $table->boolean('awaits_subject_winner')->default(false)->after('queued_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('campaign_recipients', function (Blueprint $table) {
            $table->dropColumn('awaits_subject_winner');
        });

        Schema::table('campaign_deliveries', function (Blueprint $table) {
            $table->dropColumn('subject_variant');
        });

        Schema::table('campaign_emails', function (Blueprint $table) {
            $table->dropColumn(['alternative_subjects', 'subject_test_percentage', 'subject_test_hours', 'subject_test_metric', 'winning_subject_variant', 'subject_winner_chosen_at']);
        });
    }
};
