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
        Schema::table('campaign_clicks', function (Blueprint $table) {
            $table->string('machine_reason', 16)->nullable();
        });

        Schema::table('campaign_deliveries', function (Blueprint $table) {
            $table->unsignedInteger('machine_open_count')->default(0)->after('open_count');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('campaign_deliveries', function (Blueprint $table) {
            $table->dropColumn('machine_open_count');
        });

        Schema::table('campaign_clicks', function (Blueprint $table) {
            $table->dropColumn('machine_reason');
        });
    }
};
