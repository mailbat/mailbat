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
     * The unconfirmed memberships of the double opt-in lists that the subscriber asked for themselves (on a form or
     * through the API), or that were made while they were waiting for confirmation, are marked as waiting for it.
     */
    public function up(): void
    {
        Schema::table('mailing_list_subscriber', function (Blueprint $table) {
            $table->boolean('requires_confirmation')->default(false)->after('ip_address');
        });

        DB::table('mailing_list_subscriber')
            ->whereNull('confirmed_at')
            ->whereIn('mailing_list_id', DB::table('mailing_lists')->where('requires_double_opt_in', true)->select('id'))
            ->where(fn ($query) => $query
                ->whereIn('source', ['form', 'api'])
                ->orWhereIn('subscriber_id', DB::table('subscribers')->where('status', 'unconfirmed')->select('id')))
            ->update(['requires_confirmation' => true]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('mailing_list_subscriber', function (Blueprint $table) {
            $table->dropColumn('requires_confirmation');
        });
    }
};
