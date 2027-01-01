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
        Schema::table('bounce_events', function (Blueprint $table) {
            $table->foreignId('campaign_id')->nullable()->after('subscriber_id')->constrained()->nullOnDelete();
            $table->foreignId('campaign_delivery_id')->nullable()->after('campaign_id')->constrained()->nullOnDelete();

            $table->index(['campaign_id', 'type']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('bounce_events', function (Blueprint $table) {
            $table->dropIndex(['campaign_id', 'type']);
            $table->dropConstrainedForeignId('campaign_delivery_id');
            $table->dropConstrainedForeignId('campaign_id');
        });
    }
};
