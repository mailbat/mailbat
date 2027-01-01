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
        Schema::table('campaigns', function (Blueprint $table) {
            $table->foreignId('sender_id')->nullable()->after('segment_id')->constrained()->nullOnDelete();
            $table->boolean('rotates_senders')->default(false)->after('sender_id');
        });

        Schema::table('campaign_recipients', function (Blueprint $table) {
            $table->foreignId('sender_id')->nullable()->constrained()->nullOnDelete();
        });

        Schema::table('campaign_deliveries', function (Blueprint $table) {
            $table->foreignId('sender_id')->nullable()->constrained()->nullOnDelete();
            $table->index(['sender_id', 'sent_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('campaign_deliveries', function (Blueprint $table) {
            $table->dropIndex(['sender_id', 'sent_at']);
            $table->dropConstrainedForeignId('sender_id');
        });

        Schema::table('campaign_recipients', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sender_id');
        });

        Schema::table('campaigns', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sender_id');
            $table->dropColumn('rotates_senders');
        });
    }
};
