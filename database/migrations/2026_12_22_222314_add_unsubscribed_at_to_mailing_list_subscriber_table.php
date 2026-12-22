<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * The memberships of the subscribers who are unsubscribed now are marked as unsubscribed from the time the
     * subscriber was last changed, so signing up for one list again does not bring back the others.
     */
    public function up(): void
    {
        Schema::table('mailing_list_subscriber', function (Blueprint $table) {
            $table->timestamp('unsubscribed_at')->nullable()->after('confirmed_ip_address');
        });

        DB::table('subscribers')
            ->where('status', 'unsubscribed')
            ->select(['id', 'updated_at'])
            ->chunkById(500, function ($subscribers): void {
                foreach ($subscribers as $subscriber) {
                    DB::table('mailing_list_subscriber')
                        ->where('subscriber_id', $subscriber->id)
                        ->update(['unsubscribed_at' => $subscriber->updated_at ?? now()]);
                }
            });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('mailing_list_subscriber', function (Blueprint $table) {
            $table->dropColumn('unsubscribed_at');
        });
    }
};
