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
        Schema::table('mailing_list_subscriber', function (Blueprint $table) {
            $table->string('source')->nullable()->after('subscriber_id');
            $table->string('source_name')->nullable()->after('source');
            $table->string('ip_address', 45)->nullable()->after('source_name');
            $table->timestamp('confirmed_at')->nullable()->after('ip_address');
            $table->string('confirmed_ip_address', 45)->nullable()->after('confirmed_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('mailing_list_subscriber', function (Blueprint $table) {
            $table->dropColumn(['source', 'source_name', 'ip_address', 'confirmed_at', 'confirmed_ip_address']);
        });
    }
};
