<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * The dashboard and the statistics of a campaign count deliveries by their status, whether they were opened and
     * clicked, and when they were sent. These indexes hold every column of those counts, so the database answers them
     * from the index alone instead of reading the whole table: on a million deliveries, seconds become hundredths.
     *
     * - campaign_id first: the statistics, the funnel and the daily chart of one campaign, and the campaigns on the
     *   dashboard. It also serves the foreign key of campaign_id, so the old (campaign_id, status) index can go.
     * - sent_at first: the sent, opened and clicked emails of every campaign in the dashboard's period. It replaces
     *   the old index of sent_at alone.
     * - opened_at and clicked_at: the opens and clicks per day on the dashboard.
     *
     * The new indexes are added before the old ones are dropped: MySQL refuses to drop the only index of a foreign key.
     * Named by hand: the generated names are longer than the 64 characters MySQL allows.
     */
    public function up(): void
    {
        Schema::table('campaign_deliveries', function (Blueprint $table) {
            $table->index(['campaign_id', 'status', 'campaign_email_id', 'sent_at', 'opened_at', 'clicked_at'], 'campaign_deliveries_campaign_statistics_index');
            $table->index(['sent_at', 'status', 'opened_at', 'clicked_at'], 'campaign_deliveries_sent_statistics_index');
            $table->index('opened_at');
            $table->index('clicked_at');

            $table->dropIndex(['campaign_id', 'status']);
            $table->dropIndex(['sent_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('campaign_deliveries', function (Blueprint $table) {
            $table->index(['campaign_id', 'status']);
            $table->index('sent_at');

            $table->dropIndex('campaign_deliveries_campaign_statistics_index');
            $table->dropIndex('campaign_deliveries_sent_statistics_index');
            $table->dropIndex(['opened_at']);
            $table->dropIndex(['clicked_at']);
        });
    }
};
