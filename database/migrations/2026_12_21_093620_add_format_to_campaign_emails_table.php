<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations. The existing emails were written in Markdown.
     */
    public function up(): void
    {
        Schema::table('campaign_emails', function (Blueprint $table) {
            $table->string('format')->default('markdown')->after('body');
            $table->json('blocks')->nullable()->after('format');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('campaign_emails', function (Blueprint $table) {
            $table->dropColumn(['format', 'blocks']);
        });
    }
};
