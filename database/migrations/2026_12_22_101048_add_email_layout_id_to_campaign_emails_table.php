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
            $table->foreignId('email_layout_id')->nullable()->after('blocks')->constrained()->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('campaign_emails', function (Blueprint $table) {
            $table->dropConstrainedForeignId('email_layout_id');
        });
    }
};
